<?= $this->extend('layout') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('css/meeting.css') ?>">
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php
    $startDate = $filters['start_date'];
    $endDate = $filters['end_date'];
    $statusFilter = $filters['status'];
    $rangeKey = $filters['range'];
    $reportUrl = base_url('meeting/all') . '?' . http_build_query($filters);
    $today = date('Y-m-d');
    $activeRange = $rangeKey;
    if ($activeRange === 'custom') {
        $activeRange = $statusFilter === 'pending'
            ? 'pending'
            : (($startDate === $today && $endDate === $today) ? 'today' : '');
    }
?>

<div class="page-header">
    <div>
        <h1 class="page-title" id="meetingsTableTitle">Semua kegiatan</h1>
        <p class="page-subtitle">Riwayat pemesanan ruangan dan meeting daring.</p>
    </div>
    <div class="page-actions">
        <a class="btn btn-secondary" href="<?= esc($reportUrl . '&format=csv', 'attr') ?>">
            <i class="fas fa-file-export" aria-hidden="true"></i> Unduh CSV
        </a>
        <a class="btn btn-secondary" href="<?= esc($reportUrl . '&format=print', 'attr') ?>">
            <i class="fas fa-print" aria-hidden="true"></i> Lihat untuk dicetak
        </a>
    </div>
</div>

<search aria-label="Filter riwayat meeting">
<form id="filterForm" action="<?= base_url('meeting/all') ?>" method="get" class="report-filter">
    <div class="field">
        <label class="field-label" for="q">Cari</label>
        <input class="input" type="search" id="q" name="q" maxlength="100" placeholder="Cari kegiatan atau ruangan" enterkeyhint="search" value="<?= esc($filters['q'], 'attr') ?>">
    </div>
    <div class="field">
        <label class="field-label" for="start_date">Dari</label>
        <input class="input" type="date" id="start_date" name="start_date" value="<?= esc($startDate, 'attr') ?>">
    </div>
    <div class="field">
        <label class="field-label" for="end_date">Sampai</label>
        <input class="input" type="date" id="end_date" name="end_date" value="<?= esc($endDate, 'attr') ?>">
    </div>
    <div class="field">
        <label class="field-label" for="status">Status</label>
        <select class="input" id="status" name="status">
            <?php foreach (['all' => 'Semua status', 'pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan'] as $key => $label): ?>
                <option value="<?= $key ?>"<?= $statusFilter === $key ? ' selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="row-actions">
        <button type="submit" class="btn btn-primary">Terapkan</button>
        <a class="btn btn-ghost" href="<?= base_url('meeting/all') ?>">Atur ulang</a>
    </div>
    <div class="chip-row" role="group" aria-label="Filter cepat tanggal">
        <?php
            $chips = [
                'today'   => ['label' => 'Hari ini',     'start' => $today, 'end' => $today],
                'week'    => ['label' => 'Minggu ini',   'start' => date('Y-m-d', strtotime('monday this week')), 'end' => date('Y-m-d', strtotime('sunday this week'))],
                'month'   => ['label' => 'Bulan ini',    'start' => date('Y-m-01'), 'end' => date('Y-m-t')],
                'pending' => ['label' => 'Menunggu', 'status' => 'pending'],
            ];
        ?>
        <?php foreach ($chips as $key => $chip): ?>
            <?php
                $href = base_url('meeting/all') . '?range=' . $key;
                if (isset($chip['start']))  $href .= '&start_date=' . $chip['start'] . '&end_date=' . $chip['end'];
                if (isset($chip['status'])) $href .= '&status=' . $chip['status'];
                $active = $activeRange === $key;
            ?>
            <a class="chip<?= $active ? ' is-active' : '' ?>" href="<?= esc($href, 'attr') ?>"<?= $active ? ' aria-current="true"' : '' ?>><?= esc($chip['label']) ?></a>
        <?php endforeach; ?>
    </div>
</form>
</search>
<?php if (!$handoverMode && $handoverCount): ?>
    <p class="handover-panel" role="status">
        Pemilik <?= (int) $handoverCount ?> meeting tidak dapat mengakses MeetingKu.
        <a href="<?= site_url('meeting/all?handover=1') ?>#handover">Tinjau rapat yang perlu dialihkan</a>
    </p>
<?php elseif ($handoverMode): ?>
    <section class="handover-panel" id="handover" aria-labelledby="handoverHeading">
        <h2 id="handoverHeading">Meeting perlu dialihkan</h2>
        <?php if (!$handoverCandidates): ?>
            <p>Tidak ada meeting mendatang dari pemilik yang tidak dapat memakai aplikasi.</p>
        <?php else: ?>
            <p><?= (int) $handoverCount ?> meeting menunggu atau disetujui yang belum berakhir. Daftar ini mencakup semua tanggal.</p>
            <div class="table-scroll" tabindex="0" role="region" aria-labelledby="handoverHeading">
                <table class="table-modern meeting-table">
                    <thead><tr><th>Kegiatan</th><th>Pemilik saat ini</th><th>Waktu</th><th>Aksi</th></tr></thead>
                    <tbody>
                    <?php foreach ($handoverCandidates as $candidate): ?>
                        <tr>
                            <td><?= esc($candidate['nama_keg']) ?></td>
                            <td><?= esc($candidate['nama_pegawai'] ?? 'Tidak diketahui') ?></td>
                            <td><?= date('d M Y H.i', strtotime($candidate['waktu_mulai'])) ?></td>
                            <td><a class="btn btn-secondary" href="<?= esc(base_url('meeting/edit/' . $candidate['id'] . '#handover'), 'attr') ?>">Alihkan</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?= view('meeting/pagination', ['pager' => $pager, 'group' => 'handover', 'label' => 'Halaman pengalihan meeting']) ?>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?= view('meeting/table', [
    'rows' => $meetings,
    'offset' => 0,
    'group' => 'default',
    'titleId' => 'meetingsTableTitle',
    'empty' => 'Tidak ada meeting yang cocok. Coba ubah atau atur ulang filter.',
    'pager' => $pager,
    'pagerLabel' => 'Halaman riwayat meeting',
]) ?>
<?php require __DIR__ . '/dialogs.php'; ?>
<?= $this->endSection() ?>
