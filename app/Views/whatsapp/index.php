<?= $this->extend('layout') ?>

<?= $this->section('styles') ?>
<style>
    .wa-header { margin-bottom:clamp(22px, 3vw, 40px); }
    .wa-session { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:20px; min-height:164px; }
    .wa-session-info { flex:1 1 32rem; min-width:0; overflow-wrap:anywhere; }
    .wa-session-heading { display:flex; align-items:center; gap:12px 24px; flex-wrap:wrap; }
    .wa-session-heading h2, .wa-queue-title { font:800 1.3rem/1.45 var(--font-display); margin:0; }
    .wa-session-info p { margin:14px 0 0; font-size:.9375rem; }
    .wa-session-info .wa-description { color:var(--body); font-size:.875rem; }
    .wa-session-status { display:inline-flex; align-items:center; gap:7px; max-width:100%; padding:6px 10px; border-radius:var(--radius-sm); font-size:.75rem; font-weight:700; line-height:1.5; overflow-wrap:anywhere; }
    .wa-session-status i { flex-shrink:0; }
    .wa-session-status.is-success { background:var(--success-soft); color:#166534; }
    .wa-session-status.is-warning { background:var(--warning-soft); color:#92400e; }
    .wa-session-status.is-danger { background:var(--danger-soft); color:#991b1b; }
    .wa-session-status.is-neutral { background:var(--canvas-soft); color:var(--body); }
    .wa-session-error { color:#991b1b; }
    .wa-queue-title { margin:clamp(28px, 4vw, 48px) 0 20px; }
    .wa-queue .table-modern tbody td { height:80px; }
    .wa-timestamp, .wa-recipient { white-space:nowrap; }
    .wa-queue-error { max-width:380px; min-width:12rem; color:var(--body); overflow-wrap:anywhere; }
    @media (max-width: 640px) {
        .wa-session .btn { width:100%; }
    }
</style>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php
    $state = is_string($status['status'] ?? null) && trim($status['status']) !== '' ? $status['status'] : 'UNKNOWN';
    $hasStatusError = !empty($status['error']);
    $sessionStates = [
        'CONNECTED' => ['success', 'fa-circle-check', 'WhatsApp terhubung', 'Perangkat siap digunakan untuk mengirim pesan dari antrean.'],
        'DISCONNECTED' => ['warning', 'fa-plug-circle-xmark', 'WhatsApp terputus', 'Perangkat sudah login tetapi belum terhubung. Periksa koneksi melalui dashboard GOWA.'],
        'NOT_LOGGED_IN' => ['warning', 'fa-qrcode', 'Perangkat belum login', 'Pilih perangkat ini di dashboard GOWA dan pindai kode QR untuk menghubungkan akun WhatsApp.'],
    ];
    [$sessionTone, $sessionIcon, $sessionTitle, $sessionDescription] = $hasStatusError
        ? ['danger', 'fa-triangle-exclamation', 'Status koneksi belum dapat diperiksa', 'MeetingKu tidak dapat memastikan koneksi WhatsApp. Periksa layanan dan perangkat melalui dashboard GOWA.']
        : ($sessionStates[$state] ?? ['neutral', 'fa-circle-question', 'Status perangkat belum dikenali', 'Kesiapan pengiriman belum dapat dipastikan. Periksa status perangkat melalui dashboard GOWA.']);
    $hasQueueErrors = false;
    foreach ($queue as $message) {
        if (($message['last_error'] ?? '') !== '') {
            $hasQueueErrors = true;
            break;
        }
    }
?>
    <div class="page-header wa-header">
        <div>
            <h1 class="page-title">WhatsApp</h1>
            <p class="page-subtitle">Status koneksi dan pengiriman notifikasi meeting.</p>
        </div>
    </div>
    <?php if ($success = session()->getFlashdata('success')): ?><p role="status"><?= esc($success) ?></p><?php endif; ?>
    <?php if ($error = session()->getFlashdata('error')): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
    <section class="card" aria-labelledby="wa-session-title">
        <div class="card-section wa-session">
            <div class="wa-session-info">
                <div class="wa-session-heading">
                    <h2 id="wa-session-title">Koneksi WhatsApp</h2>
                    <span class="wa-session-status is-<?= esc($sessionTone, 'attr') ?>">
                        <i class="fas <?= esc($sessionIcon, 'attr') ?>" aria-hidden="true"></i>
                        <?= $hasStatusError ? 'Tidak terverifikasi' : esc($state) ?>
                    </span>
                </div>
                <p>ID perangkat: <?= esc($deviceId) ?></p>
                <p class="wa-description"><?= esc($sessionTitle) ?>. <?= esc($sessionDescription) ?></p>
                <?php if ($hasStatusError): ?>
                    <p class="wa-session-error" role="alert"><?= esc($status['error']) ?></p>
                <?php endif; ?>
            </div>
            <?php if ($dashboardUrl !== null): ?>
                <a class="btn btn-secondary" href="<?= esc($dashboardUrl, 'attr') ?>" target="_blank" rel="noopener noreferrer" aria-label="Buka dasbor GOWA (tab baru)">
                    Buka dasbor GOWA <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i>
                </a>
            <?php endif; ?>
        </div>
    </section>

    <h2 class="wa-queue-title" id="wa-queue-title">Antrean terbaru</h2>
    <section class="card wa-queue">
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="wa-queue-title">
            <table class="table-modern">
                <thead>
                    <tr>
                        <th scope="col">ID</th>
                        <th scope="col">Tujuan</th>
                        <th scope="col">Status</th>
                        <th scope="col">Percobaan</th>
                        <th scope="col">Jadwal (<?= esc(date('T')) ?>)</th>
                        <th scope="col">Terkirim</th>
                        <?php if ($hasQueueErrors): ?><th scope="col">Kesalahan</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($queue as $row): ?>
                    <?php
                        $badgeClass = match ($row['status']) {
                            'sent' => ' badge-approved',
                            'failed' => ' badge-rejected',
                            'pending', 'processing', 'needs_review' => ' badge-pending',
                            default => '',
                        };
                    ?>
                    <tr>
                        <td class="tabular-nums"><?= esc($row['id']) ?></td>
                        <td><code class="wa-recipient tabular-nums"><?= esc($row['to_number']) ?></code></td>
                        <td><span class="badge-status<?= $badgeClass ?>"><?= esc($row['status']) ?></span></td>
                        <td class="tabular-nums"><?= esc($row['attempts']) ?></td>
                        <td class="wa-timestamp tabular-nums"><?= esc($row['scheduled_at'] ?? '–') ?></td>
                        <td class="wa-timestamp tabular-nums"><?= esc($row['sent_at'] ?? '–') ?></td>
                        <?php if ($hasQueueErrors): ?><td class="wa-queue-error"><?= esc($row['last_error'] ?? '') ?></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($queue)): ?>
                    <tr>
                        <td colspan="6">
                            <div class="empty-state">
                                <p class="empty-state-title">Antrean WhatsApp kosong</p>
                                <p class="empty-state-desc">Pesan akan tampil setelah dijadwalkan untuk dikirim.</p>
                            </div>
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
<?= $this->endSection() ?>
