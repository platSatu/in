@extends('layouts.frontend')
@section('content')

{{--
    Form Ajukan Pemakaian Credit + Pilih Jadwal (25 November 2026).
    Siswa memilih paket -> pengajar -> lama belajar -> tanggal -> jam.
    Pilihan jam datang dari ClassSessionWorkflowService::scheduleOptions()
    (lewat route inayule.class-sessions.schedule-options) dan dicek ulang
    saat submit. Credit BELUM terpotong di sini -- baru setelah admin approve.
--}}

<div class="col-lg-7 mx-auto layout-spacing inayule-sub">
    @include('student-portal.inayule._subpage', ['backTab' => 'kelas'])
    <div class="statbox widget box box-shadow">
        <div class="widget-content widget-content-area">
            <h4 class="mb-1">Ajukan Jadwal Kelas</h4>
            <p class="text-muted mb-4">Pilih paket, pengajar, dan jam belajar yang cocok. 1 credit = 1 jam kelas.</p>

            @if (session('error'))
                <div class="alert alert-danger">{{ session('error') }}</div>
            @endif

            @if ($errors->any())
                <div class="alert alert-danger">
                    <ul class="mb-0">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route('inayule.class-sessions.store') }}" id="bookingForm">
                @csrf

                {{-- 1. Paket --}}
                <div class="iy-step">
                    <div class="iy-step-title"><span class="iy-step-no">1</span> Paket yang dipakai</div>
                    <select name="course_package_id" class="form-select" required data-schedule-input>
                        <option value="">-- Pilih Paket --</option>
                        @foreach ($packages as $package)
                            @php($sisa = (float) ($remainingByPackage[$package->id] ?? 0))
                            <option value="{{ $package->id }}" @selected(old('course_package_id') === $package->id) @disabled($sisa <= 0)>
                                {{ $package->detailLabel() }} &middot; sisa {{ rtrim(rtrim(number_format($sisa, 2, ',', '.'), '0'), ',') }} credit
                            </option>
                        @endforeach
                    </select>
                    @if ($packages->isEmpty())
                        <small class="text-muted">Anda belum punya paket. Beli paket dulu di tab Buy Packages.</small>
                    @else
                        <small class="text-muted">Anda akan belajar bersama siswa lain dengan paket yang sama. Ingin ikut kelas paket lain? Upgrade paket Anda di tab Status.</small>
                    @endif
                </div>

                {{-- 2. Pengajar --}}
                <div class="iy-step">
                    <div class="iy-step-title"><span class="iy-step-no">2</span> Pengajar</div>
                    <select name="teacher_user_id" class="form-select" required data-schedule-input>
                        <option value="">-- Pilih Pengajar --</option>
                        @foreach ($teachers as $teacher)
                            <option value="{{ $teacher->id }}" @selected(old('teacher_user_id', $usualTeacherId) === $teacher->id)>
                                {{ $teacher->name }}{{ $teacher->id === $usualTeacherId ? ' (pengajar Anda)' : '' }}
                            </option>
                        @endforeach
                    </select>
                    @if ($teachers->isEmpty())
                        <small class="text-muted">Belum ada pengajar yang membuka jadwal di cabang Anda. Silakan hubungi admin.</small>
                    @endif
                </div>

                {{-- 3. Lama belajar --}}
                <div class="iy-step">
                    <div class="iy-step-title"><span class="iy-step-no">3</span> Lama belajar</div>
                    <div class="iy-choice-row">
                        @foreach (['1' => '1 jam', '1.5' => '1 jam 30 menit', '2' => '2 jam'] as $credit => $label)
                            <label class="iy-choice">
                                <input type="radio" name="credit_amount" value="{{ $credit }}" required data-schedule-input
                                    @checked(old('credit_amount', '1') === (string) $credit)>
                                <span><strong>{{ $label }}</strong><small>{{ $credit }} credit</small></span>
                            </label>
                        @endforeach
                    </div>
                </div>

                {{-- 4. Tanggal & jam --}}
                <div class="iy-step">
                    <div class="iy-step-title"><span class="iy-step-no">4</span> Tanggal &amp; jam kelas</div>
                    <input type="date" id="classDate" class="form-control mb-3" data-schedule-input
                        min="{{ $firstDate->format('Y-m-d') }}" max="{{ $lastDate->format('Y-m-d') }}"
                        value="{{ old('class_start_at') ? substr(old('class_start_at'), 0, 10) : '' }}">
                    <small class="text-muted d-block mb-2">Kelas tersedia Senin - Sabtu, sesuai jam buka pengajar.</small>

                    <input type="hidden" name="class_start_at" id="classStartAt" value="{{ old('class_start_at') }}">
                    <div id="slotArea" class="iy-slot-area">
                        <p class="text-muted mb-0">Lengkapi pilihan di atas, lalu pilih tanggal untuk melihat jam yang tersedia.</p>
                    </div>

                    {{-- Jadwal berulang (25 November 2026): hari & jam yang sama setiap minggu sampai akhir periode. --}}
                    <label class="iy-repeat mt-3">
                        <input type="checkbox" name="repeat_weekly" value="1" id="repeatWeekly" @checked(old('repeat_weekly'))>
                        <span>
                            <strong>Ulangi setiap minggu sampai akhir periode</strong>
                            <small>Hari &amp; jam yang sama tiap minggu sampai tanggal 25. Setiap jadwal tetap disetujui pengajar &amp; admin.</small>
                        </span>
                    </label>
                    <div id="repeatPreview" class="iy-repeat-list" hidden></div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Catatan untuk pengajar (opsional)</label>
                    <textarea name="notes" class="form-control" rows="2" placeholder="Contoh: mau fokus latihan percakapan">{{ old('notes') }}</textarea>
                </div>

                <div class="alert alert-light border small" id="bookingSummary" hidden></div>

                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-primary" id="submitBooking" disabled>Ajukan</button>
                    <a href="{{ route('inayule.index') }}#kelas" class="btn btn-outline-secondary">Batal</a>
                </div>
                <small class="text-muted d-block mt-2">Credit belum terpotong sekarang. Credit baru terpotong setelah pengajar dan admin menyetujui kelas Anda.</small>
            </form>
        </div>
    </div>
</div>

<style>
    .inayule-sub .iy-step { margin-bottom: 22px; }
    .inayule-sub .iy-step-title { font-weight: 700; margin-bottom: 8px; display: flex; align-items: center; gap: 8px; }
    .inayule-sub .iy-step-no { width: 24px; height: 24px; border-radius: 50%; background: var(--ina-red); color: #fff;
        display: inline-flex; align-items: center; justify-content: center; font-size: 13px; }
    .inayule-sub .iy-choice-row { display: flex; flex-wrap: wrap; gap: 8px; }
    .inayule-sub .iy-choice { cursor: pointer; margin: 0; }
    .inayule-sub .iy-choice input { position: absolute; opacity: 0; pointer-events: none; }
    .inayule-sub .iy-choice span { display: flex; flex-direction: column; padding: 10px 14px; border: 1px solid #e0e6ed; border-radius: 12px; min-width: 120px; }
    .inayule-sub .iy-choice small { color: #888ea8; }
    .inayule-sub .iy-choice input:checked + span { border-color: var(--ina-red); background: #fff1f1; color: var(--ina-red); }
    .inayule-sub .iy-slot-group { font-size: 13px; font-weight: 700; color: #515365; margin: 10px 0 6px; }
    .inayule-sub .iy-slot-grid { display: flex; flex-wrap: wrap; gap: 8px; }
    .inayule-sub .iy-slot { border: 1px solid #e0e6ed; border-radius: 12px; padding: 8px 12px; background: #fff; text-align: left; line-height: 1.3; }
    .inayule-sub .iy-slot small { display: block; color: #888ea8; }
    .inayule-sub .iy-slot.is-selected { border-color: var(--ina-red); background: #fff1f1; color: var(--ina-red); }
    /* Jam yang sudah ada kelasnya (3 Desember 2026): tampil di deretan yang sama, ditandai "Gabung". */
    .inayule-sub .iy-slot.is-join { border-color: #1abc9c; background: #f0fbf8; }
    .inayule-sub .iy-slot.is-join small { color: #138d75; font-weight: 600; }
    .inayule-sub .iy-slot.is-join.is-selected { border-color: var(--ina-red); background: #fff1f1; }
    .inayule-sub .iy-repeat { display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border: 1px dashed #e0e6ed; border-radius: 12px; cursor: pointer; margin-bottom: 0; }
    .inayule-sub .iy-repeat input { margin-top: 4px; accent-color: var(--ina-red); }
    .inayule-sub .iy-repeat span { display: flex; flex-direction: column; }
    .inayule-sub .iy-repeat small { color: #888ea8; }
    .inayule-sub .iy-repeat-list { margin-top: 10px; border-radius: 12px; background: #fafafa; border: 1px solid #eef0f4; padding: 10px 14px; }
    .inayule-sub .iy-repeat-list li { display: flex; justify-content: space-between; gap: 10px; padding: 4px 0; font-size: 14px; }
    .inayule-sub .iy-repeat-list .is-skip { color: #888ea8; text-decoration: line-through; }
    .inayule-sub .iy-repeat-list .is-skip em { text-decoration: none; font-style: normal; font-size: 12px; }
</style>

<script>
(function () {
    var form = document.getElementById('bookingForm');
    var dateInput = document.getElementById('classDate');
    var startInput = document.getElementById('classStartAt');
    var slotArea = document.getElementById('slotArea');
    var submitButton = document.getElementById('submitBooking');
    var summary = document.getElementById('bookingSummary');
    var optionsUrl = @json(route('inayule.class-sessions.schedule-options'));
    var repeatUrl = @json(route('inayule.class-sessions.recurring-preview'));
    var repeatBox = document.getElementById('repeatWeekly');
    var repeatPreview = document.getElementById('repeatPreview');
    var preselected = startInput.value;

    function value(name) {
        var field = form.querySelector('[name="' + name + '"]:checked') || form.querySelector('[name="' + name + '"]');
        return field ? field.value : '';
    }

    function message(text) {
        slotArea.innerHTML = '<p class="text-muted mb-0">' + text + '</p>';
    }

    function choose(button, start, description) {
        slotArea.querySelectorAll('.iy-slot').forEach(function (el) { el.classList.remove('is-selected'); });
        button.classList.add('is-selected');
        startInput.value = start;
        submitButton.disabled = false;
        summary.hidden = false;
        summary.textContent = description;
        loadRepeat();
    }

    // Daftar tanggal berulang: siswa melihat dulu tanggal mana yang akan dibuat & yang dilewati.
    function loadRepeat() {
        submitButton.textContent = 'Ajukan';
        if (!repeatBox.checked || !startInput.value) {
            repeatPreview.hidden = true;
            return;
        }
        repeatPreview.hidden = false;
        repeatPreview.innerHTML = '<small class="text-muted">Menyiapkan daftar tanggal...</small>';

        var params = new URLSearchParams({
            teacher_user_id: value('teacher_user_id'),
            course_package_id: value('course_package_id'),
            credit_amount: value('credit_amount'),
            class_start_at: startInput.value
        });

        fetch(repeatUrl + '?' + params, { headers: { 'Accept': 'application/json' } })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                var dates = data.dates || [];
                var ok = dates.filter(function (row) { return row.ok; }).length;
                var list = document.createElement('ul');
                list.className = 'list-unstyled mb-0';
                dates.forEach(function (row) {
                    var item = document.createElement('li');
                    if (!row.ok) { item.className = 'is-skip'; }
                    item.innerHTML = '<span></span><em></em>';
                    item.firstChild.textContent = (row.ok ? '✓ ' : '✕ ') + row.label;
                    item.lastChild.textContent = row.ok ? '' : row.reason;
                    list.appendChild(item);
                });
                repeatPreview.innerHTML = '<strong class="d-block mb-1">' + ok + ' dari ' + dates.length + ' jadwal bisa dibuat</strong>';
                repeatPreview.appendChild(list);
                submitButton.textContent = ok > 1 ? 'Ajukan ' + ok + ' jadwal' : 'Ajukan';
                submitButton.disabled = ok === 0;
            })
            .catch(function () { repeatPreview.innerHTML = '<small class="text-danger">Daftar tanggal belum bisa dimuat, coba lagi.</small>'; });
    }

    repeatBox.addEventListener('change', loadRepeat);

    function slotButton(start, title, note, description, isJoin) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'iy-slot' + (isJoin ? ' is-join' : '');
        button.innerHTML = '<strong>' + title + '</strong>' + (note ? '<small>' + note + '</small>' : '');
        button.addEventListener('click', function () { choose(button, start, description); });
        if (start === preselected) { choose(button, start, description); }
        return button;
    }

    function group(title, buttons) {
        if (!buttons.length) { return; }
        var heading = document.createElement('div');
        heading.className = 'iy-slot-group';
        heading.textContent = title;
        var grid = document.createElement('div');
        grid.className = 'iy-slot-grid';
        buttons.forEach(function (button) { grid.appendChild(button); });
        slotArea.appendChild(heading);
        slotArea.appendChild(grid);
    }

    function loadSlots() {
        startInput.value = '';
        submitButton.disabled = true;
        summary.hidden = true;
        repeatPreview.hidden = true;
        submitButton.textContent = 'Ajukan';

        var params = {
            teacher_user_id: value('teacher_user_id'),
            course_package_id: value('course_package_id'),
            credit_amount: value('credit_amount'),
            date: dateInput.value
        };

        if (!params.teacher_user_id || !params.course_package_id || !params.credit_amount) {
            return message('Lengkapi pilihan paket, pengajar, dan lama belajar terlebih dahulu.');
        }
        if (!params.date) {
            return message('Pilih tanggal untuk melihat jam yang tersedia.');
        }

        message('Mencari jam yang tersedia...');

        fetch(optionsUrl + '?' + new URLSearchParams(params), { headers: { 'Accept': 'application/json' } })
            .then(function (response) { return response.json(); })
            .then(function (options) {
                slotArea.innerHTML = '';
                var teacherName = form.querySelector('[name="teacher_user_id"] option:checked').textContent.trim();
                var dayLabel = new Date(params.date + 'T00:00').toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });

                // 3 Desember 2026: kelas yang sudah ada & jam kosong tampil dalam SATU deretan urut jam, supaya
                // jam yang sudah diisi siswa lain (mis. 15:00) tidak terlewat. Aturan server tidak berubah.
                var slots = (options.join || []).map(function (slot) {
                    var seatsLeft = slot.quota - slot.filled;
                    return { start: slot.start, button: slotButton(slot.start, slot.label, 'Gabung kelas · ' + slot.filled + ' siswa · sisa ' + seatsLeft + ' kursi',
                        'Anda akan bergabung di kelas ' + teacherName + ', ' + dayLabel + ' pukul ' + slot.label + ' bersama ' + slot.filled + ' siswa lain.', true) };
                }).concat((options['new'] || []).map(function (slot) {
                    return { start: slot.start, button: slotButton(slot.start, slot.label, 'masih kosong',
                        'Anda membuka kelas baru dengan ' + teacherName + ', ' + dayLabel + ' pukul ' + slot.label + '. Siswa lain dengan paket yang sama bisa ikut bergabung.') };
                }));
                slots.sort(function (a, b) { return a.start < b.start ? -1 : (a.start > b.start ? 1 : 0); });

                group('Pilih jam kelas', slots.map(function (slot) { return slot.button; }));

                if (!slotArea.children.length) {
                    message('Belum ada jam yang tersedia di tanggal ini. Coba tanggal lain atau pilih pengajar lain.');
                }
            })
            .catch(function () { message('Jam belum bisa dimuat. Periksa koneksi Anda lalu coba lagi.'); });
    }

    form.querySelectorAll('[data-schedule-input]').forEach(function (field) {
        field.addEventListener('change', function () { preselected = ''; loadSlots(); });
    });

    // 3 Desember 2026: daftar jam diperbarui otomatis saat siswa kembali ke halaman ini (pindah aplikasi/tab lalu
    // kembali), supaya kelas yang baru diisi siswa lain langsung terlihat. Jam yang sudah dipilih tetap terpilih
    // kalau masih tersedia.
    function refreshSlots() {
        if (!dateInput.value) { return; }
        preselected = startInput.value || preselected;
        loadSlots();
    }

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') { refreshSlots(); }
    });

    if (dateInput.value) { loadSlots(); }
})();
</script>
@endsection
