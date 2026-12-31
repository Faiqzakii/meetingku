<?= $this->extend('layout') ?>

<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('css/directory.css') ?>">
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php
    $columnCount = $isAdmin ? 4 : 3;
    $createErrors = session()->getFlashdata('errors');
?>

<div class="page-header">
    <div>
        <h1 class="page-title" id="pegawaiTableTitle">Pegawai</h1>
        <p class="page-subtitle"><?= $isAdmin ? 'Kelola akun dan hak akses pegawai.' : 'Cari nama, NIP, atau username pegawai.' ?></p>
    </div>
    <?php if ($isAdmin): ?>
        <div class="page-actions">
            <button type="button" class="btn btn-secondary" data-directory-dialog="importModal" aria-haspopup="dialog">
                <i class="fas fa-file-excel" aria-hidden="true"></i> Impor Excel
            </button>
            <button type="button" class="btn btn-primary" data-directory-dialog="addPegawaiModal" aria-haspopup="dialog">
                <i class="fas fa-plus" aria-hidden="true"></i> Tambah pegawai
            </button>
        </div>
    <?php endif; ?>
</div>

    <div class="directory-filters">
        <div class="field">
            <label class="visually-hidden" for="searchPegawai">Cari pegawai</label>
            <input type="search" id="searchPegawai" class="input" placeholder="Cari nama, NIP, atau username..." enterkeyhint="search">
        </div>
        <span role="status" class="field-help tabular-nums">
            <span id="rowCount" style="display:inline-block;min-width:3ch;text-align:right;"><?= esc(number_format(count($pegawai), 0, ',', '.')) ?></span> dari <?= esc(number_format(count($pegawai), 0, ',', '.')) ?> pegawai
        </span>
    </div>
<div class="card directory-list">
        <table class="table-modern" id="pegawaiTable" aria-labelledby="pegawaiTableTitle">
            <thead>
                <tr>
                    <th scope="col">Nama lengkap</th>
                    <th scope="col">NIP</th>
                    <th scope="col">Peran</th>
                    <?php if ($isAdmin): ?><th scope="col">Aksi</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($pegawai)): ?>
                    <tr>
                        <td colspan="<?= $columnCount ?>">
                            <div class="empty-state">
                                <div class="empty-state-icon"><i class="fas fa-user-plus" aria-hidden="true"></i></div>
                                <p class="empty-state-title">Belum ada data pegawai</p>
                                <?php if ($isAdmin): ?><p class="empty-state-desc">Tambahkan pegawai pertama atau impor dari Excel.</p><?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($pegawai as $p): ?>
                        <tr data-search="<?= esc(mb_strtolower(($p['nama'] ?? '') . ' ' . ($p['nip'] ?? '') . ' ' . ($p['username'] ?? '')), 'attr') ?>">
                            <th scope="row"><?= esc($p['nama']) ?></th>
                            <td class="tabular-nums"><?= esc($p['nip']) ?></td>
                            <td><?= bool_val($p['is_admin'] ?? false) ? 'Admin' : 'User' ?></td>
                            <?php if ($isAdmin && $emergencyId === (int) $p['id']): ?>
                                <td><a href="<?= site_url('admin/sso') ?>">Admin darurat</a></td>
                            <?php elseif ($isAdmin): ?>
                                <td>
                                    <div class="row-actions">
                                        <a href="<?= base_url('pegawai/edit/' . $p['id']) ?>" class="btn btn-ghost" aria-label="Edit <?= esc($p['nama'], 'attr') ?>">Edit</a>
                                        <button type="button" class="btn btn-ghost" data-directory-dialog="deletePegawai" aria-haspopup="dialog"
                                                data-action="<?= base_url('pegawai/delete/' . $p['id']) ?>" data-remove="<?= esc($p['nama'], 'attr') ?>"
                                                aria-label="Hapus <?= esc($p['nama'], 'attr') ?>">Hapus</button>
                                    </div>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    <tr id="pegawaiNoMatches" hidden>
                        <td colspan="<?= $columnCount ?>">
                            <div class="empty-state">
                                <div class="empty-state-icon"><i class="fas fa-search" aria-hidden="true"></i></div>
                                <p class="empty-state-title">Tidak ada pegawai yang cocok</p>
                                <p class="empty-state-desc">Coba kata kunci lain atau kosongkan pencarian.</p>
                            </div>
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
</div>

<?php if ($isAdmin): ?>
<dialog class="directory-dialog" id="addPegawaiModal" aria-labelledby="addPegawaiTitle" <?= $createErrors ? 'data-reopen' : '' ?>>
    <div class="modal-header">
        <h2 class="modal-title" id="addPegawaiTitle">Tambah pegawai</h2>
        <button type="button" class="btn-close" data-directory-close aria-label="Tutup"></button>
    </div>
    <form action="<?= base_url('pegawai/create') ?>" method="post">
        <div class="modal-body">
            <?= csrf_field() ?>
            <?php if ($createErrors): ?>
                <ul role="alert">
                    <?php foreach ($createErrors as $error): ?><li><?= esc($error) ?></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <div class="form-grid">
                <div class="field col-span-2">
                    <label class="field-label" for="add_nama">Nama lengkap</label>
                    <input class="input" type="text" id="add_nama" name="nama" placeholder="Nama sesuai identitas" required
                           minlength="3" maxlength="100">
                </div>
                <div class="field">
                    <label class="field-label" for="add_nip">NIP</label>
                    <input class="input" type="text" id="add_nip" name="nip" placeholder="18 digit" required
                           minlength="18" maxlength="18" inputmode="numeric" pattern="\d{18}" title="NIP harus terdiri dari 18 digit angka.">
                </div>
                <div class="field">
                    <label class="field-label" for="add_no_hp">Nomor telepon</label>
                    <input class="input" type="tel" id="add_no_hp" name="no_hp" placeholder="08…" maxlength="20"
                           pattern="[0-9+\-\s]{8,20}" title="Masukkan 8–20 karakter berupa angka, +, tanda hubung, atau spasi.">
                </div>
                <div class="field">
                    <label class="field-label" for="add_username">Username</label>
                    <input class="input" type="text" id="add_username" name="username" placeholder="Nama pengguna" required
                           minlength="3" maxlength="25" autocapitalize="none" autocorrect="off">
                </div>
                <div class="field">
                    <label class="field-label" for="add_role">Peran</label>
                    <select class="input" id="add_role" name="is_admin" required>
                        <option value="0">User</option>
                        <option value="1">Admin</option>
                    </select>
                </div>
                <div class="field col-span-2">
                    <label class="field-label" for="add_password">Kata sandi</label>
                    <div class="directory-password">
                        <input class="input" type="password" id="add_password" name="password" autocomplete="new-password"
                               placeholder="Masukkan kata sandi" required minlength="3" maxlength="100">
                        <button type="button" class="btn btn-ghost" aria-label="Tampilkan kata sandi" aria-pressed="false" aria-controls="add_password">
                            <i class="fas fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-directory-close>Batal</button>
            <button type="submit" class="btn btn-primary">Simpan</button>
        </div>
    </form>
</dialog>

<dialog class="directory-dialog" id="importModal" aria-labelledby="importTitle">
    <div class="modal-header">
        <h2 class="modal-title" id="importTitle">Impor data pegawai</h2>
        <button type="button" class="btn-close" data-directory-close aria-label="Tutup"></button>
    </div>
    <form action="<?= base_url('pegawai/import') ?>" method="post" enctype="multipart/form-data">
        <div class="modal-body">
            <?= csrf_field() ?>
            <p>Gunakan lembar pertama, kolom A sampai F. Isi NIP dan nomor HP sebagai teks, tanpa rumus.</p>
            <a href="<?= base_url('pegawai/downloadTemplate') ?>">Unduh templat Excel</a>
            <div class="file-picker">
                <i class="fas fa-upload" aria-hidden="true"></i>
                <label for="excelFile" class="field-label">Pilih berkas Excel (.xlsx)</label>
                <input type="file" id="excelFile" name="excel_file" accept=".xlsx" aria-describedby="excelHelp" required>
                <p id="excelHelp" class="field-help">Maksimal 250 baris data dan 2 MiB</p>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-directory-close>Batal</button>
            <button type="submit" class="btn btn-primary">Impor</button>
        </div>
    </form>
</dialog>

<dialog class="directory-dialog" id="deletePegawai" aria-labelledby="deleteTitle" aria-describedby="deleteDescription">
    <div class="modal-header">
        <h2 class="modal-title" id="deleteTitle">Hapus pegawai?</h2>
        <button type="button" class="btn-close" data-directory-close aria-label="Tutup"></button>
    </div>
    <form method="post">
        <?= csrf_field() ?>
        <div class="modal-body" id="deleteDescription">
            <strong data-record></strong>
            <p>Data pegawai ini akan dihapus. Tindakan ini tidak dapat dibatalkan.</p>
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
    <?php if (session()->getFlashdata('error')): ?>
        <div class="toast-notification toast-error" id="flashToast" role="alert">
            <i class="fas fa-circle-exclamation" aria-hidden="true"></i>
            <span><?= esc(session()->getFlashdata('error')) ?></span>
            <button class="toast-close" type="button" aria-label="Tutup notifikasi"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
    <?php endif; ?>
    <?php if ($warning = session()->getFlashdata('warning')): ?>
        <div class="toast-notification toast-warning toast-report" id="flashToast" role="status" data-persistent>
            <i class="fas fa-circle-exclamation" aria-hidden="true"></i>
            <span><?= nl2br(esc($warning)) ?></span>
            <button class="toast-close" type="button" aria-label="Tutup notifikasi"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('js/directory.js') ?>" defer></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const togglePassword = document.querySelector('.directory-password button');
    togglePassword?.addEventListener('click', function() {
        const password = document.getElementById('add_password');
        const show = password.type === 'password';
        password.type = show ? 'text' : 'password';
        togglePassword.setAttribute('aria-pressed', String(show));
        togglePassword.querySelector('i').className = show ? 'fas fa-eye-slash' : 'fas fa-eye';
    });

    var search = document.getElementById('searchPegawai');
    var rows = document.querySelectorAll('#pegawaiTable tbody tr[data-search]');
    var noMatches = document.getElementById('pegawaiNoMatches');
    var rowCount = document.getElementById('rowCount');
    if (search && noMatches) {
        search.addEventListener('input', function() {
            var q = (search.value || '').trim().toLowerCase();
            var visible = 0;
            rows.forEach(function(tr) {
                var key = tr.getAttribute('data-search') || '';
                var match = !q || key.indexOf(q) !== -1;
                tr.hidden = !match;
                if (match) visible++;
            });
            if (rowCount) rowCount.textContent = new Intl.NumberFormat('id-ID').format(visible);
            noMatches.hidden = visible !== 0;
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
