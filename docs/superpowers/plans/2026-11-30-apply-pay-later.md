# Apply "Bayar di Belakang" Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Admin bisa menandai jurusan (Course) sebagai "Bayar di belakang": siswa apply tanpa bayar di awal, Formulir & Dokumen langsung terbuka, Registration Fee ditagih admin belakangan lewat tombol tagih yang sudah ada.

**Architecture:** Satu kolom boolean `registration_fee_pay_later` di `university_profile_degrees` (setting) dan di `university_applications` (snapshot saat aplikasi dibuat, lewat `UniversityApplication::courseSnapshot()`). Semua keputusan "fee sudah terbuka / ikut bundle / DP 50%" dipusatkan di method model `UniversityApplication`; controller & view hanya memanggilnya. Tagihan belakang memakai mekanisme `registration_fee_due` + "Tagih & kirim via WhatsApp" yang sudah ada.

**Tech Stack:** Laravel (PHP 8.3), Blade, MySQL (XAMPP).

**Spec:** `docs/superpowers/specs/2026-11-30-apply-pay-later-and-wa-verification-design.md` (Topik 1 saja; Topik 2 menunggu keputusan keamanan, plan terpisah).

## Global Constraints

- Default `registration_fee_pay_later = false` → semua data & alur lama tidak berubah.
- Nominal Registration Fee tetap wajib > 0 untuk kedua mode; fee 0 tetap ditolak dengan `ApplyController::FEE_MISSING_MESSAGE`.
- Mode di-snapshot ke aplikasi; mengubah switch di Course tidak mengubah aplikasi yang sudah ada.
- DP 50% hanya jika aplikasi aktif (tidak cancelled) siswa > 1 **dan tidak ada satu pun** yang bayar di belakang. Bayar-di-belakang selalu ditagih penuh.
- Batas `ApplyController::CART_MAX` (2 kampus aktif) berlaku untuk kedua mode.
- Tagihan belakang **tidak mengunci** Formulir & Dokumen (sama dengan perilaku pelunasan sejak 23 November 2026: gerbang hanya mengecek "fee sudah terbuka").
- Teks portal siswa berbahasa Inggris, teks admin berbahasa Indonesia (mengikuti halaman yang ada). Komentar kode berbahasa Indonesia bertanggal, mengikuti gaya file.
- Verifikasi: proyek tidak punya test domain & lingkungan ini tidak bisa menjalankan aplikasi (vendor/DB ada di komputer user). Tiap task diverifikasi dengan `php -l` + review diff; checklist uji manual di Task 6 dijalankan user di XAMPP setelah `php artisan migrate`.

## Review Focus

1. Cart campuran (A bayar belakang + B bayar muka): B dibayar **penuh**, A tidak ikut transaksi B, A tidak batal saat B lewat 1 jam. → Task 2 & 3 cek manual #3, #4.
2. Siswa membuka URL bayar aplikasi bayar-belakang sebelum ditagih → diarahkan ke ringkasan aplikasi, tidak bisa membuat transaksi (`init` 422). → Task 3, cek manual #5.
3. Admin "Ubah Kampus/Jurusan" pada aplikasi bayar-belakang yang sudah ditagih → tagihan lama (`registration_fee_due`) ditutup, tidak tertinggal nominal lama. → Task 5, cek manual #8.
4. Admin "Add to InaStudy" (link bayar) ke jurusan bayar-belakang → aplikasi terbuka, tidak masuk nominal link bayar kampus lain. → Task 5, cek manual #9.
5. Pengingat dokumen (`DocumentCompleteness::openApplications`) ikut menjangkau aplikasi bayar-belakang yang Formulirnya sudah terkirim. → Task 3, cek manual #6.

---

### Task 1: Kolom, model & setting switch di Course

**Files:**
- Create: `database/migrations/2026_11_30_090000_add_registration_fee_pay_later.php`
- Modify: `app/Models/UniversityProfileDegree.php` (fillable, casts)
- Modify: `app/Models/UniversityApplication.php` (fillable, casts, `courseSnapshot`, method baru)
- Modify: `app/Http/Controllers/Quiz/UniversityProfileController.php` (validasi + simpan di `store()` & `update()`)
- Modify: `resources/views/quiz/university-profile/create.blade.php`, `edit.blade.php` (switch di baris Course & template `__INDEX__`)

**Interfaces:**
- Produces (dipakai semua task berikut):
  - kolom `registration_fee_pay_later` (boolean, default false) di kedua tabel; cast `'boolean'`.
  - `UniversityApplication::isPayLater(): bool`
  - `UniversityApplication::registrationFeeOpen(): bool` — `isPayLater()` atau ada pembayaran Registration Fee `paid`.
  - `UniversityApplication::scopeRegistrationFeeOpen($query)` — padanan query dari method di atas.
  - `courseSnapshot()` menambah `'registration_fee_pay_later' => (bool) $course->registration_fee_pay_later`.

- [ ] **Step 1:** Migration: `boolean('registration_fee_pay_later')->default(false)` setelah `registration_fee_amount` di `university_profile_degrees`, dan setelah `registration_fee_due` di `university_applications`; `down()` drop keduanya (cek `hasColumn` seperti migration lain).
- [ ] **Step 2:** Model & method di atas.
- [ ] **Step 3:** Controller: rule `'degree_intakes.*.registration_fee_pay_later' => 'nullable|boolean'` di store & update; simpan `(bool) ($row['registration_fee_pay_later'] ?? false)`. Switch saja **tidak** membuat baris kosong dianggap terisi (filter baris tidak diubah).
- [ ] **Step 4:** View: di kolom Registration Fee tiap baris (+ template), `<input type="hidden" value="0">` + `form-switch` checkbox `value="1"` label "Bayar di belakang", `form-text`: "Fee ditagih admin di akhir; siswa tidak bayar saat apply." Edit: tambahkan key ke `$existingDegrees` & baris default.
- [ ] **Step 5:** `php -l` semua file PHP yang diubah → "No syntax errors".

### Task 2: Aturan biaya di model (bundle, DP, overdue)

**Files:** Modify `app/Models/UniversityApplication.php`

**Interfaces:** Consumes Task 1. Produces perilaku baru untuk `registrationFeeToCharge()`, `registrationBundle()`; `scopeOverduePayment` tidak berubah (aplikasi bayar-belakang tidak punya `payment_deadline_at`).

- [ ] **Step 1:** `registrationFeeToCharge()`: kalau `registration_fee_due` → tetap itu. Selain itu `$multiCampus` = jumlah aplikasi non-cancelled siswa > 1 **dan** tidak ada yang `registration_fee_pay_later`; aplikasi bayar-belakang sendiri selalu penuh.
- [ ] **Step 2:** `registrationBundle()`: aplikasi bayar-belakang → `collect([$this])`; selain itu query ditambah `->where('registration_fee_pay_later', false)` supaya kampus bayar-belakang tidak ikut tertagih bersama kampus lain.
- [ ] **Step 3:** `php -l`.

### Task 3: Alur siswa (apply, cart, checkout, bayar, gerbang)

**Files:**
- Modify: `app/Http/Controllers/StudentPortal/ApplyController.php` (`show`, `cart`, `checkout`)
- Modify: `app/Http/Controllers/StudentPortal/ApplicationPaymentController.php` (`show`, `init`)
- Modify: `app/Http/Controllers/StudentPortal/ApplicationFormController.php`, `ApplicationDocumentController.php` (`blockIfRegistrationFeeUnpaid`)
- Modify: `app/Http/Controllers/StudentPortal/ApplicationController.php` (`registrationFeePaid` → `registrationFeeOpen()`)
- Modify: `app/Services/InaStudy/DocumentCompleteness.php` (`openApplications` pakai `registrationFeeOpen()` scope)
- Modify views: `student-portal/apply/show.blade.php`, `apply/cart.blade.php`, `applications/show.blade.php`, `inastudy/index.blade.php`

**Interfaces:** Consumes Task 1–2. Produces konstanta `ApplicationPaymentController::PAY_LATER_MESSAGE` (Inggris): "The Registration Fee for this university is paid later. Our team will send you the payment link when it is due."

- [ ] **Step 1 — checkout:** saat create, aplikasi bayar-belakang: `payment_deadline_at => null`, `admission_status => ADMISSION_STATUS_UNDER_REVIEW` (sama efeknya dengan yang dilakukan pembayaran pertama). Redirect: aplikasi pertama yang **bukan** bayar-belakang → halaman bayar; kalau semua bayar-belakang → `student-portal.applications.show` (aplikasi pertama) dengan pesan sukses yang sama.
- [ ] **Step 2 — cart():** `$unpaid` tambah `->where('registration_fee_pay_later', false)`. `isDeposit` = (jumlah item + aplikasi lain) > 1 **dan** tidak ada item yang course-nya bayar-belakang **dan** tidak ada aplikasi aktif siswa yang bayar-belakang. Kirim ke view `hasPayNow` (ada item bayar-muka).
- [ ] **Step 3 — show():** kirim `lockedCoursePayLater`. View: kotak fee menampilkan nominal + teks "Paid later — our team will send you the payment link." bila bayar-belakang.
- [ ] **Step 4 — cart view:** item bayar-belakang: harga penuh dengan label "Pay later", tidak dijumlahkan ke "Pay now"; tombol "Checkout & Pay" menjadi "Checkout" dan catatan 1 jam disembunyikan bila `! $hasPayNow`.
- [ ] **Step 5 — pembayaran:** di `show()` & `init()`, purpose registration_fee + `isPayLater()` + `registration_fee_due` kosong → `show` redirect ke `student-portal.applications.show` dengan `status` = `PAY_LATER_MESSAGE`; `init` → JSON 422 pesan sama. Sudah ditagih (`registration_fee_due` terisi) → alur pelunasan yang ada.
- [ ] **Step 6 — gerbang:** kedua `blockIfRegistrationFeeUnpaid()` lolos bila `$application->registrationFeeOpen()`.
- [ ] **Step 7 — ringkasan & InaStudy:** `applications/show`: kotak "One more step to go" hanya tampil bila `! registrationFeeOpen()`; untuk bayar-belakang yang belum ditagih tampilkan info `PAY_LATER_MESSAGE`; kotak tagihan (`registration_fee_due`) tetap. `inastudy/index`: tombol Form/Documents bila `fee_paid || registration_fee_pay_later`.
- [ ] **Step 8:** `php -l` semua PHP yang diubah.

### Task 4: Sisi admin (daftar & detail aplikasi)

**Files:**
- Modify: `app/Http/Controllers/Quiz/UniversityApplicationController.php` (`show`: `fillDocumentsFromSiblings` pakai `registrationFeeOpen()`; `studentApplicationsSummary`; `scopeOutstandingBalance`)
- Modify: `resources/views/quiz/university-application/index.blade.php`, `show.blade.php`

**Interfaces:** Consumes Task 1–2. `updateFees()` tidak diubah (sudah benar: `send` memakai `registrationFeeRemaining()`, "Tandai Lunas" memakai `registrationFeeToCharge()`).

- [ ] **Step 1 — summary per kampus:** `fee` label `'Bayar di belakang'` bila bayar-belakang & belum ada pembayaran; `remaining` & `charge_now` memperlakukan bayar-belakang seperti sudah bayar (remaining = `registrationFeeRemaining()`, charge_now = 0). Badge warna `badge-info`.
- [ ] **Step 2 — filter "Masih ada sisa":** kondisi `whereHas(paid)` diganti `(whereHas(paid) OR registration_fee_pay_later = true)`.
- [ ] **Step 3 — index view:** `$feeRemaining` dihitung juga untuk bayar-belakang; badge "Bayar di belakang" (bukan "DP") + tombol "Tagih via WA" / "Kirim ulang" yang sama.
- [ ] **Step 4 — detail view, card Payment:** `$remaining` & kondisi blok "Pelunasan Registration Fee" juga berlaku untuk bayar-belakang, teks "Bayar di belakang. Fee Rp X belum ditagih." dan tombol "Tagih" (bukan "Sudah dibayar sebagian (DP)"); blok "Link Bayar Registration Fee" disembunyikan untuk bayar-belakang. Di rincian per kampus, tambah baris "Bayar di belakang: ditagih admin." menggantikan baris DP/penuh.
- [ ] **Step 5:** `php -l`.

### Task 5: Pintu admin lain (Ubah Jurusan, Add to InaStudy)

**Files:**
- Modify: `app/Services/InaStudy/ApplicationAdminService.php` (`changeCourse`)
- Modify: `app/Services/InaStudy/ManualApplicationRegistrar.php` (`registerMany`)

- [ ] **Step 1 — changeCourse, cabang belum bayar:** tambah `'registration_fee_due' => null` (tagihan lama ditutup; untuk aplikasi biasa nilainya memang sudah null), dan bila jurusan baru bayar-belakang & `admission_status` kosong → set `ADMISSION_STATUS_UNDER_REVIEW`.
- [ ] **Step 2 — registerMany:** aplikasi bayar-belakang dibuat dengan `admission_status => ADMISSION_STATUS_UNDER_REVIEW`; mode transfer manual tidak diubah (admin menyatakan sudah dibayar). Link bayar otomatis mengecualikannya lewat `registrationBundle()` (Task 2).
- [ ] **Step 3:** `php -l`.

### Task 6: Verifikasi & serah terima

- [ ] **Step 1:** `php -l` seluruh file PHP yang berubah; review diff lengkap terhadap Global Constraints.
- [ ] **Step 2:** Salin file ke folder proyek user; tulis checklist uji manual di bawah ke laporan akhir.

**Checklist uji manual (user, setelah `php artisan migrate`):**
1. Course lama tanpa switch: apply 1 kampus → bayar penuh, batas 1 jam — sama seperti sebelumnya.
2. Course bayar-belakang: apply → checkout tanpa bayar → langsung ke ringkasan; Formulir & Dokumen terbuka; tidak batal setelah 1 jam.
3. Cart campuran A (belakang) + B (muka): halaman bayar hanya B, nominal **penuh**.
4. B tidak dibayar > 1 jam: B batal, A tetap aktif.
5. Buka `/applications/{A}/payment/registration_fee` sebelum ditagih → kembali ke ringkasan dengan pesan "paid later".
6. Admin detail A: "Tagih & kirim via WhatsApp" → WA terkirim; siswa bayar → tagihan hilang, status Lunas.
7. Dua kampus bayar-muka: tetap DP 50% (aturan lama).
8. Admin ubah jurusan A setelah ditagih → tagihan lama hilang, fee mengikuti jurusan baru.
9. Admin "Add to InaStudy" A + B mode link → link bayar hanya nominal B.
10. Course bayar-belakang dengan fee kosong/0 → tetap ditolak "Registration Fee not set yet".
