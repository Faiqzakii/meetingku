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
                            <td><a class="btn btn-secondary btn-sm" href="<?= esc(base_url('meeting/edit/' . $candidate['id'] . '#handover'), 'attr') ?>">Alihkan</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?= view('meeting/pagination', ['pager' => $pager, 'group' => 'handover', 'label' => 'Halaman pengalihan meeting']) ?>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if (!$handoverMode && !empty($pendingMeetings)): ?>
    <section class="triage-card" aria-labelledby="triageHeading">
        <header class="triage-header">
            <div class="triage-title-group">
                <h2 id="triageHeading" class="triage-title">Menunggu persetujuan</h2>
                <span class="triage-count tabular-nums"><?= count($pendingMeetings) ?></span>
            </div>
            <span class="triage-sub">Tinjau cepat tanpa membuka dialog bertingkat</span>
        </header>
        <div class="triage-list">
            <?php foreach ($pendingMeetings as $pIdx => $pending): ?>
                <?php
                    $pStart = strtotime($pending['waktu_mulai']);
                    $pEnd = strtotime($pending['waktu_selesai']);
                    $pSameDay = date('Y-m-d', $pStart) === date('Y-m-d', $pEnd);
                    $pNeedsHandover = isset($handoverIds[(int) $pending['id']]);
                    $pVersion = \App\Models\MeetingModel::formVersion($pending);
                ?>
                <div class="triage-item">
                    <div class="triage-info">
                        <div class="triage-event-title">
                            <span><?= esc($pending['nama_keg']) ?></span>
                            <?php if ($pNeedsHandover): ?>
                                <span class="badge-handover"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> Perlu dialihkan</span>
                            <?php endif; ?>
                        </div>
                        <div class="triage-meta">
                            <span><strong>Pemohon:</strong> <?= esc($pending['nama_pegawai'] ?? 'Tidak diketahui') ?></span>
                            <span>·</span>
                            <span><?= esc($pending['nama_ruangan']) ?></span>
                            <span>·</span>
                            <span><?= date('d M Y, H.i', $pStart) ?> – <?= date($pSameDay ? 'H.i' : 'd M Y, H.i', $pEnd) ?> WITA</span>
                        </div>
                    </div>
                    <div class="triage-actions">
                        <?php if ($pNeedsHandover): ?>
                            <a class="btn btn-row btn-row-handover" href="<?= esc(base_url('meeting/edit/' . $pending['id'] . '#handover'), 'attr') ?>">Alihkan</a>
                        <?php endif; ?>
                        <form method="post" action="<?= esc(base_url('meeting/status/' . $pending['id']), 'attr') ?>" style="display:inline;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action_token" value="<?= esc($actionToken, 'attr') ?>">
                            <input type="hidden" name="booking_version" value="<?= esc($pVersion, 'attr') ?>">
                            <input type="hidden" name="status" value="approved">
                            <button type="submit" class="btn btn-row btn-row-approve"><i class="fas fa-check" aria-hidden="true"></i> Setujui</button>
                        </form>
                        <form method="post" action="<?= esc(base_url('meeting/status/' . $pending['id']), 'attr') ?>" style="display:inline;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action_token" value="<?= esc($actionToken, 'attr') ?>">
                            <input type="hidden" name="booking_version" value="<?= esc($pVersion, 'attr') ?>">
                            <input type="hidden" name="status" value="rejected">
                            <button type="submit" class="btn btn-row btn-row-reject"><i class="fas fa-times" aria-hidden="true"></i> Tolak</button>
                        </form>
                        <button type="button" class="btn btn-row btn-row-detail" data-detail="<?= (int) $pendingEventMap[$pIdx] ?>" aria-haspopup="dialog" aria-label="Detail <?= esc($pending['nama_keg'], 'attr') ?>">Detail</button>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<?php $statusLabels = ['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan']; ?>
<div class="card">
    <div class="section-bar">
        <h2>Riwayat &amp; jadwal kegiatan</h2>
        <span><?= esc(count($meetings)) ?> kegiatan ditampilkan</span>
    </div>
    <div class="table-scroll" role="region" aria-labelledby="meetingsTableTitle">
        <table class="table-modern meeting-table table-opt-b" aria-labelledby="meetingsTableTitle">
            <thead>
                <tr>
                    <th scope="col">Kegiatan</th>
                    <th scope="col">Pemohon / Penanggung jawab</th>
                    <th scope="col">Ruangan</th>
                    <th scope="col">Waktu (WITA)</th>
                    <th scope="col">Status</th>
                    <th scope="col">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$meetings): ?>
                    <tr><td colspan="6"><div class="empty-state">Tidak ada meeting yang cocok. Coba ubah atau atur ulang filter.</div></td></tr>
                <?php endif; ?>
                <?php foreach ($meetings as $index => $row): ?>
                    <?php
                        $start = strtotime($row['waktu_mulai']);
                        $end = strtotime($row['waktu_selesai']);
                        $sameDay = date('Y-m-d', $start) === date('Y-m-d', $end);
                        $needsHandover = isset($handoverIds[(int) $row['id']]);
                    ?>
                    <tr>
                        <td><?= esc($row['nama_keg']) ?></td>
                        <td>
                            <div class="requester-cell">
                                <span class="requester-name"><?= esc($row['nama_pegawai'] ?? 'Tidak diketahui') ?></span>
                                <?php if ($needsHandover): ?>
                                    <span class="badge-handover"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> Perlu dialihkan</span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td><?= esc($row['nama_ruangan']) ?></td>
                        <td class="tabular-nums">
                            <?= date('d M Y · H.i', $start) ?> – <?= date($sameDay ? 'H.i' : 'd M Y · H.i', $end) ?>
                        </td>
                        <td>
                            <span class="badge-status status-mark badge-<?= esc($row['status'], 'attr') ?>"><?= esc($statusLabels[$row['status']] ?? $row['status']) ?></span>
                        </td>
                        <td>
                            <div class="row-actions-compact">
                                <?php if ($needsHandover): ?>
                                    <a class="btn btn-row btn-row-handover" href="<?= esc(base_url('meeting/edit/' . $row['id'] . '#handover'), 'attr') ?>">Alihkan</a>
                                <?php endif; ?>
                                <button type="button" class="btn btn-row btn-row-detail" data-detail="<?= (int) $meetingEventMap[$index] ?>" aria-haspopup="dialog" aria-label="Detail <?= esc($row['nama_keg'], 'attr') ?>">Detail</button>
                                <?php if (!empty($row['zoom_join_url'])): ?>
                                    <button type="button" class="btn btn-row btn-row-copy" data-copy="<?= esc($row['zoom_join_url'], 'attr') ?>" aria-label="Salin tautan Zoom <?= esc($row['nama_keg'], 'attr') ?>">
                                        <svg class="copy-icon" aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                                        <span>Salin Zoom</span>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= view('meeting/pagination', ['pager' => $pager, 'group' => 'default', 'label' => 'Halaman riwayat meeting']) ?>
</div>
<?php require __DIR__ . '/dialogs.php'; ?>
<?= $this->endSection() ?>
