# Desain: Apply "Bayar di Belakang" & Link Verifikasi via WhatsApp

Tanggal: 30 November 2026 · Ukuran: perubahan kecil (2 topik terpisah)

---

## Topik 1 — Registration Fee "Bayar di Muka / Bayar di Belakang"

### Tujuan
Beberapa kampus Registration Fee-nya ditagih di belakang, bukan di awal. Admin cukup memilih lewat switch per jurusan; sisa alur Apply tetap seperti sekarang.

### Non-goal / anti-goal
- Tidak membuat alur pembayaran baru — tagihan di belakang memakai tombol admin yang sudah ada ("Tagih & kirim via WhatsApp", `registration_fee_due`).
- Fee 0 TIDAK boleh berarti "gratis/bayar belakang": jurusan dengan fee 0 tetap ditolak seperti sekarang (pengaman admin lupa isi), apa pun posisi switch.
- Aplikasi yang sudah berjalan tidak boleh berubah kalau admin mengganti switch belakangan.

### Keputusan
1. **Setting jurusan (UniversityProfileDegree / Course):** switch baru **Bayar di muka ↔ Bayar di belakang** di samping kolom Registration Fee. Default: bayar di muka (data lama tidak berubah). Nominal fee **tetap wajib diisi admin** untuk kedua mode.
2. **Snapshot ke aplikasi saat checkout** (sama seperti `registration_fee_amount`), supaya perubahan switch tidak mempengaruhi aplikasi yang sudah ada.
3. **Bayar di muka:** persis seperti sekarang (bayar saat checkout, batas 1 jam, Formulir & Dokumen terbuka setelah lunas).
4. **Bayar di belakang:**
   - Checkout membuat aplikasi tanpa tagihan; tidak ikut bundle pembayaran checkout.
   - Tidak ada batas bayar 1 jam / pembatalan otomatis (`payment_deadline_at` kosong).
   - Formulir & Dokumen langsung terbuka (gerbang "Registration Fee belum lunas" dilewati untuk mode ini).
   - Admin menagih nanti lewat tombol yang ada; nominal = fee penuh (`registrationFeeRemaining()` sudah benar karena nominal tersimpan).
   - Saat tagihan aktif, perilaku sama dengan tagihan sekarang: Formulir & Dokumen terkunci sampai lunas. Admin yang menentukan kapan menagih.
5. **DP 50%:** hanya berlaku jika **semua** aplikasi aktif siswa bertipe bayar di muka (dan lebih dari 1). Jika salah satunya bayar di belakang, kampus bayar-di-muka dibayar **penuh**; kampus bayar-di-belakang juga ditagih penuh.
6. **Batas 2 kampus aktif** berlaku untuk kedua tipe.
7. **Cart campuran** (contoh: A bayar belakang, B bayar muka): checkout membuat keduanya; siswa diarahkan ke halaman bayar B saja. Jika B tidak dibayar dalam 1 jam, hanya B yang batal; A tetap jalan. Cart menampilkan label "Bayar di belakang" dan tidak menjumlahkan fee A ke total checkout.

### Titik yang disentuh (untuk builder)
- Migration: kolom flag di `university_profile_degrees` dan snapshot di `university_applications`.
- Form admin jurusan (`Quiz\UniversityProfileController` + view create/edit university-profile): switch.
- `ApplyController` (`checkout`, `cart`), `UniversityApplication` (`courseSnapshot`, `registrationFeeToCharge`, `registrationBundle`, `scopeOverduePayment`), `ApplicationPaymentController::payingApplications`.
- Gerbang `blockIfRegistrationFeeUnpaid` di `ApplicationFormController` & `ApplicationDocumentController`.
- View `student-portal/apply/show` & `cart` (label & total).

---

## Topik 2 — Link verifikasi juga dikirim via WhatsApp

### Tujuan
Link verifikasi akun (yang sekarang hanya via email) juga dikirim ke WhatsApp siswa, supaya tidak tertahan di spam/email yang jarang dibuka.

### Anti-goal
Tidak mengubah alur register/verifikasi. Bukan sistem OTP baru.

### Keputusan
1. Switch **"Kirim link verifikasi juga lewat WhatsApp"** di Settings → WhatsApp Gateway. OFF = seperti sekarang (email saja).
2. Jika ON: link verifikasi yang sama (signed URL `verification.verify`, masa berlaku sama) dikirim ke email **dan** nomor HP user via `WhatsappMessenger`, saat register dan saat "Kirim Ulang".
3. Gagal kirim WhatsApp tidak menggagalkan register (cukup dicatat di log), sama seperti pola pesan selamat datang.
4. Perilaku link tidak berubah: kalau dibuka di perangkat yang belum login, siswa login dulu lalu akun aktif.

---

## Pendekatan yang dipertimbangkan (Topik 1)
- **Fee 0 = otomatis bayar belakang** — ditolak: menghilangkan pengaman fee lupa diisi.
- **Switch + kolom fee dimatikan, admin ketik nominal saat menagih** — ditolak: tombol tagih yang ada tidak bisa menghitung nominal, admin kerja dua kali.
- **Switch muka/belakang + fee tetap diisi** — **dipilih**: menyambung ke alur & tombol tagih yang sudah ada, perubahan terkecil.

## Diserahkan ke builder
Nama kolom, teks label/pesan UI (mengikuti bahasa yang sudah dipakai di halaman terkait), letak persis switch di form.
