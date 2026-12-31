<?php $statusLabels = ['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan']; ?>
<div class="card">
    <div class="table-scroll" role="region" aria-labelledby="<?= esc($titleId, 'attr') ?>">
        <table class="table-modern meeting-table" aria-labelledby="<?= esc($titleId, 'attr') ?>">
            <thead>
                <tr>
                    <th scope="col">Kegiatan</th>
                    <th scope="col">Ruangan</th>
                    <th scope="col">Waktu (WITA)</th>
                    <th scope="col">Status</th>
                    <th scope="col">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="5"><div class="empty-state"><?= esc($empty) ?></div></td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $index => $row): ?>
                    <?php
                        $start = strtotime($row['waktu_mulai']);
                        $end = strtotime($row['waktu_selesai']);
                        $sameDay = date('Y-m-d', $start) === date('Y-m-d', $end);
                    ?>
                    <tr>
                        <td><?= esc($row['nama_keg']) ?></td>
                        <td><?= esc($row['nama_ruangan']) ?></td>
                        <td>
                            <?= date($group === 'today' ? 'H.i' : 'd M Y · H.i', $start) ?> – <?= date($sameDay ? 'H.i' : 'd M Y · H.i', $end) ?>
                        </td>
                        <td>
                            <span class="badge-status status-mark badge-<?= esc($row['status'], 'attr') ?>"><?= esc($statusLabels[$row['status']] ?? $row['status']) ?></span>
                        </td>
                        <td>
                            <div class="table-buttons">
                                <button type="button" data-detail="<?= $index + $offset ?>" aria-haspopup="dialog" aria-label="Detail <?= esc($row['nama_keg'], 'attr') ?>">Detail</button>
                                <?php if (!empty($row['zoom_join_url'])): ?>
                                    <button type="button" data-copy="<?= esc($row['zoom_join_url'], 'attr') ?>">Salin Zoom</button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= view('meeting/pagination', ['pager' => $pager, 'group' => $group, 'label' => $pagerLabel]) ?>
</div>
