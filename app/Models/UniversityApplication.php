<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Satu Aplikasi Kuliah: satu Student apply ke satu Major (UniversityProfile)
 * di satu kampus. degree/language/intake/intake_year/duration/
 * registration_fee_amount adalah SNAPSHOT saat submit (lihat catatan di
 * migration-nya) -- jangan diasumsikan selalu sama dengan data terbaru di
 * UniversityProfileDegree/Payment/UniversityProfile.
 */
class UniversityApplication extends Model
{
    use HasUuids;

    protected $table = 'university_applications';

    protected $keyType = 'string';

    public $incrementing = false;

    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_DOCUMENTS_REVIEW = 'documents_review';
    public const STATUS_REGISTERED = 'registered';
    public const STATUS_VISA_PROCESS = 'visa_process';
    public const STATUS_CHECK_IN = 'check_in';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    // FIX (10 September 2026): fitur "Alur Pembayaran 2 Arah Apply Kampus" --
    // status UNDER REVIEW/PROCESSING/ACCEPTED, SENGAJA terpisah dari
    // konstanta STATUS_* di atas supaya stepper/filter yang sudah jalan
    // berdasarkan 'status' tidak ikut berubah. 'under_review' otomatis
    // diset begitu Registration Fee sukses dibayar (Step 1 & 2 terbuka);
    // 'processing' & 'accepted' diubah manual oleh admin.
    public const ADMISSION_STATUS_UNDER_REVIEW = 'under_review';
    public const ADMISSION_STATUS_PROCESSING = 'processing';
    public const ADMISSION_STATUS_ACCEPTED = 'accepted';
    // Upgrade kampus/jurusan (10 November 2026): diset otomatis saat admin memindahkan aplikasi yang sudah bayar
    // ke jurusan dengan Registration Fee lebih mahal; kembali 'under_review' begitu kekurangannya lunas.
    public const ADMISSION_STATUS_AWAITING_PAYMENT = 'awaiting_payment';

    protected $fillable = [
        'application_no',
        'student_id',
        'university_profile_id',
        // FIX (permintaan user, 16 September 2026): snapshot Course
        // (jurusan) yang dipilih siswa saat Apply -- lihat catatan lengkap
        // di migration add_course_snapshot_to_university_applications_table.
        // Sebelum ini, degree_intake_id cuma dipakai buat VALIDASI saat
        // submit (exists:university_profile_degrees,id) lalu dibuang --
        // tidak pernah ikut disimpan, jadi kalau 1 Program punya lebih dari
        // 1 Course dengan Degree/Intake/Duration yang sama, admin tidak
        // bisa tahu jurusan mana persisnya yang dipilih siswa.
        'degree_intake_id',
        'course_name',
        'university_id',
        'degree',
        'language',
        'intake',
        'intake_year',
        'duration',
        'whatsapp',
        'registration_fee_amount',
        // Kekurangan Registration Fee setelah upgrade jurusan (lihat ApplicationAdminService::changeCourse()).
        'registration_fee_due',
        // Snapshot switch "Bayar di belakang" dari Course (30 November 2026), lihat isPayLater().
        'registration_fee_pay_later',
        'registration_fee_paid_at',
        'deposit_fee_china_amount',
        // Kwitansi pembayaran (jpg/png/pdf, opsional) diupload admin di card Payment (20 November 2026).
        'payment_receipt_path',
        'payment_receipt_name',
        'status',
        'cancel_reason',
        // FIX (10 September 2026): lihat catatan ADMISSION_STATUS_* di atas.
        'admission_status',
        'handled_by_user_id',
        'notes',
        'submitted_at',
        // Batas bayar Registration Fee untuk aplikasi dari checkout siswa (26 November 2026), lihat cancelOverdue().
        'payment_deadline_at',
    ];

    protected $casts = [
        'intake_year' => 'integer',
        'registration_fee_amount' => 'integer',
        'registration_fee_due' => 'integer',
        'registration_fee_pay_later' => 'boolean',
        'registration_fee_paid_at' => 'date',
        'deposit_fee_china_amount' => 'integer',
        'submitted_at' => 'datetime',
        'payment_deadline_at' => 'datetime',
    ];

    /**
     * Apply dari portal siswa (26 November 2026): Registration Fee harus dibayar dalam 1 jam setelah checkout.
     * Kalau tidak, aplikasinya dianggap tidak jadi (dibatalkan otomatis) dan siswa bisa apply lagi kapan saja.
     */
    public const PAYMENT_WINDOW_MINUTES = 60;

    public const AUTO_CANCEL_REASON = 'Dibatalkan otomatis oleh sistem: Registration Fee tidak dibayar dalam 1 jam setelah apply.';

    /** Aplikasi yang tidak dihitung ke batas jumlah kampus aktif siswa (ApplyController::CART_MAX). */
    public const NOT_ACTIVE_STATUSES = [self::STATUS_CANCELLED, self::STATUS_COMPLETED];

    /** Aplikasi yang masih berjalan: dihitung ke batas 2 kampus (sudah bayar atau masih dalam batas waktu bayar). */
    public function scopeActive($query)
    {
        return $query->whereNotIn('status', self::NOT_ACTIVE_STATUSES);
    }

    /**
     * Lewat batas bayar: punya payment_deadline_at yang sudah lewat, belum ada Registration Fee lunas, dan tidak ada
     * transaksi pending yang masih berjalan (siswa yang sedang bayar di menit-menit terakhir tidak dibatalkan).
     */
    public function scopeOverduePayment($query)
    {
        return $query->where('status', self::STATUS_SUBMITTED)
            ->whereNotNull('payment_deadline_at')
            ->where('payment_deadline_at', '<=', now())
            ->whereDoesntHave('payments', fn ($payment) => $payment->where('purpose', ApplicationPayment::PURPOSE_REGISTRATION_FEE)
                ->where('status', ApplicationPayment::STATUS_PAID))
            ->whereDoesntHave('payments', fn ($payment) => $payment->where('status', ApplicationPayment::STATUS_PENDING)
                ->where(fn ($expiry) => $expiry->whereNull('expires_at')->orWhere('expires_at', '>', now())));
    }

    /**
     * Batalkan aplikasi yang lewat batas bayar (semua siswa, atau satu siswa saja). Dipanggil scheduler
     * (payments:expire-stale, tiap 5 menit) dan saat siswa membuka halaman Apply/cart/bayar, supaya hasilnya
     * langsung benar walau cron belum jalan. Tiap aplikasi dikunci & dicek ulang, jadi aman dari webhook yang
     * masuk bersamaan. Transaksi pending miliknya ikut ditandai expired. Mengembalikan jumlah yang dibatalkan.
     */
    public static function cancelOverdue(?string $studentId = null): int
    {
        $ids = static::overduePayment()
            ->when($studentId, fn ($query) => $query->where('student_id', $studentId))
            ->pluck('id');

        return $ids->filter(fn (string $id) => DB::transaction(function () use ($id) {
            $application = static::whereKey($id)->lockForUpdate()->first();

            if (! $application || ! static::whereKey($id)->overduePayment()->exists()) {
                return false;
            }

            $application->payments()->where('status', ApplicationPayment::STATUS_PENDING)
                ->update(['status' => ApplicationPayment::STATUS_EXPIRED]);

            $application->update([
                'status' => self::STATUS_CANCELLED,
                'cancel_reason' => self::AUTO_CANCEL_REASON,
            ]);

            return true;
        }))->count();
    }

    /** Dibatalkan sistem karena tidak bayar (bukan oleh admin) -- dibuka lagi kalau pembayarannya ternyata masuk. */
    public function isAutoCancelledForNonPayment(): bool
    {
        return $this->isCancelled() && $this->cancel_reason === self::AUTO_CANCEL_REASON;
    }

    // Tahap lanjut: kampus/jurusan tidak bisa diubah lagi (batalkan lalu apply baru).
    public const LOCKED_STATUSES = [
        self::STATUS_REGISTERED,
        self::STATUS_VISA_PROCESS,
        self::STATUS_CHECK_IN,
        self::STATUS_COMPLETED,
    ];

    /**
     * Snapshot kampus & jurusan dari 1 Course -- satu sumber untuk Apply,
     * Register manual & Ubah Kampus/Jurusan oleh admin (22 Oktober 2026).
     * registration_fee_amount sengaja tidak di sini (aturannya beda tiap pintu).
     */
    public static function courseSnapshot(UniversityProfileDegree $course): array
    {
        $profile = $course->profile;

        return [
            'university_profile_id' => $profile->id,
            'university_id' => $profile->university_id,
            'degree_intake_id' => $course->id,
            'course_name' => $course->course_name,
            'degree' => $course->degree,
            'language' => $profile->language,
            'intake' => $course->intake,
            'duration' => $course->duration,
            // Bayar di muka / di belakang (30 November 2026) ikut di-snapshot, sama seperti nominal fee-nya.
            'registration_fee_pay_later' => (bool) $course->registration_fee_pay_later,
        ];
    }

    /**
     * Registration Fee "Bayar di belakang" (30 November 2026): tidak dibayar saat checkout & tidak punya batas
     * bayar 1 jam. Formulir & Dokumen langsung terbuka; fee (penuh, tanpa DP) ditagih admin belakangan lewat
     * registration_fee_due ("Tagih & kirim via WhatsApp"), sama dengan tagihan pelunasan.
     */
    public function isPayLater(): bool
    {
        return (bool) $this->registration_fee_pay_later;
    }

    /**
     * Formulir & Dokumen boleh dibuka: bayar di belakang, atau Registration Fee sudah pernah dibayar.
     * Satu sumber untuk gerbang ApplicationFormController/ApplicationDocumentController & halaman siswa.
     */
    public function registrationFeeOpen(): bool
    {
        return $this->isPayLater() || $this->payments()
            ->where('purpose', ApplicationPayment::PURPOSE_REGISTRATION_FEE)
            ->where('status', ApplicationPayment::STATUS_PAID)
            ->exists();
    }

    /** Padanan query dari registrationFeeOpen(). */
    public function scopeRegistrationFeeOpen($query)
    {
        return $query->where(fn ($open) => $open->where('registration_fee_pay_later', true)
            ->orWhereHas('payments', fn ($payment) => $payment->where('purpose', ApplicationPayment::PURPOSE_REGISTRATION_FEE)
                ->where('status', ApplicationPayment::STATUS_PAID)));
    }

    /**
     * Nominal Registration Fee yang ditagih sekarang: kekurangan/pelunasan yang ditagih admin, kalau ada.
     * Apply lebih dari 1 kampus (12 November 2026): tiap kampus cukup DP 50%, sisanya ditagih admin belakangan.
     */
    public function registrationFeeToCharge(): int
    {
        if ($this->registration_fee_due) {
            return (int) $this->registration_fee_due;
        }

        // Bayar di belakang (30 November 2026): selalu penuh, tanpa DP.
        if ($this->isPayLater()) {
            return (int) $this->registration_fee_amount;
        }

        // DP 50% hanya kalau SEMUA kampus aktif bayar di muka (30 November 2026): ada 1 kampus bayar di belakang
        // = dianggap apply 1 kampus, kampus ini dibayar penuh.
        $siblings = static::where('student_id', $this->student_id)->where('status', '!=', self::STATUS_CANCELLED);
        $multiCampus = (clone $siblings)->count() > 1
            && ! (clone $siblings)->where('registration_fee_pay_later', true)->exists();

        return $multiCampus ? (int) ceil($this->registration_fee_amount / 2) : (int) $this->registration_fee_amount;
    }

    /** Sisa Registration Fee yang belum dibayar (dasar tagihan pelunasan dari admin). */
    public function registrationFeeRemaining(): int
    {
        $paid = $this->payments()->where('purpose', ApplicationPayment::PURPOSE_REGISTRATION_FEE)
            ->where('status', ApplicationPayment::STATUS_PAID)->sum('amount');

        return max(0, (int) $this->registration_fee_amount - (int) $paid);
    }

    /**
     * Aplikasi yang Registration Fee-nya dibayar sekaligus dalam satu transaksi (cart "Pilihan Kampus"):
     * semua aplikasi aktif milik student yang sama dan belum dibayar sama sekali. Tagihan pelunasan selalu sendiri.
     */
    public function registrationBundle(): Collection
    {
        // Bayar di belakang (30 November 2026) selalu ditagih sendiri, tidak pernah ikut transaksi kampus lain.
        if ($this->registration_fee_due || $this->isPayLater()) {
            return collect([$this]);
        }

        return static::with('university')
            ->where('student_id', $this->student_id)
            ->where('status', '!=', self::STATUS_CANCELLED)
            ->where('registration_fee_pay_later', false)
            ->whereNull('registration_fee_due')
            ->whereDoesntHave('payments', fn ($query) => $query->where('purpose', ApplicationPayment::PURPOSE_REGISTRATION_FEE)
                ->where('status', ApplicationPayment::STATUS_PAID))
            ->latest('submitted_at')
            ->get();
    }

    /** Menunggu kekurangan setelah upgrade jurusan (Formulir & Dokumen terkunci), beda dengan tagihan pelunasan DP. */
    public function isAwaitingUpgradePayment(): bool
    {
        return $this->admission_status === self::ADMISSION_STATUS_AWAITING_PAYMENT;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function universityProfile(): BelongsTo
    {
        return $this->belongsTo(UniversityProfile::class, 'university_profile_id');
    }

    public function university(): BelongsTo
    {
        return $this->belongsTo(University::class, 'university_id');
    }

    /**
     * Label kolom "Major" di tabel/detail aplikasi (7 Oktober 2026): jurusan
     * (Course) yang dipilih saat Apply/Register, sama seperti label di form
     * Apply -- mis. "Corporate Management (Bachelor)". Bukan dari
     * universityProfile->field (sering kosong & tidak dipakai di alur Apply).
     */
    public function getMajorLabelAttribute(): string
    {
        // Aplikasi lama (sebelum course_name ikut di-snapshot) jatuh ke nama Program.
        if (blank($this->course_name)) {
            return optional($this->universityProfile)->field ?: '-';
        }

        return $this->course_name.(filled($this->degree) ? ' ('.$this->degree.')' : '');
    }

    /** Cache per request: jenis dokumen aktif & aturan per kampus (dipakai berulang di daftar aplikasi). */
    private static ?Collection $studentDocumentTypes = null;
    private static array $campusRules = [];

    /**
     * Jenis dokumen yang diupload student untuk aplikasi ini (12 November 2026): mengikuti Dokumen
     * Persyaratan kampusnya (disaring jenjang & bahasa pengantar), ditambah jenis yang sudah telanjur
     * diupload supaya file lama tidak pernah hilang. Kampus yang belum diatur: semua jenis aktif.
     * is_required, campus_note & template_file_path ikut aturan kampus (hanya di memori, tidak disimpan).
     */
    public function documentTypes(): Collection
    {
        $types = (self::$studentDocumentTypes ??= DocumentType::active()->studentUpload()->orderBy('sort_order')->get())
            ->map(fn (DocumentType $type) => clone $type);
        $rules = self::$campusRules[$this->university_id] ??= UniversityDocumentRequirement::where('university_id', $this->university_id)
            ->get()->keyBy('document_type_id');

        if ($rules->isEmpty()) {
            return $types;
        }

        $uploaded = $this->documents()->distinct()->pluck('document_type_id');

        return $types->filter(function (DocumentType $type) use ($rules, $uploaded) {
            $rule = $rules->get($type->id);

            if ($rule && $rule->appliesTo($this)) {
                $type->is_required = $rule->is_required;
                $type->campus_note = $rule->note;
                $type->template_file_path = $rule->template_file_path ?: $type->template_file_path;

                return true;
            }

            $type->is_required = false;

            return $uploaded->contains($type->id);
        })->values();
    }

    /**
     * Apply beberapa kampus (12 November 2026): dokumen yang sudah diupload di aplikasi lain milik student yang
     * sama ikut dipakai di sini (file yang sama, tanpa upload ulang), hanya untuk jenis yang diminta kampus ini
     * dan belum ada. Statusnya Pending supaya admin tetap memeriksa per kampus. Jenis multi-file tidak ikut.
     */
    public function fillDocumentsFromSiblings(): int
    {
        return DB::transaction(function () {
            static::whereKey($this->getKey())->lockForUpdate()->first();

            $wanted = $this->documentTypes()->where('allows_multiple', false)->pluck('id')
                ->diff($this->documents()->pluck('document_type_id'));

            if ($wanted->isEmpty()) {
                return 0;
            }

            $sources = ApplicationDocument::whereIn('document_type_id', $wanted)
                ->where(fn ($query) => $query->whereNull('review_status')->orWhere('review_status', '!=', ApplicationDocument::REVIEW_REJECTED))
                ->whereHas('application', fn ($query) => $query->where('student_id', $this->student_id)
                    ->whereKeyNot($this->getKey())
                    ->where('status', '!=', self::STATUS_CANCELLED))
                ->latest('uploaded_at')
                ->get()
                ->unique('document_type_id');

            $sources->each(fn (ApplicationDocument $source) => ApplicationDocument::create(
                $source->only(['document_type_id', 'file_path', 'original_filename', 'uploaded_by_user_id', 'uploaded_at'])
                + ['application_id' => $this->getKey(), 'review_status' => ApplicationDocument::REVIEW_PENDING]
            ));

            return $sources->count();
        });
    }

    /**
     * Hitungan dokumen untuk progress (13 Oktober 2026), dipisah supaya
     * dokumen dari INA (Offer Letter, JW, VISA) tidak membuat dokumen
     * student terlihat belum lengkap:
     *  - documents_count: dokumen STUDENT (jenis aktif, provided_by student)
     *  - ina_documents_count: dokumen dari INA (jenis aktif, provided_by admin)
     * Pasangannya documentTypes()->count() (per kampus) / DocumentType::adminProvidedTotal().
     */
    public function scopeWithDocumentProgress($query)
    {
        return $query->withCount([
            // count distinct: jenis yang boleh banyak file (Any Certificate) tetap dihitung 1 jenis.
            'documents' => fn ($q) => $q->whereHas('documentType', fn ($t) => $t->active()->studentUpload())
                ->select(\Illuminate\Support\Facades\DB::raw('count(distinct document_type_id)')),
            'documents as ina_documents_count' => fn ($q) => $q->whereHas('documentType', fn ($t) => $t->active()->adminProvided()),
        ]);
    }

    /**
     * Penanda progress (12 November 2026): fee_paid (Registration Fee sudah masuk) & form_submitted (Formulir
     * terkirim). Dipakai daftar admin (bedakan yang coba-coba) & dashboard student (tombol Bayar).
     */
    public function scopeWithProgressFlags($query)
    {
        return $query->withExists([
            'payments as fee_paid' => fn ($payment) => $payment->where('purpose', ApplicationPayment::PURPOSE_REGISTRATION_FEE)
                ->where('status', ApplicationPayment::STATUS_PAID),
            'formDetail as form_submitted' => fn ($form) => $form->whereNotNull('terms_accepted_at'),
        ]);
    }

    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by_user_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ApplicationDocument::class, 'application_id');
    }

    public function checklistEntries(): HasMany
    {
        return $this->hasMany(ApplicationChecklistEntry::class, 'application_id');
    }

    // FIX (10 September 2026): fitur "Alur Pembayaran 2 Arah Apply Kampus".
    public function payments(): HasMany
    {
        return $this->hasMany(ApplicationPayment::class, 'application_id');
    }

    // FASE 3 (10 September 2026): Step 1 "Formulir" web (biodata lengkap),
    // relasi 1-ke-1 -- lihat ApplicationFormDetail.
    public function formDetail(): HasOne
    {
        return $this->hasOne(ApplicationFormDetail::class, 'application_id');
    }

    // FASE 3 -- baris "Education Background" (fitur "add row"), 1-ke-banyak,
    // lihat ApplicationEducationBackground.
    public function educationBackgrounds(): HasMany
    {
        return $this->hasMany(ApplicationEducationBackground::class, 'application_id')->orderBy('sort_order');
    }
}
