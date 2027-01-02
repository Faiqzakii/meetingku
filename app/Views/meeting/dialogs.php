<?php
    $canCreate = isset($formToken);
    $retryCreate = $canCreate && isset($bookingRetry['input']);
    if ($actionResult !== null) {
        $error = $actionResult['error'];
        $success = $actionResult['success'];
        $resultTitle = $actionResult['title'];
    } else {
        $error = session()->getFlashdata('error');
        $success = session()->getFlashdata('success');
        $resultTitle = session()->getFlashdata('meeting_result');
    }
    $data = [
        'events' => $events,
        'approvedMeeting' => $approvedMeeting,
        'admin' => $isAdmin,
        'base' => base_url('meeting/'),
        'retryCreate' => (bool) $retryCreate,
    ];
?>
<script type="application/json" id="meetingData"><?= json_encode($data, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) ?></script>
<script type="module" src="<?= base_url('js/meeting.js') ?>"></script>
<?php if (($error && !$retryCreate) || ($resultTitle && $success)): ?>
    <dialog id="meetingResult" class="meeting-dialog" aria-labelledby="resultHeading" aria-describedby="resultMessage">
        <header class="meeting-heading">
            <h2 id="resultHeading"><?= esc($error ? 'Perubahan belum tersimpan' : $resultTitle) ?></h2>
            <button type="button" class="btn btn-ghost btn-icon" data-dismiss aria-label="Tutup">&times;</button>
        </header>
        <p id="resultMessage" class="<?= $error ? 'booking-error' : 'meeting-summary' ?>"><?= esc($error ?: $success) ?></p>
        <footer class="meeting-actions"><button type="button" class="btn btn-primary" data-dismiss>Mengerti</button></footer>
    </dialog>
<?php elseif ($success && !$approvedMeeting): ?>
    <div class="toast-container">
        <div class="toast-notification toast-success" role="status">
            <span><?= esc($success) ?></span>
            <button class="toast-close" type="button" aria-label="Tutup notifikasi">&times;</button>
        </div>
    </div>
<?php endif; ?>
<?php if ($canCreate): ?>
    <dialog id="createMeetingModal" class="meeting-dialog" aria-labelledby="createHeading" data-today="<?= date('Y-m-d') ?>">
        <header class="meeting-heading">
            <h2 id="createHeading">Buat meeting</h2>
            <button type="button" class="btn btn-ghost btn-icon" data-dismiss aria-label="Tutup">&times;</button>
        </header>
        <form method="post" action="<?= base_url('meeting/create') ?>" id="createMeetingForm" class="booking-form">
            <?= csrf_field() ?>
            <input type="hidden" name="form_token" value="<?= esc($formToken, 'attr') ?>">
            <?php if ($retryCreate): ?>
                <div role="alert" class="booking-error">
                    <?= esc($bookingRetry['error']) ?>
                    <?php foreach ($bookingRetry['errors'] as $message): ?>
                        <div><?= esc($message) ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php require __DIR__ . '/fields.php'; ?>
            <footer class="meeting-actions">
                <button type="button" class="btn btn-secondary" data-dismiss>Batal</button>
                <button type="submit" class="btn btn-primary">Simpan</button>
            </footer>
        </form>
    </dialog>
<?php endif; ?>
<dialog id="eventDetailsModal" class="meeting-dialog" aria-labelledby="detailHeading">
    <header class="meeting-heading">
        <h2 id="detailHeading" tabindex="-1">Detail meeting</h2>
        <button type="button" class="btn btn-ghost btn-icon" data-dismiss aria-label="Tutup">&times;</button>
    </header>
    <div class="meeting-summary">
        <h3></h3><p></p><strong></strong>
    </div>
    <div id="meetingDetail">
        <dl class="meeting-meta">
            <dt>Status</dt><dd id="eventStatus"></dd>
            <dt>Pemohon</dt><dd id="eventPegawai"></dd>
            <dt>Peserta</dt><dd id="eventPeserta"></dd>
            <dt>Fasilitas</dt><dd id="eventFasilitas"></dd>
        </dl>
        <?php if ($isAdmin): ?>
            <details id="eventAudit" hidden><summary>Log aktivitas</summary><ul></ul></details>
        <?php endif; ?>
        <?php if (session()->get('logged_in')): ?>
            <div id="eventZoom" hidden>
                <div id="noZoom">Belum ada tautan Zoom</div>
                <a class="btn btn-secondary" id="zoomJoinLink" target="_blank" rel="noopener noreferrer">Gabung Zoom</a>
                <button type="button" class="btn btn-secondary" id="zoomCopy">Salin tautan</button>
                <a class="btn btn-secondary" id="zoomHostLink" target="_blank" rel="noopener noreferrer">Host Zoom</a>
                <button type="button" class="btn btn-secondary" id="hostCopy">Salin tautan host</button>
                <span id="hostWait">Host tersedia 1 jam sebelum meeting.</span>
                <span id="copyStatus" role="status"></span>
            </div>
            <footer class="meeting-actions" hidden>
                <button class="btn btn-ghost" type="button" data-action="delete">Hapus meeting</button>
                <a class="btn btn-secondary" id="editMeetingLink">Edit</a>
                <?php if ($isAdmin): ?>
                    <button class="btn btn-secondary" type="button" data-action="rejected">Tolak</button>
                    <button class="btn btn-primary" type="button" data-action="approved">Setujui</button>
                    <button class="btn btn-secondary" type="button" data-action="manual">Tautan manual</button>
                    <button class="btn btn-primary" type="button" data-action="send">Kirim Zoom</button>
                <?php endif; ?>
            </footer>
        <?php endif; ?>
    </div>
    <?php if (session()->get('logged_in')): ?>
        <form id="meetingAction" method="post" hidden>
            <?= csrf_field() ?>
            <input type="hidden" name="action_token" value="<?= esc($actionToken ?? '', 'attr') ?>">
            <?php if (isset($calendarDate)): ?>
                <input type="hidden" name="calendar_day" value="<?= esc($calendarDate, 'attr') ?>">
            <?php endif; ?>
            <input type="hidden" name="booking_version">
            <input type="hidden" name="status">
            <?php if ($isAdmin): ?>
                <div class="field" id="manualZoom" hidden>
                    <label class="field-label" for="manualZoomUrl">Tautan peserta Zoom</label>
                    <input class="input" type="url" id="manualZoomUrl" name="zoom_join_url" aria-describedby="actionText zoomError" required disabled placeholder="https://us02web.zoom.us/j/…">
                    <span id="zoomError" role="alert"></span>
                </div>
            <?php endif; ?>
            <p id="actionText"></p>
            <footer class="meeting-actions">
                <button class="btn btn-secondary" type="button" id="cancelAction">Batal</button>
                <button class="btn btn-primary" type="submit"></button>
            </footer>
        </form>
    <?php endif; ?>
</dialog>
