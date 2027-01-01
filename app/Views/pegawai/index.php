<?= $this->extend('layout') ?>

<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('css/directory.css') ?>">
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php
    $columnCount = $isAdmin ? 5 : 3;
    $createErrors = session()->getFlashdata('errors');
    $total = number_format(count($pegawai), 0, ',', '.');
    if ($isAdmin) {
        $settingsUrl = site_url('admin/sso');
        $filters = [
            'all' => 'Semua',
            'active' => 'Aktif',
            'inactive' => 'Nonaktif',
            'conflict' => 'Konflik',
            'local' => 'Akun lokal',
        ];
    }
?>
<div class="page-header">
    <div>
        <h1 class="page-title" id="pegawaiTableTitle"><?= esc($pageTitle) ?></h1>
        <p class="page-subtitle"><?= $isAdmin ? 'Kelola peran dan akses MeetingKu berdasarkan status pegawai di Menara.' : 'Cari pegawai berdasarkan nama atau NIP.' ?></p>
    </div>
    <?php if ($isAdmin): ?>
        <div class="page-actions">
            <a class="btn btn-secondary" href="<?= site_url('meeting/all?handover=1') ?>">Rapat perlu dialihkan</a>
            <button type="button" class="btn <?= $manual ? 'btn-secondary' : 'btn-primary' ?>" data-directory-dialog="menaraDialog" aria-haspopup="dialog">
                Tambah dari Menara
            </button>
            <?php if ($manual): ?>
                <button type="button" class="btn btn-secondary" data-directory-dialog="importModal" aria-haspopup="dialog">
                    <i class="fas fa-file-excel" aria-hidden="true"></i> Impor Excel
                </button>
                <button type="button" class="btn btn-primary" data-directory-dialog="addPegawaiModal" aria-haspopup="dialog">
                    <i class="fas fa-plus" aria-hidden="true"></i> Tambah pegawai
                </button>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<?php if ($isAdmin): ?>
    <section class="card directory-sync" aria-labelledby="syncTitle">
        <div class="card-section">
            <div>
                <h2 id="syncTitle">Sinkronisasi Menara</h2>
                <p>Terakhir berhasil: <strong><?= esc($sync['lastSync'] ?? 'belum pernah') ?></strong></p>
                <?php if ($sync['requestedAt']): ?>
                    <p role="status">Menunggu penjadwal sejak <?= esc($sync['requestedAt']) ?>.</p>
                <?php endif; ?>
                <?php if ($sync['warning']): ?>
                    <p class="directory-warning" role="alert"><?= esc($sync['warning']) ?></p>
                <?php endif; ?>
            </div>
            <form method="post" action="<?= $settingsUrl ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="return_to" value="pegawai">
                <button type="submit" class="btn btn-secondary" name="action" value="request_sync" <?= $sync['requestedAt'] ? 'disabled' : '' ?>>
                    Minta sinkronisasi
                </button>
            </form>
        </div>
        <div class="directory-sync-links">
            <a href="<?= $settingsUrl ?>#konflik">Konflik identitas</a>
            <a href="<?= $settingsUrl ?>#otomatisasi">Simulasi dan riwayat</a>
            <a href="<?= $settingsUrl ?>#akses">Tautan akun</a>
        </div>
    </section>
<?php endif; ?>

<div class="directory-filters employee-filters" role="search" aria-label="Cari pegawai">
    <div class="field">
        <label class="field-label" for="searchPegawai"><?= $isAdmin ? 'Nama, NIP, atau username' : 'Nama atau NIP' ?></label>
        <input type="search" id="searchPegawai" class="input" placeholder="Cari pegawai" enterkeyhint="search" aria-controls="pegawaiTable">
    </div>
    <?php if ($isAdmin): ?>
        <div class="chip-row" role="group" aria-label="Filter akses dan sumber akun">
            <?php foreach ($filters as $key => $label): ?>
                <button type="button" class="chip<?= $key === 'all' ? ' is-active' : '' ?>" data-directory-filter="<?= $key ?>"
                        aria-pressed="<?= $key === 'all' ? 'true' : 'false' ?>" aria-controls="pegawaiTable">
                    <?= esc($label) ?>
                </button>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <span role="status" class="field-help tabular-nums">
        <span id="rowCount"><?= esc($total) ?></span> dari <?= esc($total) ?> pegawai
    </span>
</div>

<div class="card directory-list">
    <table class="table-modern" id="pegawaiTable" aria-labelledby="pegawaiTableTitle">
        <thead>
            <tr>
                <th scope="col"><?= $isAdmin ? 'Pengguna' : 'Nama lengkap' ?></th>
                <?php if ($isAdmin): ?>
                    <th scope="col">Sumber dan status</th>
                    <th scope="col">Akses MeetingKu</th>
                <?php else: ?>
                    <th scope="col">NIP</th>
                <?php endif; ?>
                <th scope="col">Peran MeetingKu</th>
                <?php if ($isAdmin): ?><th scope="col">Aksi</th><?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($pegawai)): ?>
                <tr>
                    <td colspan="<?= $columnCount ?>">
                        <div class="empty-state">
                            <p class="empty-state-title">Belum ada pegawai yang dapat ditampilkan</p>
                            <?php if ($manual): ?>
                                <p class="empty-state-desc">Tambahkan pegawai pertama atau impor dari Excel.</p>
                            <?php elseif ($isAdmin): ?>
                                <p class="empty-state-desc">Periksa riwayat sinkronisasi dan konflik identitas di Pengaturan SSO.</p>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($pegawai as $p): ?>
                    <?php
                        $search = $p['nama'] . ' ' . $p['nip'];
                        $role = bool_val($p['is_admin']) ? 'Admin' : 'Pegawai';
                        if ($isAdmin) {
                            $id = (int) $p['id'];
                            $emergency = $id === $emergencyId;
                            $linked = $p['menara_id'] !== null;
                            $blocked = !bool_val($p['is_active']);
                            $active = $p['effective'];
                            $ssoOnly = bool_val($p['sso_only']);
                            $search .= ' ' . $p['username'];
                            $tags = $active ? 'active' : 'inactive';
                            if (!$linked) {
                                $tags .= ' local';
                            }
                            if ($p['conflict']) {
                                $tags .= ' conflict';
                            }
                            $status = match (true) {
                                !$linked => null,
                                $p['matched_id'] !== $p['menara_id'] => 'Tidak ditemukan',
                                bool_val($p['deleted']) => 'Terhapus',
                                default => $p['status'] ?: 'Status tidak diketahui',
                            };
                        }
                    ?>
                    <tr data-search="<?= esc(mb_strtolower($search), 'attr') ?>"<?= $isAdmin ? ' data-status="' . $tags . '"' : '' ?>>
                        <th scope="row">
                            <?= esc($p['nama']) ?>
                            <?php if ($isAdmin): ?>
                                <span class="account-detail">NIP <?= esc($p['nip']) ?></span>
                                <span class="account-detail"><?= esc($p['username']) ?></span>
                            <?php endif; ?>
                        </th>
                        <?php if ($isAdmin): ?>
                            <td>
                                <?php if ($linked): ?>
                                    Menara
                                    <span class="account-detail"><?= esc($status) ?></span>
                                <?php else: ?>
                                    Lokal
                                <?php endif; ?>
                                <?php if ($p['conflict']): ?>
                                    <a class="directory-inline-link" href="<?= $settingsUrl ?>#konflik">Konflik identitas</a>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge-status <?= $active ? 'badge-approved' : 'badge-rejected' ?>">
                                    <?= $active ? 'Aktif' : 'Nonaktif' ?>
                                </span>
                                <?php if ($blocked): ?>
                                    <span class="account-detail">Diblokir manual</span>
                                <?php endif; ?>
                                <?php if ($emergency): ?>
                                    <span class="account-detail">Login darurat</span>
                                <?php elseif (!$linked && $ssoEnabled): ?>
                                    <span class="account-detail">Belum tertaut saat SSO aktif</span>
                                <?php elseif ($ssoOnly && !$ssoEnabled): ?>
                                    <span class="account-detail">Khusus SSO, tetapi SSO nonaktif</span>
                                <?php elseif (!$active && !$blocked && $linked): ?>
                                    <span class="account-detail">Status Menara tidak mengizinkan akses</span>
                                <?php endif; ?>
                            </td>
                        <?php else: ?>
                            <td class="tabular-nums"><?= esc($p['nip']) ?></td>
                        <?php endif; ?>
                        <td>
                            <?= $role ?>
                            <?php if ($isAdmin && bool_val($p['admin_suspended'])): ?>
                                <span class="account-detail">Hak admin ditangguhkan. Perlu konfirmasi ulang.</span>
                            <?php endif; ?>
                        </td>
                        <?php if ($isAdmin): ?>
                            <td>
                                <div class="row-actions">
                                    <?php if ($emergency): ?>
                                        <a class="btn btn-ghost" href="<?= $settingsUrl ?>#akses">Admin darurat</a>
                                    <?php else: ?>
                                        <a class="btn btn-ghost" href="<?= base_url('pegawai/edit/' . $id) ?>" aria-label="Edit <?= esc($p['nama'], 'attr') ?>">Edit</a>
                                        <?php if ($id !== $actorId): ?>
                                            <?php $action = $blocked ? 'Buka blokir' : 'Blokir'; ?>
                                            <form method="post" action="<?= $settingsUrl ?>">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="pegawai_id" value="<?= $id ?>">
                                                <input type="hidden" name="return_to" value="pegawai">
                                                <button type="submit" name="action" class="btn btn-ghost" value="<?= $blocked ? 'activate' : 'deactivate' ?>"
                                                        aria-label="<?= $action ?> <?= esc($p['nama'], 'attr') ?>"><?= $action ?></button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($manual && !$linked && !$ssoOnly): ?>
                                            <button type="button" class="btn btn-ghost" data-directory-dialog="deletePegawai" aria-haspopup="dialog"
                                                    data-action="<?= base_url('pegawai/delete/' . $id) ?>" data-remove="<?= esc($p['nama'], 'attr') ?>"
                                                    aria-label="Hapus <?= esc($p['nama'], 'attr') ?>">Hapus</button>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                <tr id="pegawaiNoMatches" hidden>
                    <td colspan="<?= $columnCount ?>">
                        <div class="empty-state">
                            <p class="empty-state-title">Tidak ada pegawai yang cocok</p>
                            <p class="empty-state-desc"><?= $isAdmin ? 'Ubah filter atau kosongkan pencarian.' : 'Coba nama atau NIP lain.' ?></p>
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<?php if ($isAdmin): ?>
<dialog class="directory-dialog" id="menaraDialog" aria-labelledby="menaraTitle" <?= isset($menaraSearch) ? 'data-reopen' : '' ?>>
    <div class="modal-header">
        <h2 class="modal-title" id="menaraTitle">Tambah dari Menara</h2>
        <button type="button" class="btn-close" data-directory-close aria-label="Tutup"></button>
    </div>
    <div class="modal-body menara-search">
        <p>Pencarian memakai salinan terakhir Menara. Sinkronisasi tidak menambah pengguna.</p>
        <form method="post" action="<?= site_url('pegawai') ?>">
            <?= csrf_field() ?>
            <div class="field">
                <label class="field-label" for="menaraQuery">Nama atau NIP (3–100 karakter)</label>
                <input type="text" class="input" name="q" id="menaraQuery" value="<?= esc($menaraSearch['query'] ?? '', 'attr') ?>"
                       autocomplete="off" enterkeyhint="search" required minlength="3" maxlength="100" autofocus>
            </div>
            <button type="submit" class="btn btn-primary">Cari</button>
        </form>
        <?php if (isset($menaraSearch)): ?>
        <div id="menaraResults">
            <?php if ($menaraSearch['warning']): ?>
                <p class="directory-warning" role="alert"><?= esc($menaraSearch['warning']) ?></p>
            <?php endif; ?>
            <?php if ($menaraSearch['error']): ?>
                <p class="directory-error" role="alert"><?= esc($menaraSearch['error']) ?></p>
            <?php elseif (!$menaraSearch['rows']): ?>
                <p role="status">Tidak ada hasil. Coba nama atau NIP lain.</p>
            <?php else: ?>
                <p role="status"><?= $menaraSearch['more'] ? 'Hanya 20 hasil pertama. Perinci nama atau NIP untuk mempersempit pencarian.' : count($menaraSearch['rows']) . ' hasil' ?></p>
                <ul aria-label="Hasil pencarian Menara">
                    <?php foreach ($menaraSearch['rows'] as $row): ?>
                        <?php
                            $name = $row['nama'] ?: 'Nama tidak tersedia';
                            $nip = $row['nip'] ? '••••' . mb_substr($row['nip'], -4) : 'tidak tersedia';
                            $link = $row['action'] === 'link_menara';
                        ?>
                        <li>
                            <strong><?= esc($name) ?></strong>
                            <p>NIP <?= esc($nip) ?> · Unit <?= esc($row['unit_code'] ?? 'tidak diketahui') ?></p>
                            <p>Status: <?= esc($row['status'] ?: 'Tidak diketahui') ?><?= bool_val($row['deleted']) ? ' · Terhapus' : '' ?></p>
                            <?php if (!$row['action'] && $row['reason'] !== $menaraSearch['warning']): ?>
                                <p class="directory-warning"><?= esc($row['reason']) ?></p>
                            <?php elseif ($row['action']): ?>
                                <details name="menaraSelection">
                                    <summary><?= $link ? 'Pilih untuk menautkan' : 'Pilih untuk menambah' ?> <span class="visually-hidden"><?= esc($name) ?>, NIP <?= esc($nip) ?></span></summary>
                                    <p>Periksa identitas Menara: <strong><?= esc($name) ?></strong>, NIP <?= esc($nip) ?>, unit <?= esc($row['unit_code'] ?? 'tidak diketahui') ?>, ID <?= esc($row['menara_id']) ?>.</p>
                                    <?php if ($link): ?>
                                        <?php $local = $row['local']; ?>
                                        <p>Akun MeetingKu: <strong><?= esc($local['nama']) ?> (<?= esc($local['username']) ?>)</strong> · <?= bool_val($local['is_admin']) ? 'Admin' : 'Pegawai' ?><?= bool_val($local['admin_suspended']) ? ' (hak admin ditangguhkan)' : '' ?>.</p>
                                        <p>Peran akun tetap. Status Menara juga akan menentukan akses saat login lokal.</p>
                                    <?php else: ?>
                                        <p>Akun baru berperan sebagai Pegawai dan hanya bisa masuk saat SSO aktif.</p>
                                    <?php endif; ?>
                                    <form method="post" action="<?= $settingsUrl ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="<?= esc($row['action'], 'attr') ?>">
                                        <input type="hidden" name="menara_id" value="<?= esc($row['menara_id'], 'attr') ?>">
                                        <input type="hidden" name="revision" value="<?= esc($row['revision'], 'attr') ?>">
                                        <?php if ($link): ?>
                                            <input type="hidden" name="pegawai_id" value="<?= (int) $local['id'] ?>">
                                        <?php endif; ?>
                                        <input type="hidden" name="return_to" value="pegawai">
                                        <button type="button" class="btn btn-secondary" data-directory-cancel>Batal</button>
                                        <button type="submit" class="btn btn-primary"><?= $link ? 'Tautkan akun' : 'Tambah pegawai' ?></button>
                                    </form>
                                </details>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <p>Data belum sesuai? Tutup dialog dan pilih <strong>Minta sinkronisasi</strong>.</p>
        <div class="directory-sync-links">
            <a href="<?= $settingsUrl ?>#konflik">Periksa konflik identitas</a>
            <a href="<?= $settingsUrl ?>#akses">Kelola tautan atau ganti ID Menara</a>
        </div>
    </div>
</dialog>
<?php endif; ?>

<?php if ($manual): ?>
<dialog class="directory-dialog" id="addPegawaiModal" aria-labelledby="addPegawaiTitle" <?= $createErrors && !isset($menaraSearch) ? 'data-reopen' : '' ?>>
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
                    <label class="field-label" for="add_role">Peran MeetingKu</label>
                    <select class="input" id="add_role" name="is_admin" required>
                        <option value="0">Pegawai</option>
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

    const search = document.getElementById('searchPegawai');
    const rows = document.querySelectorAll('#pegawaiTable tbody tr[data-search]');
    const noMatches = document.getElementById('pegawaiNoMatches');
    const count = document.getElementById('rowCount');
    const buttons = document.querySelectorAll('[data-directory-filter]');
    const numbers = new Intl.NumberFormat('id-ID');
    let active = 'all';

    function filter() {
        const query = search.value.trim().toLowerCase();
        let visible = 0;
        rows.forEach(row => {
            const matches = row.dataset.search.includes(query)
                && (active === 'all' || row.dataset.status.split(' ').includes(active));
            row.hidden = !matches;
            if (matches) visible++;
        });
        count.textContent = numbers.format(visible);
        if (noMatches) noMatches.hidden = visible !== 0;
    }

    search.addEventListener('input', filter);
    buttons.forEach(button => button.addEventListener('click', () => {
        active = button.dataset.directoryFilter;
        buttons.forEach(other => {
            other.classList.toggle('is-active', other === button);
            other.setAttribute('aria-pressed', String(other === button));
        });
        filter();
    }));
    if (search.value) filter();

    var toast = document.getElementById('flashToast');
    if (toast) {
        var c = toast.querySelector('.toast-close');
        if (c) c.addEventListener('click', function() { window.dismissToast(toast); });
        window.attachToastTimer(toast, 4000);
    }
});
</script>
<?= $this->endSection() ?>
