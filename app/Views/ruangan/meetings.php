<?= $this->extend('layout') ?>

<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('css/meeting.css') ?>">
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php
$backUrl = $loggedIn
    ? base_url('ruangan')
    : base_url() . '?' . http_build_query(['room' => $ruangan['id'], 'date' => $date]);
$createUrl = base_url() . '?' . http_build_query(['room' => $ruangan['id'], 'date' => $date, 'action' => 'create']);
$statusLabels = ['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan'];
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Agenda · <?= esc($ruangan['nama_ruangan']) ?></h1>
        <p class="page-subtitle"><?= esc($ruangan['tipe']) ?> · <?= esc(\CodeIgniter\I18n\Time::parse($date, null, 'id')->toLocalizedString('EEEE, d MMMM yyyy')) ?></p>
    </div>
    <div class="page-actions">
        <a href="<?= esc($backUrl, 'attr') ?>" class="btn btn-ghost">
            <i class="fas fa-arrow-left" aria-hidden="true"></i> <?= $loggedIn ? 'Kembali ke Ruangan' : 'Kembali ke Kalender' ?>
        </a>
        <?php if ($loggedIn && bool_val($ruangan['is_active'] ?? true)): ?>
            <a href="<?= esc($createUrl, 'attr') ?>" class="btn btn-primary">
                <i class="fas fa-plus" aria-hidden="true"></i> Buat meeting di ruangan ini
            </a>
        <?php endif; ?>
    </div>
</div>

<form method="GET" action="<?= base_url('ruangan/' . $ruangan['id'] . '/meetings') ?>" class="card" style="margin-bottom:20px;">
    <div class="card-section" style="display:flex;flex-wrap:wrap;gap:14px;align-items:flex-end;">
        <div class="field" style="min-width:200px;">
            <label class="field-label" for="date">Tanggal</label>
            <input class="input" type="date" id="date" name="date" value="<?= esc($date, 'attr') ?>">
        </div>
        <div class="row-actions">
            <button class="btn btn-primary" type="submit"><i class="fas fa-filter" aria-hidden="true"></i> Tampilkan</button>
            <a href="<?= base_url('ruangan/' . $ruangan['id'] . '/meetings') ?>?date=<?= date('Y-m-d') ?>" class="btn btn-ghost">Hari ini</a>
        </div>
    </div>
</form>

<div class="card">
    <div class="card-section">
        <?php if (empty($meetings)): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="fas fa-calendar-xmark" aria-hidden="true"></i></div>
                <p class="empty-state-title"><?= $loggedIn ? 'Tidak ada meeting terjadwal' : 'Tidak ada rapat yang disetujui' ?></p>
                <p class="empty-state-desc">Coba pilih tanggal lain atau periksa ruangan lain.</p>
            </div>
        <?php else: ?>
            <ul class="stack" style="margin:0;padding:0;list-style:none;">
                <?php foreach ($meetings as $index => $meeting): ?>
                    <?php
                    $start = new DateTimeImmutable($meeting['waktu_mulai']);
                    $end = new DateTimeImmutable($meeting['waktu_selesai']);
                    $status = (string) $meeting['status'];
                    ?>
                    <li style="border:1px solid var(--border);border-radius:var(--radius-md);padding:14px 16px;display:flex;flex-wrap:wrap;gap:12px;justify-content:space-between;align-items:center;">
                        <div style="min-width:0;flex:1;">
                            <h3 class="clamp-2" style="font-size:.95rem;font-weight:700;color:var(--ink);margin:0 0 4px;" title="<?= esc($meeting['nama_keg'], 'attr') ?>">
                                <?= esc($meeting['nama_keg']) ?>
                            </h3>
                            <p class="tabular-nums" style="margin:0;color:var(--body);font-size:.8125rem;overflow-wrap:anywhere;">
                                <i class="fas fa-clock" aria-hidden="true" style="color:var(--mute);"></i>
                                <?= $start->format($start->format('Y-m-d') === $date ? 'H:i' : 'd/m H:i') ?>
                                –
                                <?= $end->format($end->format('Y-m-d') === $date ? 'H:i' : 'd/m H:i') ?>
                                <?php if ($loggedIn): ?>
                                    · <i class="fas fa-user" aria-hidden="true" style="color:var(--mute);margin-left:6px;"></i>
                                    <?= esc($meeting['nama_pegawai'] ?? '—') ?>
                                <?php endif; ?>
                            </p>
                        </div>
                        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;flex-shrink:0;">
                            <span class="badge-status status-mark badge-<?= esc($status, 'attr') ?>">
                                <?= esc($statusLabels[$status] ?? ucfirst($status)) ?>
                            </span>
                            <button type="button" class="btn btn-row btn-row-detail" data-detail="<?= $index ?>" aria-haspopup="dialog" aria-label="Detail <?= esc($meeting['nama_keg'], 'attr') ?>">Detail</button>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</div>
<?php if (isset($events)): ?>
    <?php require APPPATH . 'Views/meeting/dialogs.php'; ?>
<?php endif; ?>
<?= $this->endSection() ?>
