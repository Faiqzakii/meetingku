<?= $this->extend('layout') ?>

<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('css/directory.css') ?>">
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php $createError = old('nama_ruangan', null, false) !== null ? session()->getFlashdata('error') : null; ?>

<div class="page-header">
    <div>
        <h1 class="page-title">Ruangan</h1>
        <p class="page-subtitle">Pilih Agenda untuk melihat jadwal setiap ruangan.</p>
    </div>
    <?php if ($isAdmin): ?>
        <div class="page-actions">
            <button type="button" class="btn btn-primary" data-directory-dialog="addRuanganModal" aria-haspopup="dialog">
                <i class="fas fa-plus" aria-hidden="true"></i> Tambah ruangan
            </button>
        </div>
    <?php endif; ?>
</div>

    <?php if (empty($ruangan)): ?>
        <div class="card empty-state">
            <div class="empty-state-icon"><i class="fas fa-building" aria-hidden="true"></i></div>
            <p class="empty-state-title">Belum ada data ruangan</p>
            <?php if ($isAdmin): ?>
                <p class="empty-state-desc">Gunakan Tambah Ruangan untuk membuat ruangan pertama.</p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="directory-filters">
            <div class="field">
                <label class="visually-hidden" for="searchRuangan">Cari ruangan</label>
                <input type="search" id="searchRuangan" class="input" placeholder="Cari nama ruangan..." enterkeyhint="search">
            </div>
            <div class="chip-row" role="group" aria-label="Filter tipe ruangan">
                <button type="button" class="chip is-active" data-filter-type="" aria-pressed="true">Semua</button>
                <button type="button" class="chip" data-filter-type="Offline" aria-pressed="false">Offline</button>
                <button type="button" class="chip" data-filter-type="Online" aria-pressed="false">Online</button>
                <button type="button" class="chip" data-filter-type="Hybrid" aria-pressed="false">Hybrid</button>
            </div>
        </div>
    <div class="card directory-list">
        <table class="table-modern" id="ruanganTable" role="table" aria-label="Daftar ruangan">
            <thead role="rowgroup">
                <tr role="row">
                    <th scope="col" role="columnheader">Nama ruangan</th>
                    <th scope="col" role="columnheader">Tipe</th>
                    <th scope="col" role="columnheader">Status</th>
                    <th scope="col" role="columnheader">Jadwal</th>
                    <?php if ($isAdmin): ?><th scope="col" role="columnheader">Aksi</th><?php endif; ?>
                </tr>
            </thead>
            <tbody role="rowgroup">
                <?php foreach ($ruangan as $r): ?>
                    <?php $isActive = bool_val($r['is_active'] ?? true); ?>
                    <tr role="row" data-type="<?= esc($r['tipe'], 'attr') ?>"
                        data-search="<?= esc(mb_strtolower($r['nama_ruangan']), 'attr') ?>">
                        <th scope="row" role="rowheader" class="ruangan-name"><?= esc($r['nama_ruangan']) ?></th>
                        <td role="cell"><?= esc($r['tipe']) ?></td>
                        <td role="cell">
                            <span class="badge-status <?= $isActive ? 'badge-approved' : 'badge-rejected' ?>">
                                <?= $isActive ? 'Aktif' : 'Nonaktif' ?>
                            </span>
                        </td>
                        <td role="cell">
                            <a href="<?= base_url('ruangan/' . $r['id'] . '/meetings') ?>" class="btn btn-secondary"
                               aria-label="Agenda <?= esc($r['nama_ruangan'], 'attr') ?>">Agenda</a>
                        </td>
                        <?php if ($isAdmin): ?>
                            <td role="cell">
                                <div class="row-actions">
                                    <a href="<?= base_url('ruangan/edit/' . $r['id']) ?>" class="btn btn-ghost" aria-label="Edit <?= esc($r['nama_ruangan'], 'attr') ?>">Edit</a>
                                    <button type="button" class="btn btn-ghost" data-directory-dialog="deleteRuangan" aria-haspopup="dialog"
                                            data-action="<?= base_url('ruangan/delete/' . $r['id']) ?>" data-remove="<?= esc($r['nama_ruangan'], 'attr') ?>"
                                            aria-label="Hapus <?= esc($r['nama_ruangan'], 'attr') ?>">Hapus</button>
                                </div>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <div id="ruanganNoMatches" class="empty-state" role="status"></div>
    </div>
    <?php endif; ?>

<?php if ($isAdmin): ?>
<dialog class="directory-dialog" id="addRuanganModal" aria-labelledby="addRuanganTitle" <?= $createError ? 'data-reopen' : '' ?>>
    <div class="modal-header">
        <h2 class="modal-title" id="addRuanganTitle">Tambah ruangan</h2>
        <button type="button" class="btn-close" data-directory-close aria-label="Tutup"></button>
    </div>
    <form action="<?= base_url('ruangan/create') ?>" method="post">
        <div class="modal-body">
            <?= csrf_field() ?>
            <?php if ($createError): ?><p role="alert"><?= esc($createError) ?></p><?php endif; ?>
            <div class="form-grid">
                <div class="field col-span-2">
                    <label class="field-label" for="add_nama_ruangan">Nama ruangan</label>
                    <?php $oldName = old('nama_ruangan', '', false); ?>
                    <input class="input" type="text" id="add_nama_ruangan" name="nama_ruangan" required
                           value="<?= esc(is_string($oldName) ? $oldName : '', 'attr') ?>"
                           placeholder="Masukkan nama ruangan" minlength="3" maxlength="100">
                </div>
                <div class="field">
                    <label class="field-label" for="add_tipe">Tipe</label>
                    <select class="input" id="add_tipe" name="tipe" required>
                        <?php $oldType = old('tipe', 'Offline'); ?>
                        <?php foreach (['Offline', 'Online', 'Hybrid'] as $type): ?>
                            <option <?= $oldType === $type ? 'selected' : '' ?>><?= $type ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label class="field-label" for="add_status">Status</label>
                    <select class="input" id="add_status" name="is_active" required>
                        <?php $oldActive = bool_val(old('is_active', true)); ?>
                        <option value="1" <?= $oldActive ? 'selected' : '' ?>>Aktif</option>
                        <option value="0" <?= $oldActive ? '' : 'selected' ?>>Nonaktif</option>
                    </select>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-directory-close>Batal</button>
            <button type="submit" class="btn btn-primary">Simpan</button>
        </div>
    </form>
</dialog>

<dialog class="directory-dialog" id="deleteRuangan" aria-labelledby="deleteTitle" aria-describedby="deleteDescription">
    <div class="modal-header">
        <h2 class="modal-title" id="deleteTitle">Hapus ruangan?</h2>
        <button type="button" class="btn-close" data-directory-close aria-label="Tutup"></button>
    </div>
    <form method="post">
        <?= csrf_field() ?>
        <div class="modal-body" id="deleteDescription">
            <strong data-record></strong>
            <p>Ruangan ini akan dihapus. Tindakan ini tidak dapat dibatalkan.</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-directory-close autofocus>Batal</button>
            <button type="submit" class="btn btn-primary remove-submit">Hapus</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<div class="toast-container">
    <?php if (session()->getFlashdata('success')): ?>
        <div class="toast-notification toast-success" id="flashToast" role="status">
            <i class="fas fa-circle-check" aria-hidden="true"></i>
            <span><?= esc(session()->getFlashdata('success')) ?></span>
            <button class="toast-close" type="button" aria-label="Tutup notifikasi"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
    <?php endif; ?>
    <?php if (!$createError && session()->getFlashdata('error')): ?>
        <div class="toast-notification toast-error" id="flashToast" role="alert">
            <i class="fas fa-circle-exclamation" aria-hidden="true"></i>
            <span><?= esc(session()->getFlashdata('error')) ?></span>
            <button class="toast-close" type="button" aria-label="Tutup notifikasi"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('js/directory.js') ?>" defer></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    var table = document.getElementById('ruanganTable');
    if (table) {
        var search = document.getElementById('searchRuangan');
        var rows = table.querySelectorAll('[data-search]');
        var typeButtons = document.querySelectorAll('[data-filter-type]');
        var noMatches = document.getElementById('ruanganNoMatches');
        var typeFilter = '';

        function applyFilters() {
            var query = search.value.trim().toLowerCase();
            var hasMatches = false;

            rows.forEach(function(row) {
                var matches = row.dataset.search.includes(query)
                    && (!typeFilter || row.dataset.type === typeFilter);
                row.hidden = !matches;
                hasMatches = hasMatches || matches;
            });

            noMatches.textContent = hasMatches ? '' : 'Tidak ada ruangan yang cocok. Coba kata kunci atau tipe lain.';
        }

        search.addEventListener('input', applyFilters);
        typeButtons.forEach(function(btn) {
            btn.addEventListener('click', function() {
                typeButtons.forEach(function(button) {
                    var active = button === btn;
                    button.classList.toggle('is-active', active);
                    button.setAttribute('aria-pressed', String(active));
                });
                typeFilter = btn.dataset.filterType;
                applyFilters();
            });
        });
    }

    var toast = document.getElementById('flashToast');
    if (toast) {
        var c = toast.querySelector('.toast-close');
        if (c) c.addEventListener('click', function() { window.dismissToast(toast); });
        window.attachToastTimer(toast, 4000);
    }
});
</script>
<?= $this->endSection() ?>
