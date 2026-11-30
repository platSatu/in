<?php

namespace App\Http\Controllers\Quiz;

use App\Helpers\AdminCrud;
use App\Http\Controllers\Controller;
use App\Models\University;
use App\Models\UniversityProfile;
use App\Models\UniversityProfileDegree;
use App\Models\UniversityProfilePayment;
use App\Models\UniversityProfileScholarship;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class UniversityProfileController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->query('search');

        $userId = Auth::id();
        if ($userId === null) {
            abort(401);
        }

        // Filter opsional ?university_id= dari tombol "Profile (N)" di index
        // University. ID yang tidak valid diabaikan (tampil semua).
        $filterUniversity = $request->filled('university_id')
            ? University::find($request->query('university_id'))
            : null;

        // Sama seperti University sendiri -- daftar Profile boleh dilihat SEMUA
        // admin, tidak lagi dibatasi per pembuat. Pencarian juga mencakup
        // nama kampus.
        $data = UniversityProfile::query()
            ->with('university')
            ->when($filterUniversity, fn ($query) => $query->where('university_id', $filterUniversity->id))
            ->when($search, function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    foreach (['field', 'language', 'status'] as $column) {
                        $q->orWhere($column, 'like', "%{$search}%");
                    }

                    $q->orWhereHas('university', fn ($u) => $u->where('name', 'like', "%{$search}%"));
                });
            })
            ->latest('created_at')
            ->paginate(10)
            ->withQueryString();

        return view('quiz.university-profile.index', compact('data', 'filterUniversity'));
    }

    // public function create()
    // {
    //     $userId = Auth::id();
    //     if ($userId === null) {
    //         abort(401);
    //     }

    //     $universities = University::query()
    //         ->where('user_id', (string) $userId)
    //         ->orderBy('name')
    //         ->get();

    //     return view('quiz.university-profile.create', compact('universities'));
    // }

    // public function store(Request $request)
    // {
    //     $validated = $request->validate([
    //         'university_id' => 'required|string|exists:universities,id',
    //         'field' => 'required|string|max:255',
    //         'min_budget' => 'nullable|integer|min:0',
    //         'max_budget' => 'nullable|integer|min:0|gte:min_budget',
    //         'language' => 'nullable|string|max:255',
    //         'scholarship_available' => 'required|boolean',
    //         'status' => 'required|in:active,inactive',
    //         'degree' => 'nullable',
    //         'intake' => 'nullable',
    //     ]);

    //     $userId = Auth::id();
    //     if ($userId === null) {
    //         abort(401);
    //     }

    //     $universityOwned = University::query()
    //         ->where('id', $validated['university_id'])
    //         ->where('user_id', (string) $userId)
    //         ->exists();

    //     if (!$universityOwned) {
    //         abort(403, 'University tidak valid untuk user ini.');
    //     }

    //     $validated['user_id'] = (string) $userId;

    //     AdminCrud::create(UniversityProfile::class, $validated);

    //     return redirect()
    //         ->route('quiz.university-profile.index')
    //         ->with('success', 'University Profile berhasil dibuat.');
    // }
public function create(Request $request)
{
    $userId = Auth::id();
    if ($userId === null) {
        abort(401);
    }

    // Eager load 'major' supaya view bisa langsung menampilkan Major dari
    // university yang terkunci (dipakai untuk field "Major" yang di-disable).
    // Daftar university di dropdown ini SEMUA university (tidak dibatasi
    // pembuatnya) -- admin manapun boleh bikin Profile untuk university
    // manapun.
    $universities = University::with('major')
        ->orderBy('name')
        ->get();

    $selectedUniversityId = $request->query('university_id');

    return view('quiz.university-profile.create', compact('universities', 'selectedUniversityId'));
}

public function store(Request $request)
{
    $validated = $request->validate([
        'university_id' => 'required|string|exists:universities,id',
        // Degree Title / Key Courses / Entry Requirements: hasil perbandingan
        // dengan brosur kampus (mis. NUAA) — semuanya opsional karena
        // kebutuhan tiap kampus beda-beda, tidak semua profile perlu diisi.
        'degree_title' => 'nullable|string|max:255',
        'key_courses' => 'nullable|string',
        // FIX (permintaan user, 16 September 2026): Entry Requirements
        // sekarang dikirim sebagai array (1 baris input per syarat, lihat
        // create.blade.php) -- digabung jadi 1 string dipisah baris baru
        // sebelum disimpan (lihat blok di bawah setelah validasi), kolom di
        // DB tetap 1 string, tidak ada migration baru.
        'entry_requirements' => 'nullable|array',
        'entry_requirements.*' => 'nullable|string|max:500',
        'min_budget' => 'nullable|integer|min:0',
        'max_budget' => 'nullable|integer|min:0|gte:min_budget',
        'language' => 'nullable|string|max:255',
        'scholarship_available' => 'required|boolean',
        'status' => 'required|in:active,inactive',
        // Degree/Intake sekarang berupa daftar baris ("add row" di form,
        // sama polanya dengan upload foto album) — semuanya opsional karena
        // tidak semua kampus datanya lengkap.
        //
        // FIX (15 September 2026, permintaan user -- flow "pilih kampus ->
        // degree -> jurusan" di /universities): 1 baris sekarang jadi 1
        // "Course" utuh di bawah Degree terpilih (bukan cuma degree/intake/
        // duration lagi) -- course_name/starting_date/application_deadline/
        // language/tuition_fee ditambahkan di sini. 'degree' dibatasi ke 4
        // pilihan tetap (lihat UniversityProfileDegree::DEGREES) supaya
        // konsisten dipakai sebagai langkah filter pertama di halaman publik.
        'degree_intakes' => 'nullable|array',
        'degree_intakes.*.degree' => ['nullable', 'string', Rule::in(UniversityProfileDegree::DEGREES)],
        'degree_intakes.*.course_name' => 'nullable|string|max:255',
        'degree_intakes.*.intake' => 'nullable|string|max:255',
        'degree_intakes.*.duration' => 'nullable|string|max:255',
        'degree_intakes.*.starting_date' => 'nullable|date',
        'degree_intakes.*.application_deadline' => 'nullable|date',
        'degree_intakes.*.language' => 'nullable|string|max:255',
        'degree_intakes.*.tuition_fee' => 'nullable|integer|min:0',
        // FIX (permintaan user, 16 September 2026): Registration Fee (Rp) &
        // CSCA Subject sekarang diisi DI SINI per Course, gantinya alur isi
        // manual admin per-aplikasi SETELAH siswa submit -- lihat
        // ApplyController::store() & migration add_registration_fee_and_
        // csca_subject_to_university_profile_degrees_table.
        'degree_intakes.*.registration_fee_amount' => 'nullable|integer|min:0',
        // Switch "Bayar di belakang" Registration Fee (30 November 2026), lihat UniversityProfileDegree.
        'degree_intakes.*.registration_fee_pay_later' => 'nullable|boolean',
        // FIX (permintaan user, 16 September 2026): CSCA Subject sekarang
        // checkbox, bisa dicentang LEBIH DARI SATU -- dikirim sebagai array
        // (degree_intakes[X][csca_subject][]), bukan 1 string lagi.
        'degree_intakes.*.csca_subject' => 'nullable|array',
        'degree_intakes.*.csca_subject.*' => ['string', Rule::in(UniversityProfileDegree::CSCA_SUBJECTS)],
        // Payment: daftar rincian biaya ("add row" juga), pilih lokasi bayar
        // (Indonesia / China) + nama item + jumlah — semuanya opsional.
        // 'fee_type' (ditambahkan fase 4, fitur Apply Kampus) dipakai supaya
        // sistem tahu baris mana yang "Registration Fee" tanpa menebak dari
        // teks nama bebas -- lihat migration add_fee_type_to_university_profile_payments_table.
        'payments' => 'nullable|array',
        'payments.*.location' => 'nullable|in:indonesia,china',
        'payments.*.name' => 'nullable|string|max:255',
        'payments.*.amount' => 'nullable|integer|min:0',
        'payments.*.fee_type' => 'nullable|in:registration_fee,tuition_fee,dormitory_fee,deposit_china,other',
        // Scholarship: daftar rincian beasiswa ("add row" juga, sama pola
        // dengan Payment), ditampilkan di form cuma kalau
        // scholarship_available dipilih "Yes" -- tapi validasinya tetap
        // jalan seperti biasa, tidak digantung ke nilai scholarship_available
        // (kalau browser kirim baris kosong karena section-nya disembunyikan,
        // baris itu dibuang lewat filter isNotEmpty di bawah).
        'scholarships' => 'nullable|array',
        'scholarships.*.name' => 'nullable|string|max:255',
        'scholarships.*.degree' => ['nullable', 'string', Rule::in(UniversityProfileDegree::DEGREES)],
        'scholarships.*.details' => 'nullable|string|max:2000',
        // Kolom lama, dibawa hidden dari form Edit supaya datanya tidak hilang.
        'scholarships.*.price' => 'nullable|integer|min:0',
        'scholarships.*.currency' => ['nullable', 'string', Rule::in(UniversityProfileScholarship::CURRENCIES)],
    ]);

    $userId = Auth::id();
    if ($userId === null) {
        abort(401);
    }

    // Tidak lagi dibatasi ->where('user_id', ...) -- university boleh milik
    // admin manapun, yang penting id-nya valid/ada.
    $university = University::with('major')
        ->where('id', $validated['university_id'])
        ->first();

    if (!$university) {
        abort(403, 'University tidak valid.');
    }

    // Buang baris Course/Degree yang SEMUA kolomnya kosong (bukan disimpan
    // sebagai baris kosong) -- dicek ke SEMUA kolom baru juga, supaya baris
    // yang cuma diisi mis. course_name + tuition_fee (tanpa degree/intake)
    // tetap ikut kesimpan, bukan malah dianggap "kosong" dan terbuang.
    $degreeIntakeRows = collect($validated['degree_intakes'] ?? [])
        ->filter(fn ($row) => filled($row['degree'] ?? null)
            || filled($row['course_name'] ?? null)
            || filled($row['intake'] ?? null)
            || filled($row['duration'] ?? null)
            || filled($row['starting_date'] ?? null)
            || filled($row['application_deadline'] ?? null)
            || filled($row['language'] ?? null)
            || filled($row['tuition_fee'] ?? null)
            || filled($row['registration_fee_amount'] ?? null)
            || filled($row['csca_subject'] ?? null))
        ->values();

    unset($validated['degree_intakes']);

    // Sama seperti degree/intake di atas — buang baris payment yang
    // semuanya kosong.
    $paymentRows = collect($validated['payments'] ?? [])
        ->filter(fn ($row) => filled($row['location'] ?? null) || filled($row['name'] ?? null) || filled($row['amount'] ?? null) || filled($row['fee_type'] ?? null))
        ->values();

    unset($validated['payments']);

    // Sama seperti degree/intake & payment di atas — buang baris scholarship
    // yang semuanya kosong (termasuk baris kosong yang ikut terkirim kalau
    // section-nya sempat disembunyikan JS pas scholarship_available "No").
    $scholarshipRows = collect($validated['scholarships'] ?? [])
        ->filter(fn ($row) => filled($row['name'] ?? null) || filled($row['degree'] ?? null) || filled($row['details'] ?? null))
        ->values();

    unset($validated['scholarships']);

    $validated['user_id'] = (string) $userId;

    // "Field" sekarang diturunkan otomatis dari Major yang terpasang di
    // University terpilih (bukan input manual lagi) — dikosongkan (bukan
    // null) kalau University itu belum punya Major, karena kolom `field`
    // di tabel ini NOT NULL tanpa default (lihat kasus serupa
    // `status`/`logo`/`banner` di tabel `universities`).
    // Catatan: tabel `university_profiles` TIDAK punya kolom `degree`/
    // `intake` sama sekali (sempat dikira ada — lihat riwayat error 1054
    // "Unknown column 'degree'"), jadi kedua field itu sengaja tidak diisi
    // di sini; datanya sepenuhnya hidup di tabel `university_profile_degrees`.
    $validated['field'] = optional($university->major)->name ?? '';

    // FIX (permintaan user, 16 September 2026): gabung baris-baris Entry
    // Requirements (array dari "add row" di create.blade.php) jadi 1 string
    // dipisah baris baru sebelum disimpan -- kolom `entry_requirements` di
    // tabel `university_profiles` tetap 1 string, tidak berubah tipenya.
    $validated['entry_requirements'] = collect($validated['entry_requirements'] ?? [])
        ->map(fn ($item) => trim((string) $item))
        ->filter()
        ->implode("\n");

    $profile = AdminCrud::create(UniversityProfile::class, $validated);

    foreach ($degreeIntakeRows as $index => $row) {
        UniversityProfileDegree::create([
            'user_id' => (string) $userId,
            'university_profile_id' => $profile->id,
            'degree' => $row['degree'] ?? null,
            'course_name' => $row['course_name'] ?? null,
            'intake' => $row['intake'] ?? null,
            'duration' => $row['duration'] ?? null,
            'starting_date' => $row['starting_date'] ?? null,
            'application_deadline' => $row['application_deadline'] ?? null,
            'language' => $row['language'] ?? null,
            'tuition_fee' => $row['tuition_fee'] ?? null,
            'registration_fee_amount' => $row['registration_fee_amount'] ?? null,
            'registration_fee_pay_later' => (bool) ($row['registration_fee_pay_later'] ?? false),
            'csca_subject' => $row['csca_subject'] ?? null,
            'sort_order' => $index,
        ]);
    }

    foreach ($paymentRows as $index => $row) {
        UniversityProfilePayment::create([
            'user_id' => (string) $userId,
            'university_profile_id' => $profile->id,
            'location' => $row['location'] ?? null,
            'name' => $row['name'] ?? null,
            'amount' => $row['amount'] ?? null,
            'fee_type' => $row['fee_type'] ?? null,
            'sort_order' => $index,
        ]);
    }

    foreach ($scholarshipRows as $index => $row) {
        UniversityProfileScholarship::create([
            'user_id' => (string) $userId,
            'university_profile_id' => $profile->id,
            'name' => $row['name'] ?? null,
            'degree' => $row['degree'] ?? null,
            'details' => $row['details'] ?? null,
            'price' => $row['price'] ?? null,
            'currency' => $row['currency'] ?? null,
            'sort_order' => $index,
        ]);
    }

    // Kembali ke halaman "profile" University (quiz.university.show) — di
    // situ juga sudah ada tombol +Add Album, jadi user tetap bisa lanjut
    // menambahkan album dari sana kalau mau.
    return redirect()
        ->route('quiz.university.show', $validated['university_id'])
        ->with('success', 'University Profile berhasil dibuat.');
}


    public function edit(string $id)
    {
        $userId = Auth::id();
        if ($userId === null) {
            abort(401);
        }

        $data = AdminCrud::findOrFail(UniversityProfile::class, $id, null, ['university', 'degrees', 'payments', 'scholarships']);

        $universities = University::query()
            ->orderBy('name')
            ->get();

        return view('quiz.university-profile.edit', compact('data', 'universities'));
    }

    public function update(Request $request, string $id)
    {
        $userId = Auth::id();
        if ($userId === null) {
            abort(401);
        }

        AdminCrud::findOrFail(UniversityProfile::class, $id, null);

        // Catatan: 'degree'/'intake' sengaja tidak divalidasi di sini lewat
        // kolom langsung — tabel `university_profiles` tidak punya kolom itu
        // (lihat catatan di store()), datanya sekarang di tabel
        // `university_profile_degrees` lewat 'degree_intakes' di bawah.
        $validated = $request->validate([
            'university_id' => 'required|string|exists:universities,id',
            // FIX (permintaan user, 16 September 2026): dulu 'required' di sini
            // padahal di store() field ini malah tidak wajib diisi manual sama
            // sekali (auto-terisi dari Major University, lihat catatan di
            // store()) -- disamakan jadi nullable supaya konsisten, tidak
            // mendadak wajib pas edit.
            'field' => 'nullable|string|max:255',
            'degree_title' => 'nullable|string|max:255',
            'key_courses' => 'nullable|string',
            // FIX (permintaan user, 16 September 2026): sama seperti store()
            // -- Entry Requirements sekarang array (1 baris input per
            // syarat), digabung jadi 1 string di bawah sebelum disimpan.
            'entry_requirements' => 'nullable|array',
            'entry_requirements.*' => 'nullable|string|max:500',
            'min_budget' => 'nullable|integer|min:0',
            'max_budget' => 'nullable|integer|min:0|gte:min_budget',
            'language' => 'nullable|string|max:255',
            'scholarship_available' => 'required|boolean',
            'status' => 'required|in:active,inactive',
            // Degree/Intake & Payment: sama pola "add row" dengan store().
            // Baris Degree/Intake disinkronkan lewat ID-nya (lihat sinkronisasi
            // di bawah); Payment & Scholarship tetap diganti seluruhnya.
            'degree_intakes' => 'nullable|array',
            // ID baris yang sudah ada (dikirim hidden input di form edit); kosong = baris baru.
            'degree_intakes.*.id' => 'nullable|uuid',
            'degree_intakes.*.degree' => ['nullable', 'string', Rule::in(UniversityProfileDegree::DEGREES)],
            'degree_intakes.*.course_name' => 'nullable|string|max:255',
            'degree_intakes.*.intake' => 'nullable|string|max:255',
            'degree_intakes.*.duration' => 'nullable|string|max:255',
            'degree_intakes.*.starting_date' => 'nullable|date',
            'degree_intakes.*.application_deadline' => 'nullable|date',
            'degree_intakes.*.language' => 'nullable|string|max:255',
            'degree_intakes.*.tuition_fee' => 'nullable|integer|min:0',
            'degree_intakes.*.registration_fee_amount' => 'nullable|integer|min:0',
            // Switch "Bayar di belakang" Registration Fee (30 November 2026), lihat UniversityProfileDegree.
            'degree_intakes.*.registration_fee_pay_later' => 'nullable|boolean',
            'degree_intakes.*.csca_subject' => 'nullable|array',
            'degree_intakes.*.csca_subject.*' => ['string', Rule::in(UniversityProfileDegree::CSCA_SUBJECTS)],
            'payments' => 'nullable|array',
            'payments.*.location' => 'nullable|in:indonesia,china',
            'payments.*.name' => 'nullable|string|max:255',
            'payments.*.amount' => 'nullable|integer|min:0',
            'payments.*.fee_type' => 'nullable|in:registration_fee,tuition_fee,dormitory_fee,deposit_china,other',
            // Scholarship: sama pola "add row" dengan store() -- seluruh
            // baris lama diganti dengan baris yang dikirim form ini (lihat
            // sinkronisasi delete+recreate di bawah).
            'scholarships' => 'nullable|array',
            'scholarships.*.name' => 'nullable|string|max:255',
            'scholarships.*.degree' => ['nullable', 'string', Rule::in(UniversityProfileDegree::DEGREES)],
            'scholarships.*.details' => 'nullable|string|max:2000',
            // Kolom lama, dibawa hidden dari form Edit supaya datanya tidak hilang.
            'scholarships.*.price' => 'nullable|integer|min:0',
            'scholarships.*.currency' => ['nullable', 'string', Rule::in(UniversityProfileScholarship::CURRENCIES)],
        ]);

        // Tidak lagi dibatasi ->where('user_id', ...) -- cukup pastikan id-nya valid.
        $universityOwned = University::query()
            ->where('id', $validated['university_id'])
            ->exists();

        if (!$universityOwned) {
            abort(403, 'University tidak valid.');
        }

        // Kolom `field` di tabel `university_profiles` NOT NULL tanpa default
        // (lihat catatan di store()) -- sekarang divalidasi nullable supaya
        // tidak mendadak wajib diisi pas edit, jadi di sini dijaga jangan
        // sampai null ikut dikirim ke DB (disamakan dengan fallback '' yang
        // dipakai store()).
        $validated['field'] = $validated['field'] ?? '';

        // FIX (permintaan user, 16 September 2026): sama seperti store() --
        // gabung baris-baris Entry Requirements jadi 1 string dipisah baris
        // baru sebelum disimpan.
        $validated['entry_requirements'] = collect($validated['entry_requirements'] ?? [])
            ->map(fn ($item) => trim((string) $item))
            ->filter()
            ->implode("\n");

        // Buang baris Course/Degree & payment yang semuanya kosong (sama
        // logikanya dengan store()).
        $degreeIntakeRows = collect($validated['degree_intakes'] ?? [])
            ->filter(fn ($row) => filled($row['degree'] ?? null)
                || filled($row['course_name'] ?? null)
                || filled($row['intake'] ?? null)
                || filled($row['duration'] ?? null)
                || filled($row['starting_date'] ?? null)
                || filled($row['application_deadline'] ?? null)
                || filled($row['language'] ?? null)
                || filled($row['tuition_fee'] ?? null)
                || filled($row['registration_fee_amount'] ?? null)
                || filled($row['csca_subject'] ?? null))
            ->values();

        $paymentRows = collect($validated['payments'] ?? [])
            ->filter(fn ($row) => filled($row['location'] ?? null) || filled($row['name'] ?? null) || filled($row['amount'] ?? null) || filled($row['fee_type'] ?? null))
            ->values();

        $scholarshipRows = collect($validated['scholarships'] ?? [])
            ->filter(fn ($row) => filled($row['name'] ?? null) || filled($row['degree'] ?? null) || filled($row['details'] ?? null))
            ->values();

        unset($validated['degree_intakes'], $validated['payments'], $validated['scholarships']);

        $profile = AdminCrud::update(UniversityProfile::class, $id, $validated, null);

        // Sinkronisasi baris Degree/Intake (13 November 2026): baris yang sudah ada DIPERBARUI memakai
        // ID-nya sendiri, baris baru dibuat, baris yang dibuang admin baru dihapus. ID baris Course
        // dipakai form Apply student & aplikasi yang sudah masuk (degree_intake_id), jadi kalau semua
        // baris dihapus lalu dibuat ulang (cara lama), student yang halaman Apply-nya sudah terbuka
        // ditolak "The selected degree intake id is invalid" dan aplikasi lama kehilangan acuannya.
        $keptDegreeIds = [];
        foreach ($degreeIntakeRows as $index => $row) {
            $attributes = [
                'degree' => $row['degree'] ?? null,
                'course_name' => $row['course_name'] ?? null,
                'intake' => $row['intake'] ?? null,
                'duration' => $row['duration'] ?? null,
                'starting_date' => $row['starting_date'] ?? null,
                'application_deadline' => $row['application_deadline'] ?? null,
                'language' => $row['language'] ?? null,
                'tuition_fee' => $row['tuition_fee'] ?? null,
                'registration_fee_amount' => $row['registration_fee_amount'] ?? null,
                'registration_fee_pay_later' => (bool) ($row['registration_fee_pay_later'] ?? false),
                'csca_subject' => $row['csca_subject'] ?? null,
                'sort_order' => $index,
            ];
            // whereKey dibatasi ke baris milik profile ini, jadi ID dari form tidak bisa menyentuh profile lain.
            $existing = filled($row['id'] ?? null) ? $profile->degrees()->whereKey($row['id'])->first() : null;

            if ($existing) {
                $existing->update($attributes);
                $keptDegreeIds[] = $existing->getKey();
            } else {
                $keptDegreeIds[] = UniversityProfileDegree::create($attributes + [
                    'user_id' => (string) $userId,
                    'university_profile_id' => $profile->id,
                ])->getKey();
            }
        }

        // Baris yang tidak ada lagi di form (dihapus admin). Kalau $keptDegreeIds kosong, semua baris dihapus.
        $profile->degrees()->when($keptDegreeIds, fn ($query) => $query->whereKeyNot($keptDegreeIds))->delete();

        // Payment & Scholarship tetap pakai pola lama (hapus & buat ulang): tidak ada tabel lain yang
        // mereferensikan baris-barisnya lewat ID.
        $profile->payments()->delete();
        foreach ($paymentRows as $index => $row) {
            UniversityProfilePayment::create([
                'user_id' => (string) $userId,
                'university_profile_id' => $profile->id,
                'location' => $row['location'] ?? null,
                'name' => $row['name'] ?? null,
                'amount' => $row['amount'] ?? null,
                'fee_type' => $row['fee_type'] ?? null,
                'sort_order' => $index,
            ]);
        }

        $profile->scholarships()->delete();
        foreach ($scholarshipRows as $index => $row) {
            UniversityProfileScholarship::create([
                'user_id' => (string) $userId,
                'university_profile_id' => $profile->id,
                'name' => $row['name'] ?? null,
                'degree' => $row['degree'] ?? null,
                'details' => $row['details'] ?? null,
                'price' => $row['price'] ?? null,
                'currency' => $row['currency'] ?? null,
                'sort_order' => $index,
            ]);
        }

        // Sehabis edit, kembali lagi ke halaman "profile" University-nya
        // (bukan ke index list profile global).
        return redirect()
            ->route('quiz.university.show', $validated['university_id'])
            ->with('success', 'University Profile berhasil diupdate.');
    }

    public function destroy(string $id)
    {
        $userId = Auth::id();
        if ($userId === null) {
            abort(401);
        }

        // Ambil dulu university_id-nya sebelum dihapus, supaya redirect bisa
        // kembali ke halaman profile University yang sesuai.
        $existing = AdminCrud::findOrFail(UniversityProfile::class, $id, null);
        $universityId = $existing->university_id;

        AdminCrud::delete(UniversityProfile::class, $id, null);

        return redirect()
            ->route('quiz.university.show', $universityId)
            ->with('success', 'University Profile berhasil dihapus.');
    }
}
