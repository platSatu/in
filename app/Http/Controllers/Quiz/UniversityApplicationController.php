<?php

namespace App\Http\Controllers\Quiz;

use App\Helpers\ApplicationFiles;
use App\Helpers\DataScope;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Payment\FormPaymentController;
use App\Models\ApplicationDocument;
use App\Models\ApplicationDocumentHistory;
use App\Models\ApplicationPayment;
use App\Models\DocumentType;
use App\Models\University;
use App\Models\UniversityApplication;
use App\Models\UniversityProfileDegree;
use App\Services\InaStudy\ApplicationAdminService;
use App\Services\InaStudy\ManualApplicationRegistrar;
use App\Services\InaStudy\MultipleDocumentUploader;
use App\Services\Whatsapp\WhatsappMessenger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Fase 5 (superadmin) -- daftar & detail Aplikasi Kuliah siswa, termasuk
 * dokumen yang sudah disubmit (preview/download).
 *
 * Awalnya SENGAJA view-only (index/show/download* di bawah, ability
 * 'view'). Per diskusi "checklist dokumen" 10 September 2026, ditambah
 * ability 'edit' (reviewDocument/uploadDocument) supaya admin bisa
 * approve/reject dokumen & upload dokumen atas nama siswa -- lihat grup
 * route permission 'quiz.university-application,edit' terpisah di
 * routes/web.php, key permission-nya tetap SAMA dengan yang view-only
 * (mengikuti pola modul CRUD lain: 1 key, 2 ability).
 *
 * FIX (15 September 2026, permintaan user -- "bagaimana cara nya si sales
 * melihat progress dari inastudy"): index()/show() sekarang ikut di-scope
 * lewat App\Helpers\DataScope::visibleStudentIds() -- sales (scope 'self')
 * cuma bisa lihat/buka Aplikasi Kuliah milik STUDENT YANG DIA TANGANI
 * SENDIRI (Student::handled_by_user_id), bukan seluruh aplikasi di sistem.
 * Superadmin (scope company) tidak terpengaruh sama sekali (tetap lihat
 * semua). Supaya sales benar-benar bisa membuka halaman ini, role "Sales"
 * juga HARUS diberi centang permission "Aplikasi Kuliah" (key
 * quiz.university-application, ability Lihat) lewat halaman Roles -- ini
 * pengaturan/data, bukan kode, jadi tidak otomatis ikut ter-set di sini.
 */
class UniversityApplicationController extends Controller
{
    // Sama persis dengan StudentPortal\ApplicationDocumentController --
    // dipakai admin buat upload/upload-ulang dokumen atas nama siswa.
    private string $uploadFolder = 'applications/documents';

    public function index(Request $request)
    {
        $search = $request->query('search');
        $universityId = $request->query('university_id');
        $intakeYear = $request->query('intake_year');
        $status = $request->query('status');
        // Filter "Masih ada sisa" (18 November 2026): sudah bayar DP tapi Registration Fee belum lunas.
        $balance = $request->query('balance');

        // Query manual (bukan AdminCrud::paginate()) karena butuh filter ke
        // beberapa kolom sekaligus (university_id, intake_year, status) +
        // pencarian yang menembus relasi student, mengikuti pola yang sama
        // dipakai UniversityAlbumPhotoController::index().
        // withCount('documents') aman dipakai sebagai "jumlah jenis dokumen
        // yang sudah diupload" TANPA distinct tambahan -- application_documents
        // punya unique constraint (application_id, document_type_id), jadi
        // tiap jenis dokumen memang cuma bisa muncul 1 baris per aplikasi
        // (lihat migration create_application_documents_table).
        $query = UniversityApplication::with(['student', 'university', 'universityProfile'])
            ->withDocumentProgress()
            // Kolom Progress (12 November 2026): bedakan aplikasi serius dari yang coba-coba sebelum batal massal.
            ->withProgressFlags()
            // Total Registration Fee yang sudah lunas, untuk menghitung sisa setelah DP 50% (18 November 2026).
            ->withSum(['payments as fee_paid_amount' => fn ($payment) => $payment
                ->where('purpose', ApplicationPayment::PURPOSE_REGISTRATION_FEE)
                ->where('status', ApplicationPayment::STATUS_PAID)], 'amount');

        // FIX (15 September 2026): batasi ke aplikasi milik student yang jadi
        // cakupan user ini (lihat docblock class & DataScope::visibleStudentIds()).
        // null = tidak dibatasi (scope company/superadmin).
        $visibleStudentIds = DataScope::visibleStudentIds($request->user());
        if ($visibleStudentIds !== null) {
            $query->whereIn('student_id', $visibleStudentIds);
        }

        if (!empty($universityId)) {
            $query->where('university_id', $universityId);
        }

        if (!empty($intakeYear)) {
            $query->where('intake_year', $intakeYear);
        }

        if (!empty($status)) {
            $query->where('status', $status);
        }

        if ($balance === 'outstanding') {
            $this->scopeOutstandingBalance($query);
        }

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('application_no', 'like', "%{$search}%")
                    ->orWhere('whatsapp', 'like', "%{$search}%")
                    ->orWhereHas('student', function ($studentQuery) use ($search) {
                        $studentQuery->where('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('handphone', 'like', "%{$search}%");
                    });
            });
        }

        $data = $query->orderByDesc('submitted_at')
            ->paginate(15)
            ->withQueryString();

        // Apply beberapa kampus (18 November 2026): jumlah kampus aktif per student di halaman ini (penanda "2 kampus").
        $campusCounts = UniversityApplication::whereIn('student_id', $data->pluck('student_id')->unique())
            ->where('status', '!=', UniversityApplication::STATUS_CANCELLED)
            ->selectRaw('student_id, count(*) as total')
            ->groupBy('student_id')
            ->pluck('total', 'student_id');

        // Jumlah aplikasi yang masih ada sisa Registration Fee (pengingat di atas tabel).
        $outstandingCount = $this->scopeOutstandingBalance(UniversityApplication::query()
            ->when($visibleStudentIds !== null, fn ($q) => $q->whereIn('student_id', $visibleStudentIds)))->count();

        $universities = University::orderBy('name')->get();

        $intakeYears = UniversityApplication::whereNotNull('intake_year')
            ->distinct()
            ->orderByDesc('intake_year')
            ->pluck('intake_year');

        $statuses = [
            UniversityApplication::STATUS_SUBMITTED => 'Submitted',
            UniversityApplication::STATUS_DOCUMENTS_REVIEW => 'Documents Review',
            UniversityApplication::STATUS_REGISTERED => 'Registered',
            UniversityApplication::STATUS_VISA_PROCESS => 'Visa Process',
            UniversityApplication::STATUS_CHECK_IN => 'Check In',
            UniversityApplication::STATUS_COMPLETED => 'Completed',
            UniversityApplication::STATUS_CANCELLED => 'Cancelled',
        ];

        $canEdit = $request->user()->canAccessPermission('quiz.university-application', 'edit');

        return view('quiz.university-application.index', compact(
            'canEdit',
            'campusCounts',
            'balance',
            'outstandingCount',
            'data',
            'universities',
            'intakeYears',
            'statuses',
            'search',
            'universityId',
            'intakeYear',
            'status'
        ));
    }

    public function show(Request $request, string $id, ApplicationAdminService $admin, ManualApplicationRegistrar $registrar)
    {
        // formDetail & educationBackgrounds: tab "Application Form" (A4 siap print), 16 Oktober 2026.
        $application = UniversityApplication::with(['student', 'university', 'universityProfile', 'handledBy', 'formDetail', 'educationBackgrounds'])
            ->findOrFail($id);

        $this->assertVisibleApplication($request->user(), $application);

        // Apply beberapa kampus (18 November 2026): dokumen yang sudah ada di kampus lain siswa ini langsung
        // ikut dipakai di sini (sama dengan halaman Upload Dokumen siswa), supaya admin tidak melihat kosong
        // hanya karena siswa belum membuka halaman dokumen kampus ini. Baru setelah Registration Fee masuk,
        // sama seperti di depan (dokumen terbuka setelah bayar).
        // Bayar di belakang (30 November 2026) ikut terbuka tanpa bayar, lihat UniversityApplication::registrationFeeOpen().
        if (! $application->isCancelled() && $application->registrationFeeOpen()) {
            $application->fillDocumentsFromSiblings();
        }

        // Dokumen student mengikuti persyaratan kampusnya (12 November 2026), lalu dokumen dari INA.
        $documentTypes = $application->documentTypes()->concat(DocumentType::active()->adminProvided()->orderBy('sort_order')->get());

        $documents = ApplicationDocument::where('application_id', $application->id)
            ->with(['histories.uploadedBy', 'histories.reviewedBy', 'uploadedBy', 'reviewedBy'])
            ->orderBy('uploaded_at')
            ->get();
        // Jenis biasa: 1 file per jenis. Jenis allows_multiple (Any Certificate): daftar file.
        $existingDocuments = $documents->keyBy('document_type_id');
        $multipleDocuments = $documents->groupBy('document_type_id');

        $groupedTypes = $documentTypes->groupBy('group_label');

        // FASE 2 -- riwayat transaksi Registration Fee & Departure Fee
        // aplikasi ini, ditampilkan di card "Payment" (lihat show.blade.php)
        // supaya admin bisa lihat status pembayaran TANPA harus buka
        // dashboard gateway terpisah.
        $payments = $application->payments()->latest('created_at')->get();

        // Batalkan & Ubah Kampus/Jurusan (22 Oktober 2026), lihat ApplicationAdminService.
        $canEdit = $request->user()->canAccessPermission('quiz.university-application', 'edit');
        $canCancel = $canEdit && ! $application->isCancelled()
            && ! $payments->contains(fn ($payment) => $payment->isPaid() && $payment->amount > 0);
        $changeBlockedReason = $canEdit ? $admin->changeBlockedReason($application) : null;
        $courseUniversities = $canEdit && ! $changeBlockedReason ? $registrar->options() : collect();
        $degreeOrder = UniversityProfileDegree::DEGREES;
        // Kwitansi pembayaran disembunyikan dari role Sales (20 November 2026).
        $canSeeReceipt = $request->user()->canAccessPaymentReceipt();

        // Semua kampus yang di-apply siswa ini (18 November 2026): pindah antar kampus, status bayar & dokumen.
        $studentApplications = $this->studentApplicationsSummary($application, $admin);

        // Tombol "Tambah Kampus" (18 November 2026): popup yang sama dengan Add to InaStudy di menu Student,
        // jadi butuh akses kelola Student (route student.student.add-to-inastudy).
        $canAddCampus = $application->student && $request->user()->canAccessPermission('student.student', 'edit');
        $registerUniversities = $canAddCampus ? $registrar->options() : collect();
        $registerDegreeOrder = UniversityProfileDegree::DEGREES;
        $existingCampuses = $studentApplications
            ->reject(fn ($item) => $item['application']->isCancelled())
            ->map(fn ($item) => [
                'course_id' => $item['application']->degree_intake_id,
                'intake_year' => $item['application']->intake_year,
                'label' => (optional($item['application']->university)->name ?? '-').' - '.$item['application']->major_label,
                'paid' => (bool) $item['application']->fee_paid,
            ])->values();

        return view('quiz.university-application.show', compact(
            'application',
            'groupedTypes',
            'existingDocuments',
            'multipleDocuments',
            'payments',
            'canEdit',
            'canCancel',
            'changeBlockedReason',
            'courseUniversities',
            'degreeOrder',
            'canSeeReceipt',
            'studentApplications',
            'canAddCampus',
            'registerUniversities',
            'registerDegreeOrder',
            'existingCampuses'
        ));
    }

    /**
     * Aplikasi aktif yang sudah bayar Registration Fee tapi belum lunas (mis. DP 50% apply beberapa kampus):
     * total pembayaran lunas lebih kecil dari registration_fee_amount. Sama dengan registrationFeeRemaining() > 0.
     */
    private function scopeOutstandingBalance($query)
    {
        return $query->where('status', '!=', UniversityApplication::STATUS_CANCELLED)
            ->whereNotNull('registration_fee_amount')
            // Sudah bayar sebagian, atau bayar di belakang yang belum lunas (30 November 2026).
            ->registrationFeeOpen()
            ->whereRaw('registration_fee_amount > (select coalesce(sum(amount), 0) from application_payments where application_payments.application_id = university_applications.id and purpose = ? and status = ?)', [
                ApplicationPayment::PURPOSE_REGISTRATION_FEE,
                ApplicationPayment::STATUS_PAID,
            ]);
    }

    /**
     * Semua kampus aktif milik siswa yang sama (termasuk aplikasi yang sedang dibuka): status bayar
     * Registration Fee & dokumen yang masih kurang, memakai aturan yang sama dengan halaman dokumen
     * (UniversityApplication::documentTypes()). Aplikasi Cancelled tidak ikut, kecuali yang sedang dibuka.
     */
    private function studentApplicationsSummary(UniversityApplication $application, ApplicationAdminService $admin)
    {
        $visibleStudentIds = DataScope::visibleStudentIds(request()->user());

        return UniversityApplication::with(['university', 'payments' => fn ($payment) => $payment
                ->where('purpose', ApplicationPayment::PURPOSE_REGISTRATION_FEE)
                ->where('status', ApplicationPayment::STATUS_PAID)
                ->latest('paid_at')])
            ->where('student_id', $application->student_id)
            ->where(fn ($query) => $query->where('status', '!=', UniversityApplication::STATUS_CANCELLED)
                ->orWhereKey($application->getKey()))
            ->when($visibleStudentIds !== null, fn ($query) => $query->whereIn('student_id', $visibleStudentIds))
            ->withProgressFlags()
            ->oldest('submitted_at')
            ->get()
            ->map(function (UniversityApplication $item) use ($application, $admin) {
                $types = $item->documentTypes();
                $uploaded = $item->documents()->pluck('document_type_id')->unique();

                return [
                    'application' => $item,
                    'current' => $item->is($application),
                    // Kurang bayar karena upgrade jurusan dibedakan dari DP 50% apply beberapa kampus (23 November 2026).
                    // Bayar di belakang yang belum dibayar sama sekali (30 November 2026): ditagih admin di akhir.
                    'fee' => ! $item->fee_paid
                        ? ($item->isPayLater() ? 'Bayar di belakang' : 'Belum bayar')
                        : ($item->registrationFeeRemaining() > 0 ? ($item->isAwaitingUpgradePayment() ? 'Kurang bayar (upgrade)' : 'DP 50%') : 'Lunas'),
                    'documents' => $types->filter(fn ($type) => $uploaded->contains($type->id))->count().'/'.$types->count(),
                    'missing' => $types->filter(fn ($type) => $type->is_required && ! $uploaded->contains($type->id))->pluck('label')->values(),
                    // Sisa Registration Fee setelah DP & tagihan pelunasan yang sedang aktif (18 November 2026).
                    // Bayar di belakang: seluruh fee adalah sisa yang bisa ditagih (30 November 2026).
                    'remaining' => $item->fee_paid || $item->isPayLater() ? $item->registrationFeeRemaining() : 0,
                    // Rincian biaya per kampus (18 November 2026): total fee, yang sudah dibayar (lewat apa & kapan),
                    // dan yang ditagih sekarang (DP 50% kalau lebih dari 1 kampus aktif, sama dengan depan).
                    'fee_amount' => (int) $item->registration_fee_amount,
                    'paid_amount' => (int) $item->payments->sum('amount'),
                    'paid_via' => $item->payments->map(fn ($payment) => ($payment->gateway === 'manual' ? 'Transfer manual' : ucfirst((string) $payment->gateway))
                        .' '.optional($payment->paid_at)->translatedFormat('d M Y'))->unique()->implode(', '),
                    'charge_now' => $item->fee_paid || $item->isPayLater() ? 0 : $item->registrationFeeToCharge(),
                    'pay_url' => route('student-portal.applications.payment.show', [$item->id, ApplicationPayment::PURPOSE_REGISTRATION_FEE]),
                    'due' => (int) $item->registration_fee_due,
                    'change_blocked' => $admin->changeBlockedReason($item),
                ];
            });
    }

    /** Batalkan 1 aplikasi yang belum ada pembayaran (alasan wajib). */
    public function cancel(Request $request, string $id, ApplicationAdminService $admin): RedirectResponse
    {
        $validated = $request->validate(['cancel_reason' => 'required|string|max:255'], [
            'cancel_reason.required' => 'Alasan pembatalan wajib diisi.',
        ]);

        $application = $admin->cancel($id, DataScope::visibleStudentIds($request->user()), $validated['cancel_reason']);

        return redirect()
            ->route('quiz.university-application.show', $id)
            ->with('success', 'Aplikasi '.$application->application_no.' sudah dibatalkan.');
    }

    /** Batal massal dari daftar aplikasi; yang sudah ada pembayaran otomatis dilewati. */
    public function cancelMany(Request $request, ApplicationAdminService $admin): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array|max:100',
            'ids.*' => 'uuid',
            'cancel_reason' => 'required|string|max:255',
        ], [
            'ids.required' => 'Centang dulu aplikasi yang mau dibatalkan.',
            'cancel_reason.required' => 'Alasan pembatalan wajib diisi.',
        ]);

        $result = $admin->cancelMany($validated['ids'], DataScope::visibleStudentIds($request->user()), $validated['cancel_reason']);

        return back()
            ->with('success', $result['cancelled'].' aplikasi dibatalkan.')
            ->withErrors($result['skipped']);
    }

    /** Ubah kampus/jurusan/intake (isian sama dengan Register manual). */
    public function changeCourse(Request $request, string $id, ApplicationAdminService $admin, ManualApplicationRegistrar $registrar): RedirectResponse
    {
        $validated = $request->validate($registrar->rules());

        try {
            $result = $admin->changeCourse($id, DataScope::visibleStudentIds($request->user()), $validated);
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        $application = $result['application'];
        $success = 'Kampus/jurusan berhasil diubah ke '.optional($application->university)->name.' - '.$application->major_label.'.';

        // Upgrade ke jurusan lebih mahal: kirim link pembayaran kekurangan ke WhatsApp siswa.
        if ($result['fee_due']) {
            $success .= ' Kekurangan Registration Fee Rp '.number_format($result['fee_due'], 0, ',', '.').' ditagihkan ke siswa'
                .($this->sendFeeDueNotice($application, $result['fee_due']) ? ' (link pembayaran terkirim via WhatsApp).' : ', tapi nomor WhatsApp kosong: kirim link pembayaran manual.');
        }

        return redirect()
            ->route('quiz.university-application.show', $id)
            ->with('success', $success)
            ->with('warning', $result['fee_warning']);
    }

    /**
     * WhatsApp (gateway) ke siswa: link bayar sisa Registration Fee setelah DP 50% (18 November 2026).
     *
     * @return array{0: bool, 1: string} [terkirim?, pesan untuk admin]
     */
    private function sendBalanceNotice(UniversityApplication $application, int $amount): array
    {
        $application->loadMissing(['student', 'university']);
        $phone = $application->whatsapp ?: ($application->student->handphone ?? null);

        if (empty($phone)) {
            return [false, 'Nomor WhatsApp siswa kosong, kirim link pembayarannya manual.'];
        }

        $name = trim(($application->student->first_name ?? '') . ' ' . ($application->student->last_name ?? '')) ?: 'Calon Mahasiswa';

        $campus = '*' . optional($application->university)->name . ' - ' . $application->major_label . "* ({$application->application_no})";
        $payLink = route('student-portal.applications.payment.show', [$application->id, ApplicationPayment::PURPOSE_REGISTRATION_FEE]);

        // Bayar di belakang yang belum dibayar sama sekali (30 November 2026): tagihan pertama, bukan pelunasan DP.
        $firstPayLaterInvoice = $application->isPayLater() && ! $application->payments()
            ->where('purpose', ApplicationPayment::PURPOSE_REGISTRATION_FEE)
            ->where('status', ApplicationPayment::STATUS_PAID)->exists();

        if ($firstPayLaterInvoice) {
            $message = "Halo {$name},\n\n"
                . "Registration Fee untuk aplikasi kamu di {$campus} sebesar *Rp " . number_format($amount, 0, ',', '.') . "* sudah bisa dibayar lewat link berikut (login dengan akun kamu):\n"
                . $payLink;
        } else {
            $intro = $application->isAwaitingUpgradePayment()
                ? "Aplikasi kamu untuk {$campus} masih ada kekurangan Registration Fee setelah perubahan jurusan.\n"
                : "Terima kasih sudah membayar DP Registration Fee untuk {$campus}.\n";

            $message = "Halo {$name},\n\n"
                . $intro
                . 'Sisa Registration Fee sebesar *Rp ' . number_format($amount, 0, ',', '.') . "* sudah bisa dilunasi lewat link berikut (login dengan akun kamu):\n"
                . $payLink;
        }

        $result = (new WhatsappMessenger())->send($phone, $message);

        return $result === false
            ? [false, 'WhatsApp gagal terkirim (cek pengaturan WhatsApp Gateway). Kirim link pembayarannya manual.']
            : [true, 'Link pembayaran terkirim ke WhatsApp '.$phone.'.'];
    }

    /** WhatsApp ke siswa: link halaman bayar kekurangan Registration Fee (wajib login sebagai siswa pemilik aplikasi). */
    private function sendFeeDueNotice(UniversityApplication $application, int $due): bool
    {
        $application->loadMissing('student');
        $phone = $application->whatsapp ?: ($application->student->handphone ?? null);

        if (empty($phone)) {
            return false;
        }

        $name = trim(($application->student->first_name ?? '') . ' ' . ($application->student->last_name ?? '')) ?: 'Calon Mahasiswa';

        (new WhatsappMessenger())->send($phone, "Halo {$name},\n\n"
            . "Aplikasi *{$application->application_no}* sudah dipindahkan ke *" . optional($application->university)->name . ' - ' . $application->major_label . "*.\n"
            . 'Terdapat kekurangan Registration Fee sebesar *Rp ' . number_format($due, 0, ',', '.') . "*. Formulir & dokumen tetap bisa kamu lengkapi; kekurangan ini dilunasi saat hasil dari kampus keluar.\n\n"
            . "Bayar lewat link berikut:\n"
            . route('student-portal.applications.payment.show', [$application->id, ApplicationPayment::PURPOSE_REGISTRATION_FEE]));

        return true;
    }

    /**
     * Admin approve/reject satu dokumen yang sudah diupload. Ability 'edit'
     * (lihat catatan permission di docblock class ini). Reject WAJIB disertai
     * catatan -- ditampilkan ke siswa di halaman upload dokumennya supaya
     * jelas apa yang perlu diperbaiki, bukan cuma badge "Rejected" tanpa
     * alasan.
     */
    public function reviewDocument(Request $request, string $id, string $documentId): RedirectResponse
    {
        $document = ApplicationDocument::where('application_id', $id)->with('application')->findOrFail($documentId);
        $this->assertVisibleApplication($request->user(), $document->application);

        $validated = $request->validate([
            'action' => 'required|in:approve,reject',
            'note' => 'nullable|string|max:2000|required_if:action,reject',
        ], [
            'note.required_if' => 'Alasan reject wajib diisi.',
        ]);

        $document->update([
            'review_status' => $validated['action'] === 'approve'
                ? ApplicationDocument::REVIEW_APPROVED
                : ApplicationDocument::REVIEW_REJECTED,
            'review_note' => $validated['action'] === 'approve' ? ($validated['note'] ?? null) : $validated['note'],
            'reviewed_by_user_id' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        return redirect()
            ->route('quiz.university-application.show', $id)
            ->with('success', $validated['action'] === 'approve' ? 'Dokumen di-approve.' : 'Dokumen di-reject.');
    }

    /**
     * Admin upload/upload-ulang dokumen ATAS NAMA siswa (mis. siswa kirim
     * file lewat WhatsApp, admin yang unggah ke sistem) -- alur & aturan
     * file sama persis dengan
     * StudentPortal\ApplicationDocumentController::update() (termasuk versi
     * lama disalin ke ApplicationDocumentHistory dulu sebelum ditimpa),
     * bedanya cuma uploaded_by_user_id-nya jadi admin yang login & status
     * review-nya di-reset ke pending lagi (dokumen "baru", perlu direview
     * ulang) sama seperti alur upload ulang siswa.
     */
    public function uploadDocument(Request $request, string $id, string $documentTypeId): RedirectResponse
    {
        $application = UniversityApplication::findOrFail($id);
        $this->assertVisibleApplication($request->user(), $application);
        $documentType = DocumentType::active()->findOrFail($documentTypeId);

        $extensions = implode(',', $documentType->allowedExtensionsArray());
        $validated = $request->validate([
            'document' => "required|file|max:5120|mimes:{$extensions}",
            // Jenis boleh banyak (Any Certificate): admin menambah 1 file baru + namanya.
            'title' => $documentType->allows_multiple ? 'required|string|max:150' : 'nullable',
        ], [
            'title.required' => 'Nama sertifikat wajib diisi.',
        ]);

        if ($documentType->allows_multiple) {
            (new MultipleDocumentUploader())->add($application, $documentType, $validated['document'], trim($validated['title']), $request->user()->id, 'document');
            $this->notifyStudentOfInaDocument($application, $documentType, $documentType->label.': '.trim($validated['title']));

            return redirect()
                ->route('quiz.university-application.show', $id)
                ->with('success', 'Sertifikat berhasil ditambahkan.');
        }

        // Unique (aplikasi, jenis) dijaga di kode sejak migration
        // allow_multiple_application_documents: kunci aplikasi dulu.
        DB::transaction(function () use ($application, $documentType, $documentTypeId, $validated, $request) {
        UniversityApplication::whereKey($application->id)->lockForUpdate()->first();

        $existing = ApplicationDocument::where('application_id', $application->id)
            ->where('document_type_id', $documentTypeId)
            ->first();

        if ($existing) {
            ApplicationDocumentHistory::create([
                'application_document_id' => $existing->id,
                'file_path' => $existing->file_path,
                'original_filename' => $existing->original_filename,
                'uploaded_by_user_id' => $existing->uploaded_by_user_id,
                'uploaded_at' => $existing->uploaded_at,
                'replaced_at' => now(),
                'review_status' => $existing->review_status,
                'review_note' => $existing->review_note,
                'reviewed_by_user_id' => $existing->reviewed_by_user_id,
                'reviewed_at' => $existing->reviewed_at,
            ]);
        }

        $relativePath = $this->storeDocumentFile($validated['document']);

        ApplicationDocument::updateOrCreate(
            [
                'application_id' => $application->id,
                'document_type_id' => $documentTypeId,
            ],
            [
                'file_path' => $relativePath,
                'original_filename' => $validated['document']->getClientOriginalName(),
                'uploaded_by_user_id' => $request->user()->id,
                'uploaded_at' => now(),
                // Dokumen dari INA (Offer Letter, JW, VISA) sudah final, tidak
                // perlu direview -- langsung approved. Dokumen student yang
                // diupload admin atas nama student tetap pending (direview ulang).
                'review_status' => $documentType->isAdminProvided() ? ApplicationDocument::REVIEW_APPROVED : ApplicationDocument::REVIEW_PENDING,
                'review_note' => null,
                'reviewed_by_user_id' => $documentType->isAdminProvided() ? $request->user()->id : null,
                'reviewed_at' => $documentType->isAdminProvided() ? now() : null,
            ]
        );
        });

        $this->notifyStudentOfInaDocument($application, $documentType, $documentType->label);

        // Sama dengan upload oleh siswa (ApplicationDocumentController): dokumen yang sama langsung dipakai juga
        // di kampus lain siswa ini yang memintanya (status Pending, tetap direview per kampus).
        $shared = $documentType->isAdminProvided() ? 0 : UniversityApplication::where('student_id', $application->student_id)
            ->whereKeyNot($application->getKey())
            ->where('status', '!=', UniversityApplication::STATUS_CANCELLED)
            ->get()
            ->sum(fn (UniversityApplication $other) => $other->fillDocumentsFromSiblings());

        return redirect()
            ->route('quiz.university-application.show', $id)
            ->with('success', 'Dokumen berhasil diupload.'.($shared ? ' Dokumen ini juga dipakai di '.$shared.' kampus lain siswa ini yang memintanya.' : ''));
    }

    /**
     * FASE 2 (Alur Pembayaran 2 Arah Apply Kampus, 10 September 2026) --
     * dulu admin isi manual nominal Registration Fee (registration_fee_amount)
     * DAN Departure Fee (REUSE kolom deposit_fee_china_amount yang sudah
     * ada, lihat migration add_admission_status_to_university_applications_
     * table) untuk 1 aplikasi lewat form gabungan ini.
     *
     * FIX v2 (permintaan user, 16 September 2026): Registration Fee TIDAK
     * LAGI diisi manual di sini -- sekarang otomatis di-snapshot dari
     * Registration Fee yang sudah ditentukan admin DI DEPAN per Course
     * (lihat UniversityProfileDegree::registration_fee_amount &
     * ApplyController::store()), supaya siswa bisa langsung lanjut bayar
     * begitu submit tanpa nunggu admin isi nominal dulu. Method ini
     * sekarang HANYA menangani Departure Fee (deposit_fee_china_amount) --
     * registration_fee_amount ditampilkan read-only saja di halaman detail
     * aplikasi (lihat blade-nya).
     *
     * Nominal yang sudah pernah dibayar (ada ApplicationPayment berstatus
     * 'paid' untuk purpose itu) SENGAJA tetap boleh diedit di sini -- form
     * ini cuma mengubah UniversityApplication::deposit_fee_china_amount
     * (dipakai untuk transaksi BERIKUTNYA kalau ada), TIDAK menyentuh baris
     * application_payments yang sudah selesai.
     */
    public function updateFees(Request $request, string $id): RedirectResponse
    {
        $application = UniversityApplication::findOrFail($id);
        $this->assertVisibleApplication($request->user(), $application);

        // Transfer manual (13 November 2026): admin menandai Registration Fee lunas, efeknya sama dengan bayar lewat gateway.
        if ($request->input('paid') === 'manual') {
            $payment = DB::transaction(function () use ($id) {
                $application = UniversityApplication::whereKey($id)->lockForUpdate()->firstOrFail();
                $amount = $application->registrationFeeToCharge();

                // Sama dengan kunci di halaman Formulir & Dokumen: belum ada yang lunas, menunggu upgrade, atau ada tagihan pelunasan.
                $locked = $application->registration_fee_due || $application->isAwaitingUpgradePayment()
                    || ! $application->payments()->where('purpose', ApplicationPayment::PURPOSE_REGISTRATION_FEE)->where('status', ApplicationPayment::STATUS_PAID)->exists();

                if ($application->isCancelled() || ! $locked || $amount <= 0) {
                    return null;
                }

                return $application->payments()->create([
                    'purpose' => ApplicationPayment::PURPOSE_REGISTRATION_FEE,
                    'order_id' => 'MANUAL'.now()->format('ymd').strtoupper(Str::random(8)),
                    'gateway' => 'manual',
                    'payment_method' => 'Transfer Manual',
                    'amount' => $amount,
                    'status' => ApplicationPayment::STATUS_PAID,
                    'paid_at' => now(),
                    'raw_callback' => ['recorded_by' => auth()->id()],
                ]);
            });

            if (! $payment) {
                return back()->withErrors(['balance' => 'Registration Fee tidak bisa ditandai lunas (sudah lunas, dibatalkan, atau nominal belum diatur).']);
            }

            app(FormPaymentController::class)->openApplicationAfterPayment($payment);

            return redirect()
                ->route('quiz.university-application.show', $id)
                ->with('success', 'Registration Fee Rp '.number_format($payment->amount, 0, ',', '.').' ditandai lunas. Formulir & Upload Dokumen student sudah terbuka.');
        }

        // Kirim ulang link tagihan pelunasan yang sudah aktif lewat WhatsApp gateway (18 November 2026).
        // Juga untuk kekurangan setelah upgrade jurusan (23 November 2026): tagihannya sudah aktif sejak jurusan diubah.
        if ($request->input('balance') === 'remind') {
            abort_if($application->isCancelled(), 422);

            if (! $application->registration_fee_due) {
                return back()->withErrors(['balance' => 'Belum ada tagihan pelunasan yang aktif untuk aplikasi ini.']);
            }

            [$sent, $note] = $this->sendBalanceNotice($application, (int) $application->registration_fee_due);

            return back()->with($sent ? 'success' : 'warning', $note);
        }

        // Tagihan pelunasan DP 50% (12 November 2026): admin yang memutuskan dikirim atau dibatalkan.
        if ($request->filled('balance')) {
            abort_if($application->isAwaitingUpgradePayment() || $application->isCancelled(), 422);
            $send = $request->input('balance') === 'send';
            $remaining = $application->registrationFeeRemaining();

            if ($send && $remaining <= 0) {
                return back()->withErrors(['balance' => 'Registration Fee aplikasi ini sudah lunas.']);
            }

            $application->update(['registration_fee_due' => $send ? $remaining : null]);

            // Tombol "Tagih & kirim via WhatsApp" di daftar kampus (18 November 2026): langsung kirim link bayarnya.
            if ($send && $request->boolean('notify_wa')) {
                [$sent, $note] = $this->sendBalanceNotice($application, $remaining);

                return back()->with($sent ? 'success' : 'warning', 'Tagihan pelunasan Rp '.number_format($remaining, 0, ',', '.').' sudah aktif. '.$note);
            }

            return redirect()
                ->route('quiz.university-application.show', $id)
                ->with('success', $send
                    ? 'Tagihan pelunasan Rp '.number_format($remaining, 0, ',', '.').' sudah aktif. Student bisa membayarnya dari halaman aplikasinya.'
                    : 'Tagihan pelunasan dibatalkan.');
        }

        $validated = $request->validate([
            'deposit_fee_china_amount' => 'nullable|integer|min:0',
        ]);

        $application->update([
            'deposit_fee_china_amount' => $validated['deposit_fee_china_amount'] ?? null,
        ]);

        return redirect()
            ->route('quiz.university-application.show', $id)
            ->with('success', 'Nominal Departure Fee berhasil disimpan.');
    }

    /**
     * Upload / ganti / hapus kwitansi pembayaran (jpg, png, pdf; opsional) di card Payment (20 November 2026).
     * File disimpan privat (ApplicationFiles::PAYMENT_RECEIPTS), dibuka lewat route payment-receipt.
     */
    public function updatePaymentReceipt(Request $request, string $id): RedirectResponse
    {
        $application = UniversityApplication::findOrFail($id);
        $this->assertVisibleApplication($request->user(), $application);
        abort_unless($request->user()->canAccessPaymentReceipt(), 403);

        $request->validate([
            'payment_receipt' => 'nullable|file|max:5120|mimes:jpg,jpeg,png,pdf',
            'remove_payment_receipt' => 'nullable|boolean',
        ], [
            'payment_receipt.mimes' => 'Kwitansi harus berformat JPG, PNG, atau PDF.',
            'payment_receipt.max' => 'Ukuran kwitansi maksimal 5 MB.',
        ]);

        if ($request->hasFile('payment_receipt')) {
            $file = $request->file('payment_receipt');
            $originalName = $file->getClientOriginalName();
            $path = ApplicationFiles::store($file, ApplicationFiles::PAYMENT_RECEIPTS);
            $oldPath = $application->payment_receipt_path;

            $application->update([
                'payment_receipt_path' => $path,
                'payment_receipt_name' => Str::limit($originalName, 250, ''),
            ]);
            ApplicationFiles::delete($oldPath);

            return back()->with('success', 'Kwitansi pembayaran berhasil diupload.');
        }

        if ($request->boolean('remove_payment_receipt') && $application->payment_receipt_path) {
            $oldPath = $application->payment_receipt_path;
            $application->update(['payment_receipt_path' => null, 'payment_receipt_name' => null]);
            ApplicationFiles::delete($oldPath);

            return back()->with('success', 'Kwitansi pembayaran dihapus.');
        }

        return back()->with('warning', 'Tidak ada file kwitansi yang dipilih.');
    }

    /** Lihat kwitansi pembayaran (PDF/gambar dibuka di browser; ?download=1 untuk unduh). */
    public function paymentReceipt(Request $request, string $id)
    {
        $application = UniversityApplication::with('student')->findOrFail($id);
        $this->assertVisibleApplication($request->user(), $application);
        abort_unless($request->user()->canAccessPaymentReceipt(), 403);

        return $this->downloadFile(
            $application->payment_receipt_path,
            $application->student,
            'kwitansi-'.$application->application_no,
            $application->payment_receipt_name,
            ! $request->boolean('download')
        );
    }

    /**
     * Admin isi/ubah Application No (manual) & data paspor student aplikasi
     * ini (13 Oktober 2026). Disimpan ke data Student (Student::savePassport),
     * jadi langsung ikut tampil di tab Progress Student. Boleh dikosongkan.
     */
    public function updatePassport(Request $request, string $id): RedirectResponse
    {
        $application = UniversityApplication::with('student')->findOrFail($id);

        $this->assertVisibleApplication($request->user(), $application);
        abort_if(! $application->student, 404);

        $validated = $request->validate([
            'application_no' => 'nullable|string|max:100',
            'name_pasport' => 'nullable|string|max:100',
            'number_pasport' => 'nullable|string|max:100',
        ]);

        $application->student->savePassport([
            'application_no' => $validated['application_no'] ?? null,
            'name_pasport' => $validated['name_pasport'] ?? null,
            'number_pasport' => $validated['number_pasport'] ?? null,
        ]);

        return redirect()
            ->route('quiz.university-application.show', $id)
            ->with('success', 'Application No & data paspor berhasil disimpan.');
    }

    /**
     * FASE 4 -- admin ubah admission_status manual jadi PROCESSING atau
     * ACCEPTED. UNDER_REVIEW SENGAJA tidak ada di pilihan form ini -- status
     * itu hanya diset otomatis oleh webhook begitu Registration Fee lunas
     * (lihat FormPaymentController::onApplicationPaymentPaid()), bukan
     * pilihan manual admin (kalau admin butuh "mundurkan" status,
     * cukup pilih kosongkan lewat opsi "- Belum diatur -" di bawah).
     */
    public function updateAdmissionStatus(Request $request, string $id): RedirectResponse
    {
        $application = UniversityApplication::findOrFail($id);
        $this->assertVisibleApplication($request->user(), $application);

        // Status "Menunggu Pelunasan" hanya berubah otomatis begitu kekurangan Registration Fee lunas.
        if ($application->isAwaitingUpgradePayment()) {
            return back()->with('error', 'Aplikasi ini masih menunggu pelunasan kekurangan Registration Fee.');
        }

        $validated = $request->validate([
            'admission_status' => ['nullable', 'in:' . implode(',', [
                UniversityApplication::ADMISSION_STATUS_UNDER_REVIEW,
                UniversityApplication::ADMISSION_STATUS_PROCESSING,
                UniversityApplication::ADMISSION_STATUS_ACCEPTED,
            ])],
        ]);

        $application->update([
            'admission_status' => $validated['admission_status'] ?? null,
        ]);

        return redirect()
            ->route('quiz.university-application.show', $id)
            ->with('success', 'Admission status berhasil diperbarui.');
    }

    /**
     * Download file dokumen TERKINI, dengan nama file yang rapi (nama siswa
     * + jenis dokumen), mengikuti pola
     * FrontendController::handbookDownload().
     */
    public function downloadDocument(Request $request, string $id, string $documentId)
    {
        $document = ApplicationDocument::where('application_id', $id)
            ->with(['application.student', 'documentType'])
            ->findOrFail($documentId);

        $this->assertVisibleApplication($request->user(), $document->application);

        return $this->downloadFile(
            $document->file_path,
            $document->application->student ?? null,
            $document->documentType->label ?? 'document',
            $document->original_filename,
            $request->boolean('preview')
        );
    }

    /**
     * Download 1 versi LAMA dari sebuah dokumen (ApplicationDocumentHistory).
     */
    public function downloadDocumentHistory(Request $request, string $id, string $historyId)
    {
        $history = ApplicationDocumentHistory::with(['applicationDocument.application.student', 'applicationDocument.documentType'])
            ->findOrFail($historyId);

        $document = $history->applicationDocument;

        abort_unless($document && $document->application_id === $id, 404);

        $this->assertVisibleApplication($request->user(), $document->application);

        return $this->downloadFile(
            $history->file_path,
            $document->application->student ?? null,
            ($document->documentType->label ?? 'document') . '-old',
            $history->original_filename,
            $request->boolean('preview')
        );
    }

    /**
     * 403 kalau aplikasi ini di LUAR cakupan user (mis. sales scope 'self'
     * yang coba buka/download aplikasi milik student yang BUKAN tanganannya,
     * dengan menebak-nebak ID lewat URL) -- lihat docblock class &
     * App\Helpers\DataScope::visibleStudentIds(). Dipakai di show()/
     * downloadDocument()/downloadDocumentHistory().
     */
    private function assertVisibleApplication($user, UniversityApplication $application): void
    {
        $visibleStudentIds = DataScope::visibleStudentIds($user);

        if ($visibleStudentIds !== null && !in_array($application->student_id, $visibleStudentIds, true)) {
            abort(403);
        }
    }

    /** ?preview=1 membuka PDF/gambar di browser; tanpa itu selalu diunduh. File privat (ApplicationFiles). */
    private function downloadFile(?string $relativePath, $student, string $label, ?string $originalFilename, bool $preview = false)
    {
        $path = ApplicationFiles::path($relativePath);
        abort_unless($path, 404);

        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $studentName = $student ? trim($student->first_name . ' ' . $student->last_name) : 'student';
        $downloadName = Str::slug($studentName . '-' . $label) . '.' . $extension;

        return ApplicationFiles::response($relativePath, $downloadName, ! $preview);
    }

    /** Foto formulir siswa untuk tab Application Form (file privat) -- 19 Oktober 2026. */
    public function formPhoto(Request $request, string $id)
    {
        $application = UniversityApplication::with('formDetail')->findOrFail($id);
        $this->assertVisibleApplication($request->user(), $application);

        return ApplicationFiles::response($application->formDetail?->photo_path);
    }

    /**
     * Notifikasi Card 4 (20 November 2026): hanya untuk dokumen dari INA (Documents from InaStudy).
     * Dikirim setelah halaman selesai merespons (pola sama dengan upload student), jadi upload admin
     * tidak melambat dan kegagalan kirim tidak menggagalkan upload.
     */
    private function notifyStudentOfInaDocument(UniversityApplication $application, DocumentType $documentType, string $label): void
    {
        if (! $documentType->isAdminProvided()) {
            return;
        }

        $applicationId = $application->id;

        app()->terminating(function () use ($applicationId, $label) {
            try {
                $fresh = UniversityApplication::with(['student', 'university'])->find($applicationId);
                if ($fresh) {
                    app(\App\Services\InaStudy\DocumentNotifier::class)->inaDocumentUploaded($fresh, $label);
                }
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Pindahkan file upload ke public/{uploadFolder} dan kembalikan path
     * relatifnya -- sama persis dengan
     * StudentPortal\ApplicationDocumentController::storeDocumentFile(),
     * dipisah di sini karena controller ini beda namespace.
     */
    private function storeDocumentFile($file): string
    {
        return ApplicationFiles::store($file, ApplicationFiles::DOCUMENTS);
    }
}
