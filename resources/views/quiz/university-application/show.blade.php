@extends('layouts.frontend')
@section('content')

<div class="middle-content container-xxl p-0">

    <div class="page-meta mb-3">
        {{-- Kembali ke tab Progress Student di menu Student (13 Oktober 2026). --}}
        <a href="{{ route('student.student.index') }}#progress" class="btn btn-outline-secondary">&laquo; Student: Progress Student</a>
    </div>

    @if (session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            {{ session('success') }}
            @if (session('inastudy_wa'))
                {{-- Tambah Kampus (18 November 2026): link bayar Registration Fee untuk dikirim ke siswa. --}}
                <div class="mt-2">
                    <a href="{{ session('inastudy_wa') }}" target="_blank" rel="noopener" class="btn btn-success btn-sm">Kirim link bayar via WhatsApp</a>
                </div>
            @endif
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif

    @if ($errors->any())
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <ul class="mb-0 ps-3">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif

    @if (session('warning'))
        <div class="alert alert-warning alert-dismissible fade show" role="alert">
            {{ session('warning') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif

    @if ($application->isCancelled())
        <div class="alert alert-secondary">
            <strong>Aplikasi ini sudah dibatalkan.</strong>
            @if ($application->cancel_reason) Alasan: {{ $application->cancel_reason }}. @endif
            Siswa tidak bisa membuka, membayar, atau mengisi aplikasi ini lagi.
        </div>
    @endif

    @if ($canAddCampus)
        @include('partials.inastudy-add-campus-modal')
    @endif

    {{-- Apply beberapa kampus (18 November 2026): daftar bernomor semua kampus yang di-apply siswa ini --
         jurusan, status Registration Fee & dokumen wajib yang masih kurang per kampus. Kampus yang sedang
         dibuka ditandai; klik nama kampus lain untuk pindah. --}}
    {{-- 18 November 2026: daftar kampus selalu tampil di atas (1 kampus maupun lebih), supaya tampilannya sama. --}}
    @php $multiCampus = $studentApplications->isNotEmpty(); @endphp
    @if ($multiCampus)
        <div class="widget-content widget-content-area br-8 mb-3" style="padding:18px 22px;">
            <div class="mb-3">
                <div class="fw-bold" style="font-size:15px;">
                    {{ trim(($application->student->first_name ?? '') . ' ' . ($application->student->last_name ?? '')) }} apply {{ $studentApplications->count() }} kampus
                </div>
                @if ($studentApplications->count() > 1)
                    <div class="text-muted small">Dokumen yang sama cukup diupload sekali dan otomatis dipakai di kampus lain, tapi tetap direview per kampus.</div>
                @endif
            </div>

            <ol class="mb-0 ps-0" style="list-style:none;">
                @foreach ($studentApplications as $item)
                    @php $campusApp = $item['application']; @endphp
                    <li class="d-flex gap-3 py-3 {{ $loop->last ? '' : 'border-bottom' }}">
                        <div class="flex-shrink-0 rounded-circle d-flex align-items-center justify-content-center fw-bold"
                            style="width:32px; height:32px; background: {{ $item['current'] ? '#4361ee' : '#eef1f8' }}; color: {{ $item['current'] ? '#fff' : '#3b3f5c' }};">
                            {{ $loop->iteration }}
                        </div>
                        <div class="flex-grow-1" style="min-width:0;">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                @if ($item['current'])
                                    <span class="fw-bold" style="font-size:15px;">{{ optional($campusApp->university)->name ?? 'University (sudah dihapus)' }}</span>
                                    <span class="badge badge-info">Sedang dibuka</span>
                                @else
                                    <a href="{{ route('quiz.university-application.show', $campusApp->id) }}" class="fw-bold" style="font-size:15px;">
                                        {{ optional($campusApp->university)->name ?? 'University (sudah dihapus)' }} &rsaquo;
                                    </a>
                                @endif
                                @if ($campusApp->isCancelled())
                                    <span class="badge badge-secondary">Dibatalkan</span>
                                @endif
                                {{-- Ubah Kampus / Jurusan per kampus (18 November 2026): kampus yang sedang dibuka langsung buka
                                     popup-nya; kampus lain dibuka dulu halamannya lalu popup otomatis muncul (?change=1). --}}
                                @if ($canEdit && ! $campusApp->isCancelled())
                                    @if ($item['change_blocked'])
                                        <span class="text-muted small ms-auto" title="{{ $item['change_blocked'] }}"><i class="bi bi-lock"></i> Kampus/jurusan terkunci</span>
                                    @elseif ($item['current'])
                                        <button type="button" class="btn btn-outline-primary btn-sm ms-auto" data-bs-toggle="modal" data-bs-target="#changeCourseModal">Ubah kampus / jurusan</button>
                                    @else
                                        <a href="{{ route('quiz.university-application.show', $campusApp->id) }}?change=1" class="btn btn-outline-primary btn-sm ms-auto">Ubah kampus / jurusan</a>
                                    @endif
                                @endif
                            </div>

                            <div class="mt-1" style="font-size:13.5px;">
                                <span class="text-muted">Jurusan:</span> {{ $campusApp->major_label }}
                                <span class="text-muted">&middot; Intake {{ $campusApp->intake_year }} &middot; {{ $campusApp->application_no }}</span>
                            </div>

                            <div class="d-flex flex-wrap gap-3 mt-2" style="font-size:13.5px;">
                                <div>
                                    <span class="text-muted">Registration Fee:</span>
                                    <span @class(['badge', 'badge-success' => $item['fee'] === 'Lunas', 'badge-warning' => in_array($item['fee'], ['DP 50%', 'Kurang bayar (upgrade)'], true), 'badge-secondary' => $item['fee'] === 'Belum bayar', 'badge-info' => $item['fee'] === 'Bayar di belakang'])>{{ $item['fee'] }}</span>
                                </div>
                                <div>
                                    <span class="text-muted">Dokumen:</span>
                                    {{ str_replace('/', ' dari ', $item['documents']) }} sudah diupload
                                </div>
                            </div>

                            {{-- Rincian biaya per kampus (18 November 2026). DP 50% hanya berlaku kalau siswa punya lebih dari
                                 1 kampus aktif (aturan sejak 12 November 2026); pembayaran lama yang sudah penuh tetap Lunas. --}}
                            @php $rp = fn ($n) => 'Rp '.number_format((int) $n, 0, ',', '.'); @endphp
                            <div class="mt-2 p-2 rounded border" style="font-size:13px; background:#fafbfd;">
                                @if (! $item['fee_amount'] && $campusApp->fee_paid)
                                    {{-- Register manual model lama (gratis Rp 0). --}}
                                    <span class="text-muted">Didaftarkan manual oleh admin tanpa Registration Fee.</span>
                                @elseif (! $item['fee_amount'])
                                    <span class="text-muted">Registration Fee jurusan ini belum diatur di Course.</span>
                                @else
                                    <div class="d-flex flex-wrap gap-3">
                                        <span><span class="text-muted">Total fee:</span> <strong>{{ $rp($item['fee_amount']) }}</strong></span>
                                        @if ($item['paid_amount'] > 0)
                                            <span><span class="text-muted">Sudah dibayar:</span> <strong>{{ $rp($item['paid_amount']) }}</strong>
                                                @if ($item['paid_via']) <span class="text-muted">({{ $item['paid_via'] }})</span> @endif</span>
                                        @endif
                                        @if ($item['remaining'] > 0)
                                            <span><span class="text-muted">Sisa pelunasan:</span> <strong class="text-danger">{{ $rp($item['remaining']) }}</strong></span>
                                        @endif
                                    </div>
                                    @if (! $campusApp->isCancelled() && $item['paid_amount'] === 0 && $item['charge_now'] > 0)
                                        <div class="mt-1">
                                            @if ($item['charge_now'] < $item['fee_amount'])
                                                <span class="text-muted">Apply {{ $studentApplications->reject(fn ($row) => $row['application']->isCancelled())->count() }} kampus, jadi dibayar bertahap:</span>
                                                DP 50% <strong>{{ $rp($item['charge_now']) }}</strong> sekarang, pelunasan 50% <strong>{{ $rp($item['fee_amount'] - $item['charge_now']) }}</strong> nanti.
                                            @else
                                                <span class="text-muted">Apply 1 kampus, dibayar penuh:</span> <strong>{{ $rp($item['charge_now']) }}</strong>.
                                            @endif
                                        </div>
                                    @elseif (! $campusApp->isCancelled() && $item['paid_amount'] === 0 && $campusApp->isPayLater())
                                        {{-- Bayar di belakang (30 November 2026). --}}
                                        <div class="mt-1"><span class="text-muted">Bayar di belakang:</span> ditagih admin di akhir, dibayar penuh <strong>{{ $rp($item['fee_amount']) }}</strong> (tanpa DP).</div>
                                    @elseif ($item['remaining'] === 0 && $item['paid_amount'] >= $item['fee_amount'])
                                        <div class="mt-1 text-success"><i class="bi bi-check-circle"></i> Registration Fee kampus ini sudah lunas.</div>
                                    @endif
                                @endif
                            </div>

                            {{-- Sisa Registration Fee setelah DP 50% (18 November 2026): tagih & kirim link bayar lewat WhatsApp
                                 gateway, atau kirim ulang kalau tagihannya sudah aktif. Sama dengan "Tagih Pelunasan" di card Payment. --}}
                            {{-- Kekurangan setelah upgrade jurusan ikut tampil (23 November 2026): tagihannya sudah aktif, admin bisa salin/kirim link. --}}
                            @if ($canEdit && $item['remaining'] > 0 && ! $campusApp->isCancelled() && ($item['due'] || ! $campusApp->isAwaitingUpgradePayment()))
                                <form method="POST" action="{{ route('quiz.university-application.fees.update', $campusApp->id) }}"
                                    class="d-flex flex-wrap align-items-center gap-2 mt-2 p-2 rounded" style="background:#fff8e6; font-size:13px;">
                                    @csrf
                                    @if ($item['due'])
                                        <span>{{ $campusApp->isAwaitingUpgradePayment() ? 'Kekurangan (upgrade jurusan)' : 'Tagihan pelunasan' }} <strong>Rp {{ number_format($item['due'], 0, ',', '.') }}</strong> sudah aktif, menunggu dibayar siswa.</span>
                                        {{-- Link pelunasan siap kirim (siswa login dulu untuk membuka). --}}
                                        <div class="input-group input-group-sm w-100 order-last mt-1">
                                            <input type="text" class="form-control" value="{{ $item['pay_url'] }}" readonly onclick="this.select()">
                                            <button type="button" class="btn btn-outline-secondary"
                                                onclick="navigator.clipboard.writeText(this.previousElementSibling.value).then(() => { this.textContent = 'Tersalin'; setTimeout(() => this.textContent = 'Salin link', 1500); })">Salin link</button>
                                        </div>
                                        <button type="submit" name="balance" value="remind" class="btn btn-success btn-sm ms-auto"
                                            onclick="return confirm('Kirim ulang link pelunasan ke WhatsApp siswa?')"><i class="bi bi-whatsapp"></i> Kirim ulang via WhatsApp</button>
                                    @else
                                        @php $firstPayLater = $campusApp->isPayLater() && $item['paid_amount'] === 0; @endphp
                                        <span>{{ $firstPayLater ? 'Registration Fee (bayar di belakang)' : 'Sisa Registration Fee' }} <strong>Rp {{ number_format($item['remaining'], 0, ',', '.') }}</strong> belum ditagih.</span>
                                        <input type="hidden" name="notify_wa" value="1">
                                        <button type="submit" name="balance" value="send" class="btn btn-success btn-sm ms-auto"
                                            onclick="return confirm('Tagih {{ $firstPayLater ? '' : 'sisa ' }}Rp {{ number_format($item['remaining'], 0, ',', '.') }} dan kirim link bayarnya ke WhatsApp siswa?')"><i class="bi bi-whatsapp"></i> Tagih &amp; kirim via WhatsApp</button>
                                    @endif
                                </form>
                            @endif

                            <div class="mt-2" style="font-size:13.5px;">
                                @if ($item['missing']->isEmpty())
                                    <span class="text-success"><i class="bi bi-check-circle"></i> Dokumen wajib sudah lengkap</span>
                                @else
                                    <div class="text-muted mb-1">Masih kurang ({{ $item['missing']->count() }} dokumen wajib):</div>
                                    <div class="d-flex flex-wrap gap-1">
                                        @foreach ($item['missing'] as $label)
                                            <span class="border rounded px-2 py-1" style="font-size:12.5px; background:#fff7f0; border-color:#f5d6b8 !important;">{{ $label }}</span>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        </div>
                    </li>
                @endforeach
            </ol>
        </div>
    @endif

    {{-- 16 Oktober 2026: dua tab -- Detail Aplikasi (isi lama, tidak diubah) & Application Form (A4 siap print). --}}
    <ul class="nav nav-tabs mb-3" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-detail" type="button" role="tab" data-app-tab="detail">Detail Aplikasi</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-form" type="button" role="tab" data-app-tab="form">
                Application Form
                @if (! $application->formDetail) <span class="badge bg-secondary ms-1">Belum diisi</span> @endif
            </button>
        </li>
    </ul>

    <div class="tab-content">
        <div class="tab-pane fade show active" id="tab-detail" role="tabpanel">
    <div class="row layout-top-spacing">
        <div class="col-xl-12 col-lg-12 col-sm-12 layout-spacing">
            <div class="widget-content widget-content-area br-8">

                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                    <h5 class="fw-bold mb-0 me-auto">{{ $application->application_no }}</h5>
                    @if ($canAddCampus)
                        {{-- Tambah kampus untuk siswa ini (18 November 2026), popup partials.inastudy-add-campus-modal. --}}
                        <button type="button" class="btn btn-primary btn-sm"
                            data-bs-toggle="modal" data-bs-target="#addInaStudyModal"
                            data-add-url="{{ route('student.student.add-to-inastudy', $application->student->id) }}"
                            data-student-name="{{ trim(($application->student->first_name ?? '').' '.($application->student->last_name ?? '')) }}"
                            data-student-whatsapp="{{ $application->whatsapp ?: $application->student->handphone }}"
                            data-has-account="{{ $application->student->user_id ? 1 : 0 }}"
                            data-existing="{{ json_encode($existingCampuses) }}">+ Tambah Kampus</button>
                    @endif
                    {{-- Ubah Kampus/Jurusan & Batalkan (22 Oktober 2026), aturan di ApplicationAdminService. --}}
                    @if ($canEdit && ! $application->isCancelled())
                        {{-- Lebih dari 1 kampus: tombol Ubah ada di tiap kampus pada daftar di atas. --}}
                        @unless ($multiCampus)
                            @if ($changeBlockedReason)
                                <span class="text-muted small">{{ $changeBlockedReason }}</span>
                            @else
                                <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#changeCourseModal">Ubah Kampus / Jurusan</button>
                            @endif
                        @endunless
                        @if ($canCancel)
                            <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#cancelModal">Batalkan Aplikasi</button>
                        @endif
                    @endif
                </div>

                @if ($canEdit && ! $application->isCancelled() && ! $changeBlockedReason)
                    <div class="modal fade" id="changeCourseModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-lg">
                            <form method="POST" action="{{ route('quiz.university-application.course.update', $application->id) }}" class="modal-content">
                                @csrf
                                <div class="modal-header">
                                    <h6 class="modal-title mb-0">Ubah Kampus / Jurusan</h6>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <p class="text-muted small">Sekarang: <strong>{{ optional($application->university)->name ?? '-' }}</strong> &middot; {{ $application->major_label }} &middot; {{ $application->intake }} {{ $application->intake_year }}.
                                        Nomor aplikasi, data siswa & dokumen tetap. Registration Fee yang sudah dibayar tidak berubah.</p>
                                    @include('partials.inastudy-register-fields', [
                                        'prefix' => 'change',
                                        'universities' => $courseUniversities,
                                        'degreeOrder' => $degreeOrder,
                                        'defaultWhatsapp' => $application->whatsapp,
                                    ])
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Batal</button>
                                    <button type="submit" class="btn btn-primary btn-sm" onclick="return confirm('Simpan perubahan kampus/jurusan aplikasi ini?')">Simpan</button>
                                </div>
                            </form>
                        </div>
                    </div>
                    @if (request()->boolean('change'))
                        <script>document.addEventListener('DOMContentLoaded', function () { bootstrap.Modal.getOrCreateInstance(document.getElementById('changeCourseModal')).show(); });</script>
                    @endif
                    @if ($errors->hasAny(['university_id', 'degree', 'degree_intake_id', 'intake_year', 'whatsapp']))
                        <script>document.addEventListener('DOMContentLoaded', function () { bootstrap.Modal.getOrCreateInstance(document.getElementById('changeCourseModal')).show(); });</script>
                    @endif
                @endif

                @if ($canCancel)
                    <div class="modal fade" id="cancelModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog">
                            <form method="POST" action="{{ route('quiz.university-application.cancel', $application->id) }}" class="modal-content">
                                @csrf
                                <div class="modal-header">
                                    <h6 class="modal-title mb-0">Batalkan {{ $application->application_no }}</h6>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <p class="text-muted small">Tagihan yang masih menunggu ikut ditutup, dan aplikasi hilang dari halaman InaStudy siswa.</p>
                                    <label class="form-label">Alasan</label>
                                    <input type="text" name="cancel_reason" class="form-control" maxlength="255" required placeholder="Mis. apply coba-coba / dobel">
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Kembali</button>
                                    <button type="submit" class="btn btn-danger btn-sm">Batalkan Aplikasi</button>
                                </div>
                            </form>
                        </div>
                    </div>
                @endif

                <div class="row mb-4">
                    <div class="col-md-6">
                        <table class="table table-borderless mb-0" style="font-size:14px;">
                            <tr>
                                <td class="text-muted" style="width:180px;">Student</td>
                                <td class="fw-bold">{{ trim(($application->student->first_name ?? '') . ' ' . ($application->student->last_name ?? '')) ?: '-' }}</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Email</td>
                                <td>{{ $application->student->email ?? '-' }}</td>
                            </tr>
                            <tr>
                                <td class="text-muted">WhatsApp</td>
                                <td>{{ $application->whatsapp ?: '-' }}</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Handled By</td>
                                <td>{{ optional($application->handledBy)->name ?? '-' }}</td>
                            </tr>
                        </table>
                    </div>
                    <div class="col-md-6">
                        <table class="table table-borderless mb-0" style="font-size:14px;">
                            {{-- Lebih dari 1 kampus: kampus & jurusan sudah tampil di daftar bernomor di atas. --}}
                            @unless ($multiCampus)
                            <tr>
                                <td class="text-muted" style="width:180px;">University</td>
                                <td class="fw-bold">{{ optional($application->university)->name ?? '-' }}</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Major</td>
                                <td>{{ $application->major_label }}</td>
                            </tr>
                            <tr>
                                {{--
                                    FIX (permintaan user, 16 September 2026): sebelum ini,
                                    jurusan (Course) yang dipilih siswa di form Apply TIDAK
                                    PERNAH disimpan/ditampilkan di sini -- cuma Degree/
                                    Intake/Duration, yang bisa sama persis untuk beberapa
                                    Course berbeda dalam 1 Major/Program (lihat migration
                                    add_course_snapshot_to_university_applications_table).
                                    "-" berarti aplikasi ini disubmit SEBELUM fix ini ada,
                                    jadi jurusan persisnya sudah tidak bisa direkonstruksi.
                                --}}
                                <td class="text-muted">Jurusan (Course)</td>
                                <td class="fw-bold">{{ $application->course_name ?: '-' }}</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Degree / Intake / Duration</td>
                                <td>{{ collect([$application->degree, $application->intake . ' ' . $application->intake_year, $application->duration])->filter()->implode(' - ') }}</td>
                            </tr>
                            @endunless
                            <tr>
                                <td class="text-muted" style="width:180px;">Status</td>
                                <td><span class="badge badge-info text-capitalize">{{ str_replace('_', ' ', $application->status) }}</span></td>
                            </tr>
                            <tr>
                                <td class="text-muted">Admission Status</td>
                                <td>
                                    @if ($application->admission_status === 'accepted')
                                        <span class="badge badge-success text-capitalize">Accepted</span>
                                    @elseif ($application->admission_status === 'processing')
                                        <span class="badge badge-warning text-capitalize">Processing</span>
                                    @elseif ($application->admission_status === 'under_review')
                                        <span class="badge badge-secondary text-capitalize">Under Review</span>
                                    @elseif ($application->registration_fee_due)
                                        {{-- Upgrade jurusan: berubah otomatis jadi Under Review begitu kekurangan lunas. --}}
                                        <span class="badge badge-danger">Menunggu Pelunasan</span>
                                        <div class="small text-muted mt-1">Kekurangan Registration Fee Rp {{ number_format($application->registration_fee_due, 0, ',', '.') }}</div>
                                    @else
                                        <span class="text-muted">-</span>
                                    @endif

                                    {{--
                                        FASE 4 -- form kecil admin ubah admission_status manual.
                                        "Under Review" SENGAJA tidak ada di pilihan -- itu hanya
                                        diset otomatis oleh webhook (lihat
                                        FormPaymentController::onApplicationPaymentPaid()).
                                    --}}
                                    @unless ($application->isAwaitingUpgradePayment())
                                    <form method="POST" action="{{ route('quiz.university-application.admission-status.update', $application->id) }}" class="d-flex gap-1 mt-1">
                                        @csrf
                                        <select name="admission_status" class="form-select form-select-sm" style="max-width:180px;" onchange="this.form.submit()">
                                            <option value="">- Belum diatur -</option>
                                            <option value="under_review" {{ $application->admission_status === 'under_review' ? 'selected' : '' }}>Under Review</option>
                                            <option value="processing" {{ $application->admission_status === 'processing' ? 'selected' : '' }}>Processing</option>
                                            <option value="accepted" {{ $application->admission_status === 'accepted' ? 'selected' : '' }}>Accepted</option>
                                        </select>
                                    </form>
                                    @endunless
                                </td>
                            </tr>
                            <tr>
                                <td class="text-muted">Submitted</td>
                                <td>{{ optional($application->submitted_at)->format('Y/m/d H:i') }}</td>
                            </tr>
                        </table>
                    </div>
                </div>


                <hr>

                {{-- Application No (diisi manual admin) & data paspor -- disimpan di data Student. --}}
                <h6 class="fw-bold mb-3">Application No &amp; Passport</h6>
                <form method="POST" action="{{ route('quiz.university-application.passport.update', $application->id) }}" class="row g-3 mb-4">
                    @csrf
                    <div class="col-md-4">
                        <label class="form-label" style="font-size:13px;">Application No</label>
                        <input type="text" name="application_no" maxlength="100" class="form-control"
                            value="{{ old('application_no', $application->student->application_no ?? '') }}" placeholder="Diisi manual admin">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" style="font-size:13px;">Name Passport</label>
                        <input type="text" name="name_pasport" maxlength="100" class="form-control"
                            value="{{ old('name_pasport', $application->student->name_pasport ?? '') }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" style="font-size:13px;">Passport Number</label>
                        <input type="text" name="number_pasport" maxlength="100" class="form-control"
                            value="{{ old('number_pasport', $application->student->number_pasport ?? '') }}">
                    </div>
                    <div class="col-12">
                        <button type="submit" class="btn btn-primary btn-sm">Save Application No &amp; Passport</button>
                    </div>
                </form>

                <hr>

                {{--
                    FASE 2 (Alur Pembayaran 2 Arah Apply Kampus, 10 September
                    2026) -- dulu Registration Fee & Departure Fee KEDUANYA
                    diisi manual oleh admin per-aplikasi lewat form ini.

                    FIX v2 (permintaan user, 16 September 2026): Registration
                    Fee TIDAK LAGI diisi manual di sini -- sekarang otomatis
                    ter-snapshot dari Registration Fee yang sudah ditentukan
                    admin DI DEPAN per Course (lihat halaman "Degree &
                    Course" di form University Profile, kolom
                    UniversityProfileDegree::registration_fee_amount) begitu
                    siswa submit Apply (lihat ApplyController::store()),
                    supaya siswa bisa langsung lanjut bayar tanpa nunggu
                    admin isi nominal dulu -- makanya di sini SEKARANG cuma
                    ditampilkan read-only (bukan input lagi). Departure Fee
                    TETAP diisi manual di sini seperti sebelumnya (REUSE
                    kolom deposit_fee_china_amount, lihat migration
                    add_admission_status_to_university_applications_table).
                --}}
                <h6 class="fw-bold mb-3">Payment</h6>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label" style="font-size:13px;">Registration Fee (Rp)</label>
                        <input type="text" class="form-control" disabled
                            value="{{ $application->registration_fee_amount !== null ? 'Rp ' . number_format($application->registration_fee_amount, 0, ',', '.') : 'Belum diatur di Course' }}">
                        <div class="form-text" style="font-size:12px;">Otomatis dari Registration Fee Course yang dipilih siswa saat Apply -- diatur di halaman Degree &amp; Course pada University Profile, bukan di sini.</div>
                    </div>

                    {{-- Pelunasan DP 50% apply lebih dari 1 kampus (12 November 2026): admin yang mengirim atau membatalkan tagihan. --}}
                    @php
                        $feePaid = $payments->contains(fn ($payment) => $payment->isPaid() && $payment->purpose === 'registration_fee');
                        // Bayar di belakang yang belum dibayar (30 November 2026): seluruh fee ditagih lewat tombol yang sama.
                        $payLaterUnpaid = $application->isPayLater() && ! $feePaid;
                        $remaining = $feePaid || $payLaterUnpaid ? $application->registrationFeeRemaining() : 0;
                    @endphp
                    {{-- Juga untuk kekurangan setelah upgrade jurusan (23 November 2026): kirim link via WhatsApp, tanpa tombol Batalkan. --}}
                    @if ($canEdit && ($feePaid || $payLaterUnpaid) && ! $application->isCancelled() && ($application->registration_fee_due || (! $application->isAwaitingUpgradePayment() && $remaining > 0)))
                        <div class="col-md-6">
                            <label class="form-label" style="font-size:13px;">{{ $payLaterUnpaid ? 'Registration Fee (Bayar di Belakang)' : 'Pelunasan Registration Fee' }}</label>
                            <form method="POST" action="{{ route('quiz.university-application.fees.update', $application->id) }}" class="border rounded p-2">
                                @csrf
                                @if ($application->registration_fee_due)
                                    @php
                                        $waNumber = preg_replace('/^0/', '62', preg_replace('/\D/', '', (string) $application->whatsapp));
                                        $waText = 'Halo, tagihan pelunasan Registration Fee '.($application->university->name ?? '').' sebesar Rp '.number_format($application->registration_fee_due, 0, ',', '.').' sudah bisa dibayar di sini: '.route('student-portal.applications.payment.show', [$application->id, 'registration_fee']);
                                    @endphp
                                    <div style="font-size:13px;">{{ $application->isAwaitingUpgradePayment() ? 'Kekurangan (upgrade jurusan)' : 'Tagihan' }} <strong>Rp {{ number_format($application->registration_fee_due, 0, ',', '.') }}</strong> aktif, menunggu dibayar student.</div>
                                    <div class="d-flex flex-wrap gap-2 mt-2">
                                        @if ($waNumber)
                                            <a href="https://wa.me/{{ $waNumber }}?text={{ rawurlencode($waText) }}" target="_blank" rel="noopener" class="btn btn-success btn-sm">Kirim via WhatsApp</a>
                                        @endif
                                        {{-- Kekurangan upgrade tidak bisa dibatalkan di sini (ditolak juga di controller). --}}
                                        @unless ($application->isAwaitingUpgradePayment())
                                            <button type="submit" name="balance" value="cancel" class="btn btn-outline-secondary btn-sm"
                                                onclick="return confirm('Batalkan tagihan pelunasan ini?')">Batalkan Tagihan</button>
                                        @endunless
                                    </div>
                                @else
                                    @if ($payLaterUnpaid)
                                        <div style="font-size:13px;">Bayar di belakang, belum ditagih. Fee <strong>Rp {{ number_format($remaining, 0, ',', '.') }}</strong>.</div>
                                        <button type="submit" name="balance" value="send" class="btn btn-primary btn-sm mt-2"
                                            onclick="return confirm('Aktifkan tagihan Registration Fee Rp {{ number_format($remaining, 0, ',', '.') }}?')">Tagih Registration Fee</button>
                                    @else
                                    <div style="font-size:13px;">Sudah dibayar sebagian (DP). Sisa <strong>Rp {{ number_format($remaining, 0, ',', '.') }}</strong>.</div>
                                    <button type="submit" name="balance" value="send" class="btn btn-primary btn-sm mt-2"
                                        onclick="return confirm('Aktifkan tagihan pelunasan Rp {{ number_format($remaining, 0, ',', '.') }}?')">Tagih Pelunasan</button>
                                    @endif
                                @endif
                            </form>
                        </div>
                    @endif

                    {{-- Link bayar Registration Fee pertama (18 November 2026), untuk aplikasi yang didaftarkan admin:
                         halaman bayar portal siswa (semua kampus yang belum dibayar sekali bayar). Siswa wajib punya akun. --}}
                    {{-- Bayar di belakang (30 November 2026) ditagih lewat blok di atas, bukan link bayar pertama ini. --}}
                    @php $firstFeeLink = ! $feePaid && ! $payLaterUnpaid && ! $application->isCancelled() && optional($application->student)->user_id ? app(\App\Services\InaStudy\ManualApplicationRegistrar::class)->paymentLink($application) : null; @endphp
                    @if ($canEdit && $firstFeeLink && $firstFeeLink['amount'] > 0)
                        @php
                            $firstWaNumber = preg_replace('/^0/', '62', preg_replace('/\D/', '', (string) $application->whatsapp));
                            $firstWaText = 'Halo, Registration Fee pendaftaran kamu'.($firstFeeLink['count'] > 1 ? ' ('.$firstFeeLink['count'].' kampus, DP 50% per kampus)' : ' ke '.($application->university->name ?? '')).' sebesar Rp '.number_format($firstFeeLink['amount'], 0, ',', '.').' sudah bisa dibayar di sini: '.$firstFeeLink['url'];
                        @endphp
                        <div class="col-md-6">
                            <label class="form-label" style="font-size:13px;">Link Bayar Registration Fee</label>
                            <div class="border rounded p-2">
                                <div style="font-size:13px;">Menunggu dibayar student: <strong>Rp {{ number_format($firstFeeLink['amount'], 0, ',', '.') }}</strong>{{ $firstFeeLink['count'] > 1 ? ' untuk '.$firstFeeLink['count'].' kampus' : '' }}.</div>
                                @if ($firstWaNumber)
                                    <a href="https://wa.me/{{ $firstWaNumber }}?text={{ rawurlencode($firstWaText) }}" target="_blank" rel="noopener" class="btn btn-success btn-sm mt-2">Kirim via WhatsApp</a>
                                @endif
                            </div>
                        </div>
                    @endif

                    {{-- Transfer manual (13 November 2026): student bayar di luar gateway, admin tandai lunas supaya Formulir & Dokumen terbuka. --}}
                    @php $manualAmount = $application->registrationFeeToCharge(); @endphp
                    @if ($canEdit && ! $application->isCancelled() && $manualAmount > 0 && (! $feePaid || $application->registration_fee_due || $application->isAwaitingUpgradePayment()))
                        <div class="col-md-6">
                            <label class="form-label" style="font-size:13px;">Bayar Transfer Manual</label>
                            <form method="POST" action="{{ route('quiz.university-application.fees.update', $application->id) }}" class="border rounded p-2">
                                @csrf
                                <div style="font-size:13px;">Student sudah transfer <strong>Rp {{ number_format($manualAmount, 0, ',', '.') }}</strong>?</div>
                                <button type="submit" name="paid" value="manual" class="btn btn-success btn-sm mt-2"
                                    onclick="return confirm('Tandai Registration Fee Rp {{ number_format($manualAmount, 0, ',', '.') }} lunas? Pastikan uang transfer sudah masuk.')">Tandai Lunas</button>
                            </form>
                        </div>
                    @endif
                </div>

                {{-- Kwitansi pembayaran (20 November 2026): upload bukti bayar jpg/png/pdf, opsional. Tidak tampil untuk role Sales. --}}
                @if ($canSeeReceipt)
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label" style="font-size:13px;">Kwitansi Pembayaran <span class="text-muted">(opsional)</span></label>
                        @if ($application->payment_receipt_path)
                            <div class="border rounded p-2 mb-2 d-flex flex-wrap align-items-center gap-2" style="font-size:13px;">
                                <i class="bi bi-file-earmark-check text-success"></i>
                                <span class="text-truncate" style="max-width:260px;">{{ $application->payment_receipt_name ?: 'Kwitansi' }}</span>
                                <a href="{{ route('quiz.university-application.payment-receipt', $application->id) }}" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm">Lihat</a>
                                <a href="{{ route('quiz.university-application.payment-receipt', [$application->id, 'download' => 1]) }}" class="btn btn-outline-secondary btn-sm">Download</a>
                                @if ($canEdit)
                                    <form method="POST" action="{{ route('quiz.university-application.payment-receipt.update', $application->id) }}" class="d-inline">
                                        @csrf
                                        <input type="hidden" name="remove_payment_receipt" value="1">
                                        <button type="submit" class="btn btn-outline-danger btn-sm" onclick="return confirm('Hapus kwitansi pembayaran ini?')">Hapus</button>
                                    </form>
                                @endif
                            </div>
                        @elseif (! $canEdit)
                            <input type="text" class="form-control" disabled value="Belum ada kwitansi">
                        @endif

                        @if ($canEdit)
                            <form method="POST" action="{{ route('quiz.university-application.payment-receipt.update', $application->id) }}" enctype="multipart/form-data" class="d-flex gap-2">
                                @csrf
                                <input type="file" name="payment_receipt" accept=".jpg,.jpeg,.png,.pdf" class="form-control @error('payment_receipt') is-invalid @enderror" required>
                                <button type="submit" class="btn btn-primary btn-sm text-nowrap">{{ $application->payment_receipt_path ? 'Ganti' : 'Upload' }}</button>
                            </form>
                            @error('payment_receipt')
                                <div class="text-danger mt-1" style="font-size:12px;">{{ $message }}</div>
                            @enderror
                            <div class="form-text" style="font-size:12px;">Format JPG, PNG, atau PDF, maksimal 5 MB.</div>
                        @endif
                    </div>
                </div>
                @endif

                <form method="POST" action="{{ route('quiz.university-application.fees.update', $application->id) }}" class="row g-3 mb-4">
                    @csrf
                    <div class="col-md-6">
                        <label class="form-label" style="font-size:13px;">Departure Fee (Rp)</label>
                        <input type="number" min="0" step="1" name="deposit_fee_china_amount" class="form-control"
                            value="{{ old('deposit_fee_china_amount', $application->deposit_fee_china_amount) }}"
                            placeholder="Belum diatur">
                    </div>
                    <div class="col-12">
                        <button type="submit" class="btn btn-primary btn-sm">Save Payment Amount</button>
                    </div>
                </form>

                @if ($payments->isNotEmpty())
                    <div class="table-responsive mb-2">
                        <table class="table table-bordered align-middle" style="font-size:13px;">
                            <thead>
                                <tr>
                                    <th>Order ID</th>
                                    <th>Purpose</th>
                                    <th>Amount</th>
                                    <th>Gateway</th>
                                    <th>Status</th>
                                    <th>Paid At</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($payments as $payment)
                                    <tr>
                                        <td>{{ $payment->order_id }}</td>
                                        <td class="text-capitalize">{{ str_replace('_', ' ', $payment->purpose) }}</td>
                                        <td>{{ number_format($payment->amount, 0, ',', '.') }}</td>
                                        <td class="text-capitalize">{{ $payment->gateway ?? '-' }}</td>
                                        <td>
                                            @if ($payment->status === 'paid')
                                                <span class="badge badge-success">Paid</span>
                                            @elseif ($payment->status === 'failed')
                                                <span class="badge badge-danger">Failed</span>
                                            @elseif ($payment->status === 'expired')
                                                <span class="badge badge-secondary">Expired</span>
                                            @else
                                                <span class="badge badge-warning">Pending</span>
                                            @endif
                                        </td>
                                        <td>{{ optional($payment->paid_at)->format('Y/m/d H:i') ?? '-' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="text-muted" style="font-size:13px;">No payment transactions yet.</p>
                @endif

                <hr>

                <h6 class="fw-bold mb-3">Submitted Documents</h6>

                @foreach ($groupedTypes as $groupLabel => $types)
                    <div class="text-uppercase text-muted fw-bold mt-3 mb-2" style="font-size:12px;letter-spacing:.04em;">
                        {{ $groupLabel }}
                    </div>

                    <div class="table-responsive mb-2">
                        <table class="table table-bordered align-middle" style="font-size:13.5px;">
                            <thead>
                                <tr>
                                    <th style="width:200px;">Document</th>
                                    <th>File</th>
                                    <th style="width:140px;">Status</th>
                                    <th style="width:150px;">Uploaded</th>
                                    <th class="text-center" style="width:260px;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($types as $documentType)
                                    @php
                                        // Jenis boleh banyak (Any Certificate): 1 baris per file + baris "Tambah".
                                        $rowDocuments = $documentType->allows_multiple
                                            ? ($multipleDocuments->get($documentType->id) ?? collect())
                                            : collect([$existingDocuments->get($documentType->id)]);
                                    @endphp
                                    @foreach ($rowDocuments as $document)
                                    <tr>
                                        <td class="fw-bold">
                                            {{ $documentType->label }}
                                            @if ($document && $document->title)
                                                <div class="fw-normal" style="font-size:12.5px;">{{ $document->title }}</div>
                                            @endif
                                        </td>
                                        <td>{{ $document->original_filename ?? '-' }}</td>
                                        <td>
                                            @if (!$document)
                                                <span class="badge badge-secondary">Not uploaded</span>
                                            @elseif ($documentType->provided_by === 'admin')
                                                {{-- Dokumen dari INA: final, tampil di dashboard student. --}}
                                                <span class="badge badge-success">Uploaded oleh INA</span>
                                            @elseif ($document->review_status === 'approved')
                                                <span class="badge badge-success">Approved</span>
                                            @elseif ($document->review_status === 'rejected')
                                                <span class="badge badge-danger">Rejected</span>
                                            @else
                                                <span class="badge badge-warning">Pending</span>
                                            @endif

                                            @if ($document && $document->reviewed_at)
                                                <div class="text-muted mt-1" style="font-size:11px;">
                                                    by {{ optional($document->reviewedBy)->name ?? '-' }}<br>
                                                    {{ $document->reviewed_at->format('Y/m/d H:i') }}
                                                </div>
                                                @if ($document->review_status === 'rejected' && $document->review_note)
                                                    <div class="text-danger mt-1" style="font-size:11px;">&quot;{{ $document->review_note }}&quot;</div>
                                                @endif
                                            @endif
                                        </td>
                                        <td>
                                            {{ $document && $document->uploaded_at ? $document->uploaded_at->format('Y/m/d H:i') : '-' }}
                                            @if ($document && $document->uploadedBy)
                                                <div class="text-muted" style="font-size:11px;">by {{ $document->uploadedBy->name }}</div>
                                            @endif
                                        </td>
                                        <td class="text-center">
                                            @if ($document)
                                                <div class="d-flex flex-nowrap justify-content-center gap-2 mb-2">
                                                    <a href="{{ route('quiz.university-application.documents.download', [$application->id, $document->id, 'preview' => 1]) }}" target="_blank" class="btn btn-sm btn-outline-primary text-nowrap">
                                                        Preview
                                                    </a>
                                                    <a href="{{ route('quiz.university-application.documents.download', [$application->id, $document->id]) }}" class="btn btn-sm btn-outline-success text-nowrap">
                                                        Download
                                                    </a>
                                                </div>

                                                {{--
                                                    FASE 4 -- dokumen provided_by='admin' (Offer Letter,
                                                    Passport) TIDAK PERNAH direview lewat Approve/Reject --
                                                    dokumen ini justru DIBUAT oleh admin sendiri (bukan
                                                    diupload siswa), jadi tidak ada yang perlu direview.
                                                    Cukup Preview/Download di atas + Upload/Re-upload di
                                                    bawah.
                                                --}}
                                                @if ($documentType->provided_by !== 'admin')
                                                    <div class="d-flex flex-nowrap justify-content-center gap-2 mb-2">
                                                        <form method="POST" action="{{ route('quiz.university-application.documents.review', [$application->id, $document->id]) }}" class="m-0">
                                                            @csrf
                                                            <input type="hidden" name="action" value="approve">
                                                            <button type="submit" class="btn btn-sm btn-success text-nowrap" {{ $document->review_status === 'approved' ? 'disabled' : '' }}>
                                                                Approve
                                                            </button>
                                                        </form>
                                                        <button type="button" class="btn btn-sm btn-danger text-nowrap" data-bs-toggle="modal" data-bs-target="#rejectModal-{{ $document->id }}">
                                                            Reject
                                                        </button>
                                                    </div>

                                                    <div class="modal fade" id="rejectModal-{{ $document->id }}" tabindex="-1" aria-hidden="true">
                                                        <div class="modal-dialog">
                                                            <div class="modal-content text-start">
                                                                <form method="POST" action="{{ route('quiz.university-application.documents.review', [$application->id, $document->id]) }}">
                                                                    @csrf
                                                                    <input type="hidden" name="action" value="reject">
                                                                    <div class="modal-header">
                                                                        <h6 class="modal-title mb-0">Reject: {{ $documentType->label }}</h6>
                                                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                                    </div>
                                                                    <div class="modal-body">
                                                                        <label class="form-label" style="font-size:13px;">Alasan reject (wajib diisi, siswa akan melihat ini)</label>
                                                                        <textarea name="note" class="form-control" rows="3" required></textarea>
                                                                    </div>
                                                                    <div class="modal-footer">
                                                                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Batal</button>
                                                                        <button type="submit" class="btn btn-danger btn-sm">Reject</button>
                                                                    </div>
                                                                </form>
                                                            </div>
                                                        </div>
                                                    </div>
                                                @endif

                                                @if ($document->histories->isNotEmpty())
                                                    <details class="mt-2 text-start">
                                                        <summary class="text-muted" style="font-size:11.5px;cursor:pointer;">
                                                            {{ $document->histories->count() }} previous version(s)
                                                        </summary>
                                                        <ul class="mb-0 ps-3" style="font-size:11.5px;">
                                                            @foreach ($document->histories as $history)
                                                                <li class="mb-1">
                                                                    {{ optional($history->replaced_at)->format('Y/m/d H:i') }} --
                                                                    <a href="{{ route('quiz.university-application.documents.history.download', [$application->id, $history->id, 'preview' => 1]) }}" target="_blank">Preview</a>
                                                                    /
                                                                    <a href="{{ route('quiz.university-application.documents.history.download', [$application->id, $history->id]) }}">Download</a>
                                                                    @if ($history->review_status)
                                                                        <div class="text-muted">
                                                                            Reviewed: <span class="text-capitalize">{{ $history->review_status }}</span>
                                                                            @if (optional($history->reviewedBy)->name) by {{ $history->reviewedBy->name }} @endif
                                                                            @if ($history->review_note) -- &quot;{{ $history->review_note }}&quot; @endif
                                                                        </div>
                                                                    @endif
                                                                </li>
                                                            @endforeach
                                                        </ul>
                                                    </details>
                                                @endif
                                            @else
                                                <span class="text-muted d-block mb-2">-</span>
                                            @endif

                                            @unless ($documentType->allows_multiple)
                                                <form method="POST" action="{{ route('quiz.university-application.documents.upload', [$application->id, $documentType->id]) }}" enctype="multipart/form-data" class="d-flex flex-nowrap justify-content-center gap-1 mt-2">
                                                    @csrf
                                                    <input type="file" name="document" class="form-control form-control-sm" style="max-width:150px;" required>
                                                    <button type="submit" class="btn btn-sm btn-outline-dark text-nowrap">{{ $document ? 'Re-upload' : 'Upload' }}</button>
                                                </form>
                                            @endunless
                                        </td>
                                    </tr>
                                    @endforeach

                                    @if ($documentType->allows_multiple)
                                        @php $multipleCount = $rowDocuments->count(); @endphp
                                        <tr>
                                            <td class="fw-bold">
                                                {{ $documentType->label }}
                                                <div class="text-muted fw-normal" style="font-size:12px;">{{ $multipleCount }} / {{ \App\Models\DocumentType::MAX_MULTIPLE_FILES }} file</div>
                                            </td>
                                            <td colspan="4">
                                                @if ($multipleCount < \App\Models\DocumentType::MAX_MULTIPLE_FILES)
                                                    {{-- Tambah sertifikat atas nama student (nama + file). --}}
                                                    <form method="POST" action="{{ route('quiz.university-application.documents.upload', [$application->id, $documentType->id]) }}" enctype="multipart/form-data" class="d-flex flex-wrap gap-2 align-items-center">
                                                        @csrf
                                                        <input type="text" name="title" maxlength="150" class="form-control form-control-sm" style="max-width:260px;" placeholder="Nama sertifikat" required>
                                                        <input type="file" name="document" class="form-control form-control-sm" style="max-width:220px;" required>
                                                        <button type="submit" class="btn btn-sm btn-outline-dark text-nowrap">+ Tambah</button>
                                                    </form>
                                                @else
                                                    <span class="text-muted" style="font-size:12.5px;">Sudah mencapai batas maksimal file.</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endif
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endforeach

            </div>
        </div>
    </div>
        </div>

        <div class="tab-pane fade" id="tab-form" role="tabpanel">
            <div class="widget-content widget-content-area br-8">
                @include('quiz.university-application._print-form')
            </div>
        </div>
    </div>

    <script>
        // Ingat tab terakhir yang dibuka admin (per browser).
        document.addEventListener('DOMContentLoaded', function () {
            var key = 'ua-show-tab';
            document.querySelectorAll('[data-app-tab]').forEach(function (btn) {
                btn.addEventListener('shown.bs.tab', function () {
                    try { localStorage.setItem(key, btn.dataset.appTab); } catch (e) {}
                });
            });
            var saved = null;
            try { saved = localStorage.getItem(key); } catch (e) {}
            var target = saved && document.querySelector('[data-app-tab="' + saved + '"]');
            if (target && window.bootstrap) { bootstrap.Tab.getOrCreateInstance(target).show(); }
        });
    </script>

</div>

@endsection
