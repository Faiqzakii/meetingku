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
            <a href="<?= $settingsUrl ?>#unit6500">Otomatisasi unit 6500</a>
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
                                    <?php if (\App\Libraries\AccountAccess::unitManaged($p)): ?>
                                        <span class="account-detail"><?= $p['menara_origin'] === 'unit_link' ? 'Ditautkan' : 'Dibuat' ?> otomatis · Unit 6500</span>
                                    <?php else: ?>
                                        <span class="account-detail">Tautan lama atau manual</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    Lokal
                                    <?php if ($p['menara_origin'] === 'unlinked'): ?>
                                        <span class="account-detail">Tautan dilepas manual</span>
                                    <?php endif; ?>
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
                                <?php elseif (!\App\Libraries\AccountAccess::unitAllowed($p)): ?>
                                    <span class="account-detail">Akses ditangguhkan: <?= match (true) {
                                        $p['unit_code'] === '6500' && bool_val($p['unit_suspended']) => 'menunggu sinkronisasi selesai dengan sukses',
                                        trim((string) $p['unit_code']) === '' => 'unit tidak diketahui',
                                        default => 'kode unit tidak persis 6500',
                                    } ?></span>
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
<dialog class="directory-dialog menara-opt-c" id="menaraDialog" aria-labelledby="menaraTitle" <?= isset($menaraSearch) ? 'data-reopen' : '' ?>>
    <div class="modal-header">
        <h2 class="modal-title" id="menaraTitle">Tambah dari Menara</h2>
        <button type="button" class="btn-close" data-directory-close aria-label="Tutup"></button>
    </div>
    <div class="search-bar-wrap">
        <form method="post" action="<?= site_url('pegawai') ?>" class="search-row">
            <?= csrf_field() ?>
            <div class="field">
                <label class="field-label" for="menaraQuery">Cari nama atau NIP</label>
                <input type="search" class="input" name="q" id="menaraQuery" value="<?= esc($menaraSearch['query'] ?? '', 'attr') ?>"
                       placeholder="Ketik minimal 3 karakter" autocomplete="off" enterkeyhint="search" required minlength="3" maxlength="100" autofocus>
            </div>
            <button type="submit" class="btn btn-secondary">Cari</button>
            <?php if (isset($menaraSearch) && !$menaraSearch['error'] && $menaraSearch['rows']): ?>
                <span class="search-count" role="status">
                    <?= $menaraSearch['more'] ? '20+ hasil' : count($menaraSearch['rows']) . ' hasil' ?>
                </span>
            <?php endif; ?>
        </form>
        <?php if (isset($menaraSearch) && $menaraSearch['warning']): ?>
            <p class="directory-warning menara-alert" role="alert"><?= esc($menaraSearch['warning']) ?></p>
        <?php endif; ?>
        <?php if (isset($menaraSearch) && $menaraSearch['error']): ?>
            <p class="directory-error menara-alert" role="alert"><?= esc($menaraSearch['error']) ?></p>
        <?php endif; ?>
    </div>
    <div id="menaraResults">
        <?php if (!isset($menaraSearch)): ?>
            <div class="menara-empty">
                <p>Masukkan nama atau NIP (3–100 karakter) untuk mencari pegawai pada salinan terakhir Menara.</p>
            </div>
        <?php elseif (!$menaraSearch['error'] && !$menaraSearch['rows']): ?>
            <div class="menara-empty" role="status">
                <p>Tidak ada hasil yang cocok. Coba nama atau NIP lain.</p>
            </div>
        <?php elseif (!$menaraSearch['error']): ?>
            <?php
                $selectedIndex = 0;
                foreach ($menaraSearch['rows'] as $i => $candidate) {
                    if (!empty($candidate['action'])) {
                        $selectedIndex = $i;
                        break;
                    }
                }
            ?>
            <div class="split-grid">
                <div class="master-list" role="listbox" aria-label="Hasil pencarian Menara">
                    <?php foreach ($menaraSearch['rows'] as $i => $row): ?>
                        <?php
                            $name = $row['nama'] ?: 'Nama tidak tersedia';
                            $nip = $row['nip'] ? '••••' . mb_substr($row['nip'], -4) : 'tidak tersedia';
                            $statusText = $row['status'] ?: 'Tidak diketahui';
                            $pillClass = match (strtoupper((string) $row['status'])) {
                                'AKTIF' => 'pill-active',
                                'CUTI' => 'pill-cuti',
                                default => 'pill-muted',
                            };
                            if (bool_val($row['deleted'])) {
                                $pillClass = 'pill-danger';
                            }
                            $link = $row['action'] === 'link_menara';
                            $isSelected = $i === $selectedIndex;
                        ?>
                        <button type="button"
                                class="master-item<?= $isSelected ? ' is-selected' : '' ?><?= !$row['action'] ? ' is-muted' : '' ?>"
                                role="option"
                                aria-selected="<?= $isSelected ? 'true' : 'false' ?>"
                                data-menara-select="<?= $i ?>">
                            <div class="master-item-top">
                                <span class="master-name"><?= esc($name) ?></span>
                                <span class="pill-mini <?= $pillClass ?>"><?= esc($statusText) ?></span>
                            </div>
                            <div class="master-sub">
                                <span>NIP <?= esc($nip) ?> · Unit <?= esc($row['unit_code'] ?? '–') ?></span>
                                <?php if (!$row['action']): ?>
                                    <span class="action-tag is-muted">Tidak tersedia</span>
                                <?php else: ?>
                                    <span class="action-tag"><?= $link ? 'Tautkan →' : 'Tambah →' ?></span>
                                <?php endif; ?>
                            </div>
                        </button>
                    <?php endforeach; ?>
                </div>
                <div class="detail-pane">
                    <?php foreach ($menaraSearch['rows'] as $i => $row): ?>
                        <?php
                            $name = $row['nama'] ?: 'Nama tidak tersedia';
                            $nip = $row['nip'] ? '••••' . mb_substr($row['nip'], -4) : 'tidak tersedia';
                            $statusText = $row['status'] ?: 'Tidak diketahui';
                            $pillClass = match (strtoupper((string) $row['status'])) {
                                'AKTIF' => 'pill-active',
                                'CUTI' => 'pill-cuti',
                                default => 'pill-muted',
                            };
                            if (bool_val($row['deleted'])) {
                                $pillClass = 'pill-danger';
                            }
                            $link = $row['action'] === 'link_menara';
                            $isSelected = $i === $selectedIndex;
                        ?>
                        <div class="detail-pane-panel" data-menara-panel="<?= $i ?>"<?= $isSelected ? '' : ' hidden' ?>>
                            <div>
                                <div class="detail-header">
                                    <h3 class="detail-name"><?= esc($name) ?></h3>
                                    <span class="pill-mini <?= $pillClass ?>"><?= esc($statusText) ?><?= bool_val($row['deleted']) ? ' · Terhapus' : '' ?></span>
                                </div>
                                <dl class="detail-dl">
                                    <div><dt>NIP</dt><dd><?= esc($nip) ?></dd></div>
                                    <div><dt>Unit Kerja</dt><dd><?= esc($row['unit_code'] ?? 'Tidak diketahui') ?></dd></div>
                                    <div><dt>ID Menara</dt><dd><?= esc($row['menara_id']) ?></dd></div>
                                    <div>
                                        <dt>Akun MeetingKu</dt>
                                        <dd>
                                            <?php if ($link): ?>
                                                <?= esc($row['local']['username']) ?> (<?= bool_val($row['local']['is_admin']) ? 'Admin' : 'Pegawai' ?>)
                                            <?php else: ?>
                                                Belum terdaftar
                                            <?php endif; ?>
                                        </dd>
                                    </div>
                                </dl>
                            </div>
                            <?php if (!$row['action']): ?>
                                <div class="detail-boundary is-warning">
                                    <strong>Tidak dapat ditambahkan</strong>
                                    <span><?= esc($row['reason'] ?: 'Pegawai ini tidak memenuhi syarat untuk ditambahkan atau ditautkan.') ?></span>
                                </div>
                            <?php elseif ($link): ?>
                                <?php $local = $row['local']; ?>
                                <div class="detail-boundary">
                                    <strong>Tautkan ke akun lokal</strong>
                                    <span>Akun <strong><?= esc($local['nama']) ?></strong> (<?= esc($local['username']) ?>) akan mempertahankan peran <?= bool_val($local['is_admin']) ? 'Admin' : 'Pegawai' ?><?= bool_val($local['admin_suspended']) ? ' (hak admin ditangguhkan)' : '' ?>. Status Menara juga menentukan akses login lokal.</span>
                                </div>
                                <form method="post" action="<?= $settingsUrl ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="<?= esc($row['action'], 'attr') ?>">
                                    <input type="hidden" name="menara_id" value="<?= esc($row['menara_id'], 'attr') ?>">
                                    <input type="hidden" name="revision" value="<?= esc($row['revision'], 'attr') ?>">
                                    <input type="hidden" name="pegawai_id" value="<?= (int) $local['id'] ?>">
                                    <input type="hidden" name="return_to" value="pegawai">
                                    <button type="submit" class="btn btn-primary detail-cta">Tautkan akun</button>
                                </form>
                            <?php else: ?>
                                <div class="detail-boundary">
                                    <strong>Peran Pegawai via SSO</strong>
                                    <span>Akun baru otomatis berperan Pegawai dan hanya dapat masuk saat SSO aktif.</span>
                                </div>
                                <form method="post" action="<?= $settingsUrl ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="<?= esc($row['action'], 'attr') ?>">
                                    <input type="hidden" name="menara_id" value="<?= esc($row['menara_id'], 'attr') ?>">
                                    <input type="hidden" name="revision" value="<?= esc($row['revision'], 'attr') ?>">
                                    <input type="hidden" name="return_to" value="pegawai">
                                    <button type="submit" class="btn btn-primary detail-cta">Tambah pegawai</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
    <div class="modal-footer">
        <span class="stale-hint">
            Salinan Menara: <?= esc($sync['lastSync'] ?? 'belum pernah') ?> ·
            <a href="<?= $settingsUrl ?>#konflik">Konflik &amp; tautan</a>
        </span>
        <button type="button" class="btn btn-ghost" data-directory-close>Tutup</button>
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
