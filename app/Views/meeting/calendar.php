<?= $this->extend('layout') ?>

<?= $this->section('pageStylesheets') ?>
<link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet" integrity="sha384-HtMZLkYo+pR5/u7zCzXxMJP6QoNnQJt1qkHM0EaOPvGDIzaVZbmYr/TlvUZ/sKAg" crossorigin="anonymous" referrerpolicy="no-referrer">
<link href="https://cdn.jsdelivr.net/npm/fullcalendar@5.11.3/main.min.css" rel="stylesheet" integrity="sha384-39yVKLsD9lMelmY+ij49KZgE+Mfk6hjdUPNE8yKHqdMPceLXzhlCJAK81xlD5jDj" crossorigin="anonymous" referrerpolicy="no-referrer">
<?= $this->endSection() ?>

<?= $this->section('styles') ?>
<style>
    .meeting-form-grid {
        display: grid;
        grid-template-columns: repeat(6, minmax(0, 1fr));
        gap: 14px 16px;
    }
    .meeting-form-grid .col-full { grid-column: 1 / -1; }
    .meeting-form-grid .col-half { grid-column: span 3; }
    .meeting-form-grid .col-third { grid-column: span 2; }
    @media (max-width: 640px) {
        .meeting-form-grid { grid-template-columns: 1fr; }
        .meeting-form-grid .col-full,
        .meeting-form-grid .col-half,
        .meeting-form-grid .col-third { grid-column: 1 / -1; }
    }

    #eventAdminActions { flex: 1 1 24rem; min-width: 0; }
    #manualZoomForm { flex: 1 1 16rem; max-width: 24rem; min-width: 0; }
        /* ================= FULLCALENDAR THEMING ================= */
        .fc { font-family: var(--font-body); font-size: .875rem; }
        .fc .fc-toolbar.fc-header-toolbar { margin-bottom: 1.25em; gap: 8px; flex-wrap: wrap; }
        .fc .fc-toolbar-title {
            font-family: var(--font-display);
            font-weight: 700;
            color: var(--ink);
            font-size: clamp(1.05rem, 1.6vw, 1.25rem) !important;
            letter-spacing: -.01em;
        }
        .fc .fc-button-group { gap: 0; }
        .fc .fc-button-primary {
            background: var(--surface) !important;
            color: var(--body) !important;
            border: 1px solid var(--border) !important;
            box-shadow: none !important;
            border-radius: var(--radius-sm) !important;
            font-weight: 600 !important;
            font-size: .8125rem !important;
            padding: 6px 12px !important;
            min-inline-size: var(--control-target);
            min-block-size: max(34px, var(--control-target));
            line-height: 1 !important;
            text-transform: capitalize !important;
        }
        @media (hover: hover) and (pointer: fine) {
            .fc .fc-button-primary:where(:not(:disabled)):hover {
                background: var(--button-neutral-hover) !important;
                border-color: var(--border-strong) !important;
                color: var(--ink) !important;
            }
        }
        /* segmented view switcher */
        .fc .fc-button-group > .fc-button-primary { border-radius: 0 !important; }
        .fc .fc-button-group > .fc-button-primary:first-child { border-top-left-radius: var(--radius-sm) !important; border-bottom-left-radius: var(--radius-sm) !important; }
        .fc .fc-button-group > .fc-button-primary:last-child { border-top-right-radius: var(--radius-sm) !important; border-bottom-right-radius: var(--radius-sm) !important; }
        .fc .fc-button-group > .fc-button-primary + .fc-button-primary { margin-left: -1px; }
        .fc .fc-button-primary:not(:disabled).fc-button-active,
        .fc .fc-button-primary:not(:disabled):active {
            background: var(--button-neutral-active) !important;
            color: var(--ink) !important;
            border-color: var(--border-strong) !important;
            font-weight: 600 !important;
            position: relative;
            z-index: 1;
        }
        .fc .fc-button-primary:focus-visible {
            outline: 2px solid var(--button-primary);
            outline-offset: 2px;
            position: relative;
            z-index: 2;
        }
        /* Today button: subtle, not loud */
        .fc .fc-today-button {
            background: var(--surface) !important;
            color: var(--ink) !important;
            border-color: var(--border-strong) !important;
            font-weight: 600 !important;
        }
        .fc .fc-today-button:disabled { opacity: .55; }
        /* prev/next as icon-style ghost */
        .fc .fc-prev-button, .fc .fc-next-button {
            width: 34px; padding: 6px 0 !important;
            color: var(--ink) !important;
        }

        .fc .fc-daygrid-day.fc-day-today { background: var(--primary-soft) !important; }
        .fc .fc-col-header-cell-cushion {
            font-size: .75rem; font-weight: 600;
            color: var(--mute);
            text-transform: uppercase; letter-spacing: .04em;
            padding: 8px 4px;
        }
        .fc .fc-daygrid-day-number {
            color: var(--body); font-size: .8rem; font-weight: 600;
            padding: 6px 8px;
        }
        .fc .fc-day-today .fc-daygrid-day-number { color: var(--primary-dark); font-weight: 800; }

        /* Status-aware events (legend match) */
        .fc .fc-event,
        .fc .fc-event .fc-event-main,
        .fc .fc-event .fc-event-main-frame,
        .fc .fc-event .fc-event-title,
        .fc .fc-event .fc-event-time,
        .fc .fc-event .fc-event-title-container {
            color: inherit !important;
        }
        .fc .fc-event {
            border: 0 !important;
            border-left: 3px solid transparent !important;
            border-radius: var(--radius-sm) !important;
            padding: 2px 6px !important;
            font-size: .75rem !important;
            font-weight: 600 !important;
            cursor: pointer;
            overflow: hidden;
        }
        .fc .fc-event .fc-event-title,
        .fc .fc-event .fc-event-title-container {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        /* Week/Day view: allow text wrap inside event blocks */
        .fc-timegrid-event,
        .fc-timegrid-event .fc-event-main,
        .fc-timegrid-event .fc-event-main-frame {
            white-space: normal !important;
            overflow: hidden;
        }
        .fc-timegrid-event .fc-event-title,
        .fc-timegrid-event .fc-event-title-container {
            white-space: normal !important;
            overflow: hidden;
            text-overflow: clip;
            word-break: break-word;
            line-height: 1.3;
            display: -webkit-box;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 4;
            line-clamp: 4;
        }
        .fc-timegrid-event .fc-event-time {
            display: block;
            margin-bottom: 2px;
            opacity: .85;
        }
        .fc .fc-event-status-approved,
        .fc .fc-event-status-approved .fc-event-main,
        .fc .fc-event-status-approved .fc-event-main-frame,
        .fc .fc-event-status-approved .fc-event-title,
        .fc .fc-event-status-approved .fc-event-time {
            background: var(--success-soft) !important;
            color: #14532d !important;
            border-left-color: var(--success) !important;
        }
        .fc .fc-event-status-pending,
        .fc .fc-event-status-pending .fc-event-main,
        .fc .fc-event-status-pending .fc-event-main-frame,
        .fc .fc-event-status-pending .fc-event-title,
        .fc .fc-event-status-pending .fc-event-time {
            background: var(--warning-soft) !important;
            color: #78350f !important;
            border-left-color: var(--warning) !important;
        }
        .fc .fc-event-status-rejected,
        .fc .fc-event-status-rejected .fc-event-main,
        .fc .fc-event-status-rejected .fc-event-main-frame,
        .fc .fc-event-status-rejected .fc-event-title,
        .fc .fc-event-status-rejected .fc-event-time {
            background: var(--danger-soft) !important;
            color: #7f1d1d !important;
            border-left-color: var(--danger) !important;
        }
        /* TimeGrid (week/day) keep colored fill but readable dark text */
        .fc-timegrid-event,
        .fc-timegrid-event .fc-event-main {
            color: inherit !important;
        }
        .fc-timegrid-event.fc-event-status-approved { background: var(--success-soft) !important; }
        .fc-timegrid-event.fc-event-status-pending  { background: var(--warning-soft) !important; }
        .fc-timegrid-event.fc-event-status-rejected { background: var(--danger-soft) !important; }
        @media (hover: hover) and (pointer: fine) {
            .fc .fc-event:hover { filter: brightness(.97); }
        }
        .fc .fc-event-time {
            font-weight: 700; opacity: 1; margin-right: 4px;
        }

        .calendar-shell {
            position: relative;
            min-height: 620px;
        }
        .calendar-status {
            position: absolute;
            inset: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0;
            pointer-events: none;
        }
        @media (max-width: 640px) {
            .calendar-shell { min-height: 480px; }
        }

</style>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="page-header">
    <div>
        <h2 class="page-title">
            <i class="fas fa-calendar-alt" aria-hidden="true"></i>
            Jadwal Pertemuan
        </h2>
        <p class="page-subtitle">Lihat dan kelola jadwal meeting di satu tempat.</p>
    </div>
    <div class="page-actions" style="align-items:center;">
        <search aria-label="Filter kalender">
            <form method="get" action="<?= esc(current_url(), 'attr') ?>" class="row-actions">
                <input type="hidden" name="date" value="<?= esc($calendarDate, 'attr') ?>">
                <input type="hidden" name="view" value="<?= esc($calendarView, 'attr') ?>">
                <label class="visually-hidden" for="ruanganFilter">Filter ruangan</label>
                <select id="ruanganFilter" name="room" class="input">
                    <option value="">Semua ruangan</option>
                    <?php foreach ($ruangan as $r): ?>
                        <option value="<?= esc($r['id'], 'attr') ?>" <?= (int) $r['id'] === $calendarRoomId ? 'selected' : '' ?>><?= esc($r['nama_ruangan']) ?> (<?= esc($r['tipe']) ?>)</option>
                    <?php endforeach; ?>
                </select>
                <noscript><button type="submit" class="btn btn-secondary">Terapkan</button></noscript>
            </form>
        </search>
        <?php if ($formToken !== null): ?>
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createMeetingModal">
                <i class="fas fa-plus" aria-hidden="true"></i>
                <span>Buat Meeting</span>
            </button>
        <?php else: ?>
            <a href="<?= base_url('auth/login') ?>" class="btn btn-primary">
                <i class="fas fa-sign-in-alt" aria-hidden="true"></i> Login
            </a>
        <?php endif; ?>
    </div>
</div>

<!-- Status legend -->
<div class="chip-row" style="margin-bottom:16px;align-items:center;" aria-label="Legenda status">
    <span style="font-size:.75rem;color:var(--mute);font-weight:600;text-transform:uppercase;letter-spacing:.04em;margin-right:4px;">Status</span>
    <span class="badge-status badge-approved">Disetujui</span>
    <span class="badge-status badge-pending">Menunggu</span>
    <span class="badge-status badge-rejected">Ditolak</span>
</div>

<div class="card">
    <div class="card-section calendar-shell" style="padding:16px;">
        <p id="calendarStatus" class="field-help calendar-status" role="status">Memuat kalender…</p>
        <div id="calendar"></div>
    </div>
</div>

<?php if ($formToken !== null): ?>
<!-- Create Meeting Modal -->
<div class="modal fade" id="createMeetingModal" tabindex="-1" aria-labelledby="modalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modalTitle">Buat Meeting Baru</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="<?= base_url('meeting/create') ?>" method="POST" id="createMeetingForm" class="js-validated" novalidate>
                <div class="modal-body">
                    <?= csrf_field() ?>
                    <input type="hidden" name="form_token" value="<?= esc($formToken, 'attr') ?>">
                    <div class="meeting-form-grid">
                        <div class="field col-full">
                            <label class="field-label" for="nama_keg">Nama kegiatan</label>
                            <input class="input" type="text" id="nama_keg" name="nama_keg"
                                   placeholder="Contoh: Rapat Koordinasi Bulanan" required
                                   minlength="3" maxlength="100"
                                   data-rule-label="Nama kegiatan"
                                   data-rule-min="3" data-rule-max="100">
                        </div>

                        <div class="field col-half" id="room_container">
                            <label class="field-label" for="ruangan_id">Ruangan</label>
                            <select class="input" id="ruangan_id" name="ruangan_id" required>
                                <?php foreach ($ruangan as $r): ?>
                                    <option value="<?= esc($r['id'], 'attr') ?>" data-tipe="<?= esc($r['tipe'], 'attr') ?>">
                                        <?= esc($r['nama_ruangan']) ?> (<?= esc($r['tipe']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="field col-half reveal-field" id="participants_container">
                            <label class="field-label" for="jumlah_peserta">Jumlah peserta</label>
                            <input class="input" type="number" id="jumlah_peserta" name="jumlah_peserta"
                                   min="1" max="9999" placeholder="0" required
                                   data-rule-label="Jumlah peserta"
                                   data-rule-type="number"
                                   data-rule-min="1" data-rule-max="9999">
                        </div>

                        <div class="field col-third">
                            <label class="field-label" for="tanggal_mulai">Tanggal</label>
                            <input class="input" type="date" id="tanggal_mulai" name="tanggal_mulai" required>
                        </div>

                        <div class="field col-third">
                            <label class="field-label" for="jam_mulai">Jam mulai</label>
                            <select class="input" id="jam_mulai" name="jam_mulai" required>
                                <?php
                                for ($h = 7; $h <= 17; $h++) {
                                    for ($m = 0; $m < 60; $m += 15) {
                                        if ($h == 17 && $m > 0) break;
                                        $val = sprintf('%02d:%02d', $h, $m);
                                        echo "<option value=\"$val\">$val</option>\n";
                                    }
                                }
                                ?>
                            </select>
                            <input type="hidden" id="waktu_mulai">
                        </div>

                        <div class="field col-third">
                            <label class="field-label" for="durasi">Durasi</label>
                            <select class="input" id="durasi" name="durasi" required>
                                <option value="60">1 jam</option>
                                <option value="120">2 jam</option>
                                <option value="180">3 jam</option>
                                <option value="240">4 jam</option>
                                <option value="Penuh">Satu Hari Penuh</option>
                            </select>
                        </div>

                        <div class="field col-full reveal-field" id="fasilitas_container">
                            <label class="field-label">Fasilitas rapat</label>
                            <div class="check-grid">
                                <?php
                                $fasilitas_options = [
                                    ['icon' => 'fa-microphone',   'name' => 'Microphone'],
                                    ['icon' => 'fa-camera',       'name' => 'Dokumentasi'],
                                    ['icon' => 'fa-video',        'name' => 'Zoom (Hybrid)'],
                                    ['icon' => 'fa-cookie-bite',  'name' => 'Snack'],
                                    ['icon' => 'fa-utensils',     'name' => 'Makanan Berat'],
                                    ['icon' => 'fa-glass-water',  'name' => 'Air Minum'],
                                ];
                                foreach ($fasilitas_options as $f): ?>
                                    <label class="check-pill" for="fasilitas_<?= url_title($f['name'], '-', true) ?>">
                                        <input id="fasilitas_<?= url_title($f['name'], '-', true) ?>"
                                               name="fasilitas[]" value="<?= esc($f['name'], 'attr') ?>" type="checkbox">
                                        <i class="fas <?= esc($f['icon']) ?>" aria-hidden="true"></i>
                                        <span><?= esc($f['name']) ?></span>
                                    </label>
                                <?php endforeach; ?>
                                <label class="check-pill check-pill-wide" for="fasilitas_lainnya_checkbox">
                                    <input id="fasilitas_lainnya_checkbox" name="fasilitas[]" value="Lainnya" type="checkbox">
                                    <i class="fas fa-ellipsis-h" aria-hidden="true"></i>
                                    <span>Lainnya</span>
                                </label>
                                <input type="text" id="fasilitas_lainnya_text" name="fasilitas_lainnya"
                                       class="input check-pill-wide reveal-field hidden"
                                       maxlength="200"
                                       data-rule-label="Fasilitas lainnya"
                                       data-rule-max="200"
                                       placeholder="Sebutkan fasilitas lainnya...">
                            </div>
                        </div>

                        <input type="hidden" id="waktu_selesai">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" id="submitBtn" class="btn btn-primary">
                        <span class="btn-label-stack">
                            <span id="submitText">Simpan</span>
                            <span id="submitSpinner" data-hidden aria-hidden="true">
                                <i class="fas fa-spinner fa-spin"></i>
                                <span>Menyimpan…</span>
                            </span>
                        </span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="timeRangeErrorModal" tabindex="-1" aria-labelledby="timeRangeErrorTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="timeRangeErrorTitle">Waktu meeting tidak valid</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                Jam mulai harus lebih kecil dari jam selesai.
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Mengerti</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Event Details Modal -->
<div class="modal fade" id="eventDetailsModal" tabindex="-1" aria-labelledby="eventDetailsModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="eventDetailsModalTitle">
                    <i class="fas fa-info-circle mr-2 text-orange-500"></i>Detail Meeting
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <div class="space-y-4">
                    <div class="flex items-start gap-3 p-3 bg-gray-50 rounded-lg">
                        <i class="fas fa-bookmark text-orange-400 mt-0.5 flex-shrink-0"></i>
                        <div class="min-w-0 flex-1">
                            <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wide">Nama Kegiatan</label>
                            <p id="eventTitle" class="text-sm font-semibold text-gray-900 mt-0.5" style="overflow-wrap:anywhere;"></p>
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="flex items-start gap-3 p-3 bg-gray-50 rounded-lg min-w-0">
                            <i class="fas fa-door-open text-orange-400 mt-0.5 flex-shrink-0"></i>
                            <div class="min-w-0 flex-1">
                                <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wide">Ruangan</label>
                                <p id="eventRoom" class="text-sm text-gray-900 mt-0.5" style="overflow-wrap:anywhere;"></p>
                            </div>
                        </div>
                        <div class="flex items-start gap-3 p-3 bg-gray-50 rounded-lg min-w-0">
                            <i class="fas fa-users text-orange-400 mt-0.5 flex-shrink-0"></i>
                            <div class="min-w-0 flex-1">
                                <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wide">Peserta</label>
                                <p id="eventPeserta" class="text-sm text-gray-900 mt-0.5 tabular-nums"></p>
                            </div>
                        </div>
                    </div>
                    <div class="flex items-start gap-3 p-3 bg-gray-50 rounded-lg">
                        <i class="fas fa-concierge-bell text-orange-400 mt-0.5 flex-shrink-0"></i>
                        <div class="min-w-0 flex-1">
                            <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wide">Fasilitas</label>
                            <p id="eventFasilitas" class="text-sm text-gray-900 mt-0.5" style="overflow-wrap:anywhere;"></p>
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="flex items-start gap-3 p-3 bg-gray-50 rounded-lg min-w-0">
                            <i class="fas fa-clock text-orange-400 mt-0.5 flex-shrink-0"></i>
                            <div class="min-w-0 flex-1">
                                <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wide">Waktu</label>
                                <p id="eventTime" class="text-sm text-gray-900 mt-0.5 tabular-nums"></p>
                            </div>
                        </div>
                        <div class="flex items-start gap-3 p-3 bg-gray-50 rounded-lg min-w-0">
                            <i class="fas fa-user text-orange-400 mt-0.5 flex-shrink-0"></i>
                            <div class="min-w-0 flex-1">
                                <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wide">Pemohon</label>
                                <p id="eventPegawai" class="text-sm text-gray-900 mt-0.5" style="overflow-wrap:anywhere;"></p>
                            </div>
                        </div>
                    </div>
                    <div class="flex items-center gap-3 p-3 bg-gray-50 rounded-lg">
                        <i class="fas fa-flag text-orange-400 flex-shrink-0"></i>
                        <div class="min-w-0 flex-1">
                            <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wide">Status</label>
                            <p id="eventStatus" class="mt-0.5"></p>
                        </div>
                    </div>
                    <!-- Zoom Links Section -->
                    <div id="eventZoomSection" class="hidden border-t pt-3 mt-1" style="border-color:#e2e8f0;">
                        <p class="text-xs font-bold text-gray-400 uppercase tracking-wider mb-2"><i class="fas fa-video mr-1"></i>Zoom Meeting</p>
                        <div class="flex flex-wrap items-center gap-2">
                            <a id="zoomJoinLink" href="#" target="_blank" rel="noopener" class="btn btn-secondary btn-sm">
                                <i class="fas fa-video"></i> Join Zoom
                            </a>
                            <a id="zoomHostLink" href="#" target="_blank" rel="noopener" class="btn btn-secondary btn-sm hidden" title="Buka sebagai Host">
                                <i class="fas fa-play-circle"></i> Host
                            </a>
                            <button type="button" id="zoomHostLinkCopy" class="btn btn-secondary btn-sm hidden">
                                <i class="fas fa-copy"></i> Copy Host Link
                            </button>
                            <input id="zoomHostLinkInput" type="hidden" value="">
                        </div>
                    </div>
                    <!-- Audit trail (admin only) -->
                    <?php if ($isAdmin): ?>
                    <div id="eventAuditSection" class="hidden border-t pt-3 mt-1" style="border-color:#e2e8f0;">
                        <p class="text-xs font-bold text-gray-400 uppercase tracking-wider mb-2"><i class="fas fa-history mr-1"></i>Riwayat</p>
                        <div class="space-y-2">
                            <div id="auditStatusRow" class="hidden flex items-start gap-2 text-xs text-gray-500 bg-gray-50 rounded-md p-2">
                                <i class="fas fa-gavel text-orange-300 mt-0.5 flex-shrink-0"></i>
                                <span id="auditStatusText" class="min-w-0" style="overflow-wrap:anywhere;"></span>
                            </div>
                            <div id="auditEditRow" class="hidden flex items-start gap-2 text-xs text-gray-500 bg-gray-50 rounded-md p-2">
                                <i class="fas fa-pen text-orange-300 mt-0.5 flex-shrink-0"></i>
                                <span id="auditEditText" class="min-w-0" style="overflow-wrap:anywhere;"></span>
                            </div>
                            <div id="auditCreatedRow" class="hidden flex items-start gap-2 text-xs text-gray-500 bg-gray-50 rounded-md p-2">
                                <i class="fas fa-plus-circle text-orange-300 mt-0.5 flex-shrink-0"></i>
                                <span id="auditCreatedText" class="min-w-0" style="overflow-wrap:anywhere;"></span>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="modal-footer flex justify-between">
                <?php if ($isAdmin): ?>
                <div id="eventAdminActions" class="hidden flex items-center gap-2 flex-wrap">
                    <form id="approveForm" method="POST" class="inline-block">
                        <?= csrf_field() ?>
                        <input type="hidden" name="booking_version">
                        <input type="hidden" name="status" value="approved">
                        <button type="submit" class="btn btn-secondary btn-sm">
                            <i class="fas fa-check"></i> Setujui
                        </button>
                    </form>

                    <form id="sendZoomForm" method="POST" class="inline-block hidden" onsubmit="return confirm('Buat sesi Zoom untuk meeting ini?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="booking_version">
                        <button type="submit" class="btn btn-secondary btn-sm">
                            <i class="fas fa-video" aria-hidden="true"></i> Buat Zoom
                        </button>
                    </form>
                    <form id="manualZoomForm" method="POST" class="hidden field">
                        <?= csrf_field() ?>
                        <input type="hidden" name="booking_version">
                        <label class="field-label" for="manualZoomInput">URL Zoom</label>
                        <div class="zoom-link-row">
                            <input id="manualZoomInput" type="url" name="zoom_join_url" placeholder="https://us02web.zoom.us/j/..." class="input" required>
                            <button type="submit" class="btn btn-primary">Simpan Link</button>
                        </div>
                    </form>
                </div>
                <?php endif; ?>
                <?php if ($formToken !== null): ?>
                
                <div id="eventOwnerActions" class="hidden flex items-center gap-2 flex-wrap ml-2">
                    <a id="editMeetingLink" href="#" class="btn btn-secondary btn-sm hidden">
                        <i class="fas fa-pen"></i> Edit
                    </a>
                    <form id="deleteForm" method="POST" class="inline-block hidden" onsubmit="return confirm('Apakah Anda yakin ingin menghapus meeting ini?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="booking_version">
                        <button type="submit" class="btn btn-secondary btn-sm">
                            <i class="fas fa-trash-alt"></i> Hapus
                        </button>
                    </form>
                </div>
                <?php endif; ?>

                <div class="ml-auto">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Tutup</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Toast Flash Messages -->
<div class="toast-container">
    <?php if (session()->getFlashdata('success')): ?>
        <div class="toast-notification toast-success" id="flashToast">
            <div class="toast-icon"><i class="fas fa-check"></i></div>
            <span><?= esc(session()->getFlashdata('success')) ?></span>
            <button type="button" class="toast-close" aria-label="Tutup notifikasi">
                <i class="fas fa-times"></i>
            </button>
        </div>
    <?php endif; ?>
    <?php if (session()->getFlashdata('error')): ?>
        <div class="toast-notification toast-error" id="flashToast">
            <div class="toast-icon"><i class="fas fa-exclamation"></i></div>
            <span><?= esc(session()->getFlashdata('error')) ?></span>
            <button type="button" class="toast-close" aria-label="Tutup notifikasi">
                <i class="fas fa-times"></i>
            </button>
        </div>
    <?php endif; ?>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="https://cdn.jsdelivr.net/npm/fullcalendar@5.11.3/main.min.js" defer integrity="sha384-5/vsv56401Wf+RP3yE5/aIKW4wutk4nLY3HjueTXN0rA+DmweMtrYaN6RSjdv31b" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/moment.js/2.29.1/moment.min.js" defer integrity="sha384-Uz1UHyakAAz121kPY0Nx6ZGzYeUTy9zAtcpdwVmFCEwiTGPA2K6zSGgkKJEQfMhK" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    var roomFilter = document.getElementById('ruanganFilter');
    roomFilter.addEventListener('change', function() {
        roomFilter.form.requestSubmit();
    });

    function safeHttpUrl(url) {
        if (!url) {
            return '';
        }

        try {
            var parsed = new URL(String(url), window.location.origin);
            if (parsed.protocol === 'http:' || parsed.protocol === 'https:') {
                return parsed.href;
            }
        } catch (e) {
            return '';
        }

        return '';
    }

    
    function hasInvalidTimeRange() {
        var startTime = document.getElementById('waktu_mulai').value;
        var endTime = document.getElementById('waktu_selesai').value;
        return startTime && endTime && new Date(startTime) >= new Date(endTime);
    }

    function showTimeRangeError() {
        var modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('timeRangeErrorModal'));
        modal.show();
    }

    // Handle form submission to prevent double submit
    function handleFormSubmit() {
        const form = document.getElementById('createMeetingForm');
        const submitBtn = document.getElementById('submitBtn');
        const submitText = document.getElementById('submitText');
        const submitSpinner = document.getElementById('submitSpinner');
        
        if (form && submitBtn) {
            form.addEventListener('submit', function(e) {
                if (submitBtn.disabled) {
                    e.preventDefault();
                    return;
                }
                updateEndTime();
                if (hasInvalidTimeRange()) {
                    e.preventDefault();
                    showTimeRangeError();
                    return;
                }

                submitBtn.disabled = true;
                submitText.setAttribute('data-hidden', '');
                submitText.setAttribute('aria-hidden', 'true');
                submitSpinner.removeAttribute('data-hidden');
                submitSpinner.setAttribute('aria-hidden', 'false');
            });
            window.addEventListener('pageshow', function(e) {
                if (!e.persisted) return;
                submitBtn.disabled = false;
                submitText.removeAttribute('data-hidden');
                submitText.removeAttribute('aria-hidden');
                submitSpinner.setAttribute('data-hidden', '');
                submitSpinner.setAttribute('aria-hidden', 'true');
            });
        }
    }
    
    // Reset form when modal is hidden
    function resetFormOnModalClose() {
        const modal = document.getElementById('createMeetingModal');
        if (modal) {
            modal.addEventListener('hidden.bs.modal', function() {
                const form = document.getElementById('createMeetingForm');
                const submitBtn = document.getElementById('submitBtn');
                const submitText = document.getElementById('submitText');
                const submitSpinner = document.getElementById('submitSpinner');
                if (form) {
                    form.reset();
                    submitBtn.disabled = false;
                    submitText.removeAttribute('data-hidden');
                    submitText.removeAttribute('aria-hidden');
                    submitSpinner.setAttribute('data-hidden', '');
                    submitSpinner.setAttribute('aria-hidden', 'true');
                }
            });
        }
    }
    
    handleFormSubmit();
    resetFormOnModalClose();

    // Combine date + time into hidden waktu_mulai
    function combineDateTime() {
        var tanggal = document.getElementById('tanggal_mulai').value;
        var jam = document.getElementById('jam_mulai').value;
        if (tanggal && jam) {
            document.getElementById('waktu_mulai').value = tanggal + 'T' + jam;
        }
    }

    function formatDateTimeLocal(date) {
        var offsetDate = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
        return offsetDate.toISOString().slice(0, 16);
    }

    // Handle duration change to auto-compute end time
    function updateEndTime() {
        combineDateTime();
        var startTime = document.getElementById('waktu_mulai').value;
        var durasi = document.getElementById('durasi').value;
        if (startTime && durasi !== 'Penuh') {
            var duration = parseInt(durasi);
            var endTime = new Date(startTime);
            endTime.setMinutes(endTime.getMinutes() + duration);
            document.getElementById('waktu_selesai').value = formatDateTimeLocal(endTime);
        } else if (startTime && durasi === 'Penuh') {
            var d = new Date(startTime);
            var closesAtHalfPast = d.getDay() === 0 || d.getDay() >= 5;
            d.setHours(17, closesAtHalfPast ? 30 : 0, 0, 0);
            document.getElementById('waktu_selesai').value = formatDateTimeLocal(d);
        }
    }

    if (document.getElementById('createMeetingForm')) {
        document.getElementById('tanggal_mulai').addEventListener('change', updateEndTime);
        document.getElementById('jam_mulai').addEventListener('change', updateEndTime);
        document.getElementById('durasi').addEventListener('change', updateEndTime);
    }

    var calendarStatus = document.getElementById('calendarStatus');
    var calendarReady = false;
    var calendar = window.FullCalendar && window.moment && new FullCalendar.Calendar(document.getElementById('calendar'), {
        initialDate: <?= json_encode($calendarDate) ?>,
        initialView: <?= json_encode($calendarView) ?>,
        firstDay: 0,
        fixedWeekCount: true,
        datesSet: function(info) {
            if (!calendarReady) return;
            var url = new URL(window.location.href);
            url.searchParams.delete('action');
            url.searchParams.set('date', moment(calendar.getDate()).format('YYYY-MM-DD'));
            url.searchParams.set('view', info.view.type);
            window.location.assign(url);
        },
        headerToolbar: {
            left: 'prev,next today',
            center: 'title',
            right: 'dayGridMonth,timeGridWeek,timeGridDay'
        },
        slotDuration: '00:15:00',
        slotMinTime: '07:00:00',
        slotMaxTime: '18:00:00',
        displayEventEnd: true,
        eventTimeFormat: {
            hour: '2-digit',
            minute: '2-digit',
            hour12: false
        },
        events: <?= json_encode($calendarEvents, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) ?>,
        eventDidMount: function(info) {
            info.el.tabIndex = 0;
            info.el.setAttribute('role', 'button');
            info.el.setAttribute('aria-haspopup', 'dialog');
            info.el.addEventListener('keydown', function(e) {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    info.el.click();
                }
            });
        },
        eventClick: function(info) {
            var event = info.event;
            var props = event.extendedProps;
            
            document.getElementById('eventTitle').textContent = event.title;
            document.getElementById('eventRoom').textContent = props.ruangan + ' (' + props.tipe + ')';
            document.getElementById('eventTime').textContent = moment(event.start).format('DD MMM YYYY HH:mm') + ' - ' + 
                                                             moment(event.end).format('HH:mm');
            document.getElementById('eventPegawai').textContent = props.pegawai || 'Tidak tersedia';
            var pesertaVal = Number(props.jumlah_peserta);
            document.getElementById('eventPeserta').textContent = Number.isFinite(pesertaVal) && pesertaVal > 0
                ? new Intl.NumberFormat('id-ID').format(pesertaVal)
                : 'Tidak tersedia';
            document.getElementById('eventFasilitas').textContent = props.fasilitas || 'Tidak tersedia';

            var statusElement = document.getElementById('eventStatus');
            var statusLabels = { approved: 'Disetujui', pending: 'Menunggu', rejected: 'Ditolak', cancelled: 'Dibatalkan' };
            var badgeClass = props.status === 'approved' ? 'badge-approved' :
                            (props.status === 'pending' ? 'badge-pending' : 'badge-rejected');
            statusElement.textContent = '';
            var statusBadge = document.createElement('span');
            statusBadge.className = 'badge-status ' + badgeClass;
            statusBadge.textContent = statusLabels[props.status] || String(props.status || '—');
            statusElement.appendChild(statusBadge);
            
            // Show admin actions based on status
            var adminActions = document.getElementById('eventAdminActions');
            var isAdmin = <?= $isAdmin ? 'true' : 'false' ?>;
            if (adminActions) {
                var approveForm = document.getElementById('approveForm');
                var sendZoomForm = document.getElementById('sendZoomForm');
                var manualZoomForm = document.getElementById('manualZoomForm');
                var manualZoomInput = document.getElementById('manualZoomInput');
                for (var form of [approveForm, sendZoomForm, manualZoomForm]) {
                    form.elements.booking_version.value = props.bookingVersion || '';
                }
                var showContainer = false;

                // Show approve/reject only for pending
                if (isAdmin && props.status === 'pending') {
                    var statusUrl = '<?= base_url('meeting/status/') ?>' + event.id;
                    approveForm.action = statusUrl;
                    approveForm.classList.remove('hidden');
                    showContainer = true;
                } else {
                    approveForm.classList.add('hidden');
                }

                if (sendZoomForm) {
                    var isOnlineOrHybrid = props.tipe === 'Online' || props.tipe === 'Hybrid';
                    var hasHostMeeting = props.hasZoomMeeting;
                    if (isAdmin && props.status === 'approved' && isOnlineOrHybrid && !hasHostMeeting) {
                        sendZoomForm.classList.remove('hidden');
                        sendZoomForm.action = '<?= base_url('meeting/send-zoom/') ?>' + event.id;
                        showContainer = true;
                    } else {
                        sendZoomForm.classList.add('hidden');
                    }
                }

                if (manualZoomForm && manualZoomInput) {
                    var isOnlineOrHybrid = props.tipe === 'Online' || props.tipe === 'Hybrid';
                    var meetingNotEnded = Date.now() < (Number(props.waktu_selesai_ts) * 1000);
                    if (isAdmin && props.status === 'approved' && isOnlineOrHybrid && meetingNotEnded) {
                        manualZoomForm.classList.remove('hidden');
                        manualZoomForm.action = '<?= base_url('meeting/manual-zoom/') ?>' + event.id;
                        manualZoomInput.value = props.zoom_join_url || '';
                        showContainer = true;
                    } else {
                        manualZoomForm.classList.add('hidden');
                        manualZoomInput.value = '';
                    }
                }

                adminActions.classList.toggle('hidden', !showContainer);
            }

            // Owner Actions (Delete)
            var ownerActions = document.getElementById('eventOwnerActions');

            if (ownerActions) {
                var editMeetingLink = document.getElementById('editMeetingLink');
                var deleteForm = document.getElementById('deleteForm');
                deleteForm.elements.booking_version.value = props.bookingVersion || '';
                
                editMeetingLink.classList.add('hidden');
                deleteForm.classList.add('hidden');
                ownerActions.classList.add('hidden');

                if (props.canManage) {
                    editMeetingLink.href = '<?= base_url('meeting/edit/') ?>' + event.id;
                    editMeetingLink.classList.remove('hidden');
                    // Direct Delete
                    deleteForm.action = '<?= base_url('meeting/delete/') ?>' + event.id;
                    deleteForm.classList.remove('hidden');
                    ownerActions.classList.remove('hidden');
                }
            }
            
            var eventModalEl = document.getElementById('eventDetailsModal');
            var eventModal = bootstrap.Modal.getOrCreateInstance(eventModalEl);
            eventModalEl.addEventListener('hidden.bs.modal', function() { info.el.focus(); }, { once: true });

            // Populate audit trail (admin only)
            var auditSection = document.getElementById('eventAuditSection');
            if (auditSection) {
                var hasAudit = false;
                var statusRow = document.getElementById('auditStatusRow');
                var editRow = document.getElementById('auditEditRow');
                if (props.status_changed_by_name && props.status_changed_at) {
                    var statusLabel = props.status === 'approved' ? 'Disetujui' : (props.status === 'rejected' ? 'Ditolak' : 'Status diubah');
                    document.getElementById('auditStatusText').textContent = statusLabel + ' oleh ' + props.status_changed_by_name + ' pada ' + moment(props.status_changed_at).format('DD MMM YYYY HH:mm');
                    statusRow.classList.remove('hidden');
                    hasAudit = true;
                } else {
                    statusRow.classList.add('hidden');
                }
                if (props.last_edited_by_name && props.last_edited_at) {
                    document.getElementById('auditEditText').textContent = 'Diedit oleh ' + props.last_edited_by_name + ' pada ' + moment(props.last_edited_at).format('DD MMM YYYY HH:mm');
                    editRow.classList.remove('hidden');
                    hasAudit = true;
                } else {
                    editRow.classList.add('hidden');
                }
                var createdRow = document.getElementById('auditCreatedRow');
                if (props.pegawai && props.created_at) {
                    document.getElementById('auditCreatedText').textContent = 'Di-input oleh ' + props.pegawai + ' pada ' + moment(props.created_at).format('DD MMM YYYY HH:mm');
                    createdRow.classList.remove('hidden');
                    hasAudit = true;
                } else {
                    createdRow.classList.add('hidden');
                }
                auditSection.classList.toggle('hidden', !hasAudit);
            }

            // Show Zoom links (only for admin or meeting owner)
            var zoomSection = document.getElementById('eventZoomSection');
            if (zoomSection) {
                var isOnlineOrHybrid = props.tipe === 'Online' || props.tipe === 'Hybrid';
                var hasJoinUrl = props.zoom_join_url && props.zoom_join_url !== '';
                var canSeeZoom = props.canManage;
                var meetingNotEnded = Date.now() < (Number(props.waktu_selesai_ts) * 1000);
                var meetingStart = Number(props.waktu_mulai_ts) * 1000;
                var canHostNow = meetingNotEnded && Date.now() >= (meetingStart - 3600000);
                var joinUrl = safeHttpUrl(props.zoom_join_url);
                if (isOnlineOrHybrid && props.status === 'approved' && hasJoinUrl && canSeeZoom) {
                    zoomSection.classList.remove('hidden');
                    document.getElementById('zoomJoinLink').href = joinUrl || '#';
                    var hostLink = document.getElementById('zoomHostLink');
                    var hostLinkCopy = document.getElementById('zoomHostLinkCopy');
                    var hostLinkInput = document.getElementById('zoomHostLinkInput');

                    if (canHostNow && props.zoomHostUrl) {
                        var hostUrl = props.zoomHostUrl;
                        hostLink.href = hostUrl;
                        hostLink.classList.remove('hidden');
                        hostLinkInput.value = hostUrl;
                        hostLinkCopy.classList.remove('hidden');
                    } else {
                        hostLink.href = '#';
                        hostLink.classList.add('hidden');
                        hostLinkInput.value = '';
                        hostLinkCopy.classList.add('hidden');
                    }
                } else {
                    zoomSection.classList.add('hidden');
                }
            }

            eventModal.show();
        }
    });
    if (calendar) {
        calendar.render();
        calendarReady = true;
        calendarStatus.remove();
    } else {
        calendarStatus.textContent = 'Kalender gagal dimuat. Muat ulang halaman untuk mencoba lagi.';
    }

    // Auto-open create modal via ?action=create (used by topbar "+ Meeting")
    try {
        var params = new URLSearchParams(window.location.search);
        if (params.get('action') === 'create') {
            var modalEl = document.getElementById('createMeetingModal');
            if (modalEl && window.bootstrap) {
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            }
        }
    } catch (e) {}

    // Auto-hide toast (pauses on hover, focus, or hidden tab)
    var toast = document.getElementById('flashToast');
    if (toast) {
        var closeBtn = toast.querySelector('.toast-close');
        if (closeBtn) closeBtn.addEventListener('click', function() { window.dismissToast(toast); });
        window.attachToastTimer(toast, 4000);
    }

    // Copy host shortlink in event modal
    var hostLinkCopyBtn = document.getElementById('zoomHostLinkCopy');
    if (hostLinkCopyBtn) {
        hostLinkCopyBtn.addEventListener('click', function() {
            var input = document.getElementById('zoomHostLinkInput');
            if (!input || !input.value) return;
            navigator.clipboard.writeText(input.value).then(function() {
                window.flashCopyFeedback && window.flashCopyFeedback(hostLinkCopyBtn, 'Tersalin');
            }, function() {
                alert('Gagal menyalin link.');
            });
        });
    }

    // Handle "Lainnya" checkbox
    const fasilitasLainnyaCheckbox = document.getElementById('fasilitas_lainnya_checkbox');
    const fasilitasLainnyaText = document.getElementById('fasilitas_lainnya_text');
    if (fasilitasLainnyaCheckbox && fasilitasLainnyaText) {
        fasilitasLainnyaCheckbox.addEventListener('change', function() {
            if (this.checked) {
                fasilitasLainnyaText.classList.remove('hidden');
                fasilitasLainnyaText.required = true;
                fasilitasLainnyaText.focus();
            } else {
                fasilitasLainnyaText.classList.add('hidden');
                fasilitasLainnyaText.required = false;
                fasilitasLainnyaText.value = '';
            }
        });
    }

    // Handle Room Type Change for Facilities Visibility
    const ruanganSelect = document.getElementById('ruangan_id');
    const fasilitasContainer = document.getElementById('fasilitas_container');

    function toggleFasilitas() {
        const selectedOption = ruanganSelect.options[ruanganSelect.selectedIndex];
        const tipe = selectedOption ? selectedOption.getAttribute('data-tipe') : '';
        const roomContainer = document.getElementById('room_container');
        const participantsContainer = document.getElementById('participants_container');
        const participantsInput = document.getElementById('jumlah_peserta');
        
        if (tipe === 'Online') {
            if (roomContainer) {
                roomContainer.classList.remove('col-half');
                roomContainer.classList.add('col-full');
            }
            fasilitasContainer.classList.add('hidden');
            const checkboxes = fasilitasContainer.querySelectorAll('input[type="checkbox"]');
            checkboxes.forEach(cb => cb.checked = false);
            if (fasilitasLainnyaText) {
                fasilitasLainnyaText.classList.add('hidden');
                fasilitasLainnyaText.value = '';
            }
            if (participantsContainer) participantsContainer.classList.add('hidden');
            if (participantsInput) { participantsInput.required = false; participantsInput.value = ''; }
        } else {
            if (roomContainer) {
                roomContainer.classList.remove('col-full');
                roomContainer.classList.add('col-half');
            }
            fasilitasContainer.classList.remove('hidden');
            if (participantsContainer) participantsContainer.classList.remove('hidden');
            if (participantsInput) participantsInput.required = true;
        }
    }

    if (ruanganSelect && fasilitasContainer) {
        ruanganSelect.addEventListener('change', toggleFasilitas);
        toggleFasilitas();
        var createForm = document.getElementById('createMeetingForm');
        if (createForm) createForm.setAttribute('data-reveal-ready', '');
    }
});
</script>
<?= $this->endSection() ?>
