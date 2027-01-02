<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<?php
    $url = site_url('admin/sso');
    $candidates = [];
    $emergencyName = 'Belum ditetapkan';
    $localRole = static fn (array $employee): string => bool_val($employee['is_admin'])
        ? ($employee['admin_suspended'] ? 'Admin ditangguhkan' : 'Admin') : 'Pegawai';
    foreach ($employees as $employee) {
        $id = (int) $employee['id'];
        $label = $employee['nama'] . ' (' . $employee['username'] . ')';
        if ($id === $emergencyId) {
            $emergencyName = $label;
        } elseif ($employee['menara_id'] === null && !$employee['sso_only'] && $employee['is_active']
            && \App\Libraries\AccountAccess::admin($employee)) {
            $candidates[$id] = $label;
        }
    }
?>
<style>
    .sso-settings { overflow-wrap: anywhere; }
    .sso-settings h2 { font-size: 1rem; font-weight: 700; }
    .sso-settings .sso-form { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; margin-top: 16px; }
    .sso-settings .sso-form .field { flex: 1 1 240px; min-width: 0; }
    .sso-settings .input { min-width: 0; text-overflow: ellipsis; }
    .sso-settings .table-modern { min-width: 660px; }
    .sso-settings .table-modern td { max-width: 280px; }
    .sso-settings .sso-actions { display: flex; gap: 8px; flex-wrap: wrap; }
    .sso-settings .link-review { min-width: 13rem; }
    .sso-settings .link-review p { margin-bottom: 12px; }
    .sso-settings section + section { margin-top: 20px; }
    .sso-settings :is(#akses, #otomatisasi, #unit6500, #hasilUnit, #konflik) { scroll-margin-top: 90px; }
    .sso-settings .unit-groups { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-block: 12px; }
    #unit6500 .btn { max-width: 100%; height: auto; white-space: normal; }
    .sso-settings .sync-options { display: grid; gap: 12px; margin-block: 16px; }
    .sync-options label { cursor: pointer; }
    .sync-options input[type=checkbox] { width: 18px; height: 18px; vertical-align: middle; margin-right: 6px; }
    .sso-settings summary { cursor: pointer; font-weight: 600; padding-block: 12px; }
    .sso-settings .sync-counts { max-width: 560px; padding: 0; list-style: none; }
    .sync-counts li { display: flex; justify-content: space-between; gap: 12px; border-bottom: 1px solid var(--border); padding-block: 6px; }
    .sync-runs { padding-inline-start: 20px; font-size: .875rem; }
    .sync-runs li { margin-block: 8px; }
</style>
<div class="sso-settings">
    <div class="page-header">
        <div>
            <h1 class="page-title"><i class="fas fa-key" aria-hidden="true"></i> Pengaturan SSO</h1>
            <p class="page-subtitle">Sinkronisasi terakhir: <?= esc($lastSync ?? 'belum pernah') ?>. Snapshot terakhir: <?= esc($lastSnapshot ?? 'belum pernah') ?>.</p>
        </div>
        <a class="btn btn-secondary" href="<?= site_url('pegawai') ?>">Manajemen Pengguna</a>
    </div>
    <?php if ($error = session()->getFlashdata('error')): ?>
        <p class="alert alert-danger" role="alert"><?= esc($error) ?></p>
    <?php elseif ($message = session()->getFlashdata('success')): ?>
        <p class="alert alert-success" role="status"><?= esc($message) ?></p>
    <?php endif; ?>

    <section class="card card-section">
        <h2>Login Accounts <?= $enabled ? 'aktif' : 'nonaktif' ?></h2>
        <p class="page-subtitle">Saat SSO aktif, hanya admin darurat yang dapat masuk dengan kata sandi MeetingKu. Perubahan metode login dapat mengakhiri sesi Anda.</p>
        <?php if ($requirements !== []): ?>
            <ul class="page-subtitle">
                <?php foreach ($requirements as $requirement): ?><li><?= esc($requirement) ?></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <form class="sso-form" method="post" action="<?= $url ?>">
            <?= csrf_field() ?>
            <?php if ($enabled): ?>
                <button type="submit" class="btn btn-secondary" name="action" value="disable">Nonaktifkan SSO</button>
            <?php else: ?>
                <button type="submit" class="btn btn-primary" name="action" value="enable" <?= $requirements ? 'disabled' : '' ?>>Aktifkan SSO</button>
            <?php endif; ?>
        </form>
    </section>

    <section class="card card-section">
        <h2>Admin darurat: <?= esc($emergencyName) ?></h2>
        <p class="page-subtitle">Login darurat terakhir: <?= esc($lastLogin ?? 'belum tercatat') ?>. Uji login setiap tiga bulan dan sebelum mengaktifkan SSO.</p>
        <p class="page-subtitle">Pilih admin lokal aktif tanpa tautan Menara dan masukkan kata sandinya saat ini. Untuk mengubah akun darurat, tunjuk pengganti terlebih dahulu.</p>
        <?php if ($candidates): ?>
            <form class="sso-form" method="post" action="<?= $url ?>">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="emergency" class="field-label">Akun admin lokal</label>
                    <select id="emergency" class="input" name="pegawai_id" required>
                        <option value="">Pilih admin</option>
                        <?php foreach ($candidates as $id => $label): ?>
                            <option value="<?= $id ?>"><?= esc($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="emergencyPassword" class="field-label">Kata sandi akun yang dipilih</label>
                    <input class="input" type="password" id="emergencyPassword" name="password" autocomplete="current-password" required>
                </div>
                <button type="submit" class="btn btn-secondary" name="action" value="emergency">Tetapkan admin darurat</button>
            </form>
        <?php else: ?>
            <p class="page-subtitle">Belum ada calon lain. Jika perlu, minta pengelola server membuat admin lokal terpisah.</p>
        <?php endif; ?>
    </section>

    <section class="card card-section" id="otomatisasi">
        <h2>Pembaruan identitas otomatis: <?= $automated ? 'aktif' : 'nonaktif' ?></h2>
        <p class="page-subtitle">Pilihan ini hanya memperbarui akun yang sudah tertaut dan terpisah dari <a href="#unit6500">otomatisasi unit 6500</a>. Untuk memilih pegawai satu per satu, buka <a href="<?= site_url('pegawai') ?>">Manajemen Pengguna</a> → Tambah dari Menara.</p>
        <p class="page-subtitle">Peran, blokir manual, kontak dan preferensi tetap diatur di MeetingKu. Status Menara tetap menentukan akses meski pembaruan identitas nonaktif.</p>
        <?php if ($activity['warning']): ?>
            <p role="alert"><?= esc($activity['warning']) ?></p>
        <?php endif; ?>
        <?php if ($activity['requestedAt']): ?>
            <p role="status">Menunggu penjadwal sejak <?= esc($activity['requestedAt']) ?>.</p>
        <?php endif; ?>
        <form class="sync-options" method="get" action="<?= $url ?>#otomatisasi">
            <label><input type="checkbox" name="sync_identity" value="1" <?= $options['sync_identity'] ? 'checked' : '' ?>>Perbarui nama dan NIP seluruh akun tertaut dari Menara</label>
            <div><button type="submit" class="btn btn-secondary" name="simulate" value="1">Simulasikan perubahan</button></div>
        </form>
        <?php if ($preview !== null): ?>
            <script>
            document.querySelector('#otomatisasi .sync-options').addEventListener('change', () => {
                const approval = document.getElementById('approveAutomation');
                if (approval) approval.hidden = true;
            });
            </script>
        <?php endif; ?>
        <?php if ($previewError): ?>
            <p class="alert alert-danger" role="alert"><?= esc($previewError) ?></p>
        <?php elseif ($preview !== null): ?>
            <h2>Hasil simulasi</h2>
            <p>Belum ada perubahan. Pembaruan identitas: <?= $options['sync_identity'] ? 'aktif' : 'nonaktif' ?>.</p>
            <ul class="sync-counts">
                <?php foreach ($preview['counts'] as $label => $count): ?>
                    <li><span><?= esc($label) ?></span><strong><?= (int) $count ?></strong></li>
                <?php endforeach; ?>
            </ul>
            <?php if (!$preview['ready']): ?>
                <p role="alert">Siapkan snapshot dan admin darurat sebelum aktivasi.</p>
            <?php elseif ($options['sync_identity']): ?>
                <form class="sso-form" id="approveAutomation" method="post" action="<?= $url ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="preview" value="<?= esc($preview['token'], 'attr') ?>">
                    <input type="hidden" name="sync_identity" value="1">
                    <button type="submit" class="btn btn-primary" name="action" value="automation">Terapkan pilihan simulasi</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($automated): ?>
            <form class="sso-form" method="post" action="<?= $url ?>">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-secondary" name="action" value="automation">Matikan pembaruan identitas</button>
            </form>
        <?php endif; ?>
        <details>
            <summary>Riwayat sinkronisasi terakhir</summary>
            <?php if (!$activity['runs']): ?><p>Belum ada proses yang tercatat.</p><?php endif; ?>
            <ul class="sync-runs">
                <?php foreach ($activity['runs'] as $run): ?>
                    <li><?= esc($run['started_at']) ?> · <?= $run['kind'] === 'snapshot' ? 'Snapshot' : 'Perubahan' ?> ·
                        <?= esc(['running' => 'Berjalan', 'completed' => 'Selesai', 'failed' => 'Gagal'][$run['status']] ?? 'Tidak diketahui') ?>.
                        <?= esc($run['message'] ?? '') ?></li>
                <?php endforeach; ?>
            </ul>
        </details>
    </section>

    <section class="card card-section" id="unit6500">
        <h2>Otomatisasi unit 6500</h2>
        <p>Penautan: <strong><?= $unitPolicy['unit_auto_link'] ? 'aktif' : 'nonaktif' ?></strong> · Penambahan: <strong><?= $unitPolicy['unit_auto_create'] ? 'aktif' : 'nonaktif' ?></strong></p>
        <p class="page-subtitle">Hanya untuk kode unit Menara tepat 6500, status AKTIF atau CUTI, tidak terhapus dan tanpa konflik. NIP harus tepat 18 digit dan unik di seluruh direktori, termasuk unit lain.</p>
        <form class="sync-options" id="unitOptions" method="get" action="<?= $url ?>#unit6500">
            <input type="hidden" name="simulate_unit" value="1">
            <label><input type="checkbox" name="unit_auto_link" value="1" <?= $unitOptions['unit_auto_link'] ? 'checked' : '' ?>>Tautkan otomatis akun lokal aktif berperan Pegawai dengan NIP yang sama</label>
            <label><input type="checkbox" name="unit_auto_create" value="1" <?= $unitOptions['unit_auto_create'] ? 'checked' : '' ?>>Tambahkan otomatis pegawai tanpa akun sebagai Pegawai khusus SSO</label>
            <div><button type="submit" class="btn btn-secondary">Simulasikan unit 6500</button></div>
        </form>
        <p class="page-subtitle">Tautan lama dan manual tidak mengikuti batas unit. Akun yang tautannya dilepas manual tidak ditautkan ulang otomatis. Admin harus ditautkan satu per satu, kecuali admin darurat yang tidak boleh ditautkan.</p>
        <p class="page-subtitle"><strong>Akun yang ditautkan atau dibuat otomatis:</strong> jika unit berubah atau tidak diketahui, akses ditangguhkan, sesi berakhir dan pesan pribadi yang menunggu dibatalkan. Saat kembali memenuhi syarat, blokir manual tetap berlaku dan hak admin perlu persetujuan ulang. Aturan ini tetap berlaku setelah kedua pilihan dimatikan.</p>
        <?php if ($unitPolicy['unit_auto_link'] || $unitPolicy['unit_auto_create']): ?>
            <form class="sso-form" method="post" action="<?= $url ?>">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-secondary" name="action" value="disable_unit_automation">Hentikan penautan dan penambahan otomatis</button>
            </form>
        <?php endif; ?>
        <?php if ($unitPreviewError): ?>
            <p class="alert alert-danger" role="alert"><?= esc($unitPreviewError) ?></p>
        <?php elseif ($unitPreview !== null): ?>
            <?php
                $unitFlags = array_filter($unitOptions);
                $unitPageUrl = static fn (string $group, int $page = 1): string => $url . '?' . http_build_query(
                    ['simulate_unit' => 1] + $unitFlags + ['unit_group' => $group, 'unit_page' => $page]
                ) . '#hasilUnit';
                $groupKey = $unitPreview['group'];
                $groupInfo = $unitPreview['groups'][$groupKey];
                $page = $unitPreview['page'];
                $pages = (int) ceil($groupInfo['count'] / $unitPreview['perPage']);
            ?>
            <p id="unitChanged" role="status" hidden>Pilihan berubah. Simulasikan ulang sebelum menerapkan.</p>
            <div id="hasilUnit">
                <h2>Hasil simulasi unit 6500</h2>
                <p>Belum ada perubahan. Penautan: <?= $unitOptions['unit_auto_link'] ? 'aktif' : 'nonaktif' ?> · Penambahan: <?= $unitOptions['unit_auto_create'] ? 'aktif' : 'nonaktif' ?>.</p>
                <nav class="unit-groups" aria-label="Kelompok simulasi unit 6500">
                    <?php foreach ($unitPreview['groups'] as $key => $group): ?>
                        <a class="btn btn-sm <?= $key === $groupKey ? 'btn-primary' : 'btn-secondary' ?>" href="<?= esc($unitPageUrl($key), 'attr') ?>" <?= $key === $groupKey ? 'aria-current="page"' : '' ?>><?= esc($group['label']) ?> (<?= (int) $group['count'] ?>)</a>
                    <?php endforeach; ?>
                </nav>
                <?php if (!$unitPreview['rows']): ?>
                    <p>Tidak ada pegawai dalam kelompok ini.</p>
                <?php else: ?>
                    <div class="table-scroll" role="region" aria-label="<?= esc($groupInfo['label'], 'attr') ?>" tabindex="0">
                        <table class="table-modern">
                            <thead><tr><th scope="col">Menara</th><th scope="col">Unit dan status</th><th scope="col">MeetingKu</th><th scope="col">Alasan</th></tr></thead>
                            <tbody>
                            <?php foreach ($unitPreview['rows'] as $row): ?>
                                <tr>
                                    <td><?= esc($row['nama'] ?? 'Tanpa nama') ?><br>NIP <?= esc($row['nip'] ?? '—') ?><br>ID <?= esc($row['menara_id'] ?? '—') ?></td>
                                    <td>Unit <?= esc(trim((string) $row['unit_code']) === '' ? 'tidak diketahui' : $row['unit_code']) ?><br><?= esc($row['status'] ?? 'Status tidak diketahui') ?></td>
                                    <td><?= esc($row['local_name'] ?? '—') ?><br><?= esc($row['username'] ?? '') ?></td>
                                    <td><?= esc($row['reason'] ?? '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
                <?php if ($pages > 1): ?>
                    <nav class="unit-groups" aria-label="Halaman simulasi unit 6500">
                        <?php if ($page > 1): ?><a class="btn btn-secondary btn-sm" href="<?= esc($unitPageUrl($groupKey, $page - 1), 'attr') ?>">Sebelumnya</a><?php endif; ?>
                        <span>Halaman <?= (int) $page ?> dari <?= $pages ?></span>
                        <?php if ($page < $pages): ?><a class="btn btn-secondary btn-sm" href="<?= esc($unitPageUrl($groupKey, $page + 1), 'attr') ?>">Berikutnya</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
                <?php if (!$unitFlags): ?>
                    <p><?= $unitPolicy['unit_auto_link'] || $unitPolicy['unit_auto_create'] ? 'Gunakan tombol Hentikan penautan dan penambahan otomatis untuk mematikan kedua pilihan.' : 'Centang setidaknya satu pilihan lalu simulasikan ulang untuk mengaktifkannya.' ?></p>
                <?php elseif (!$unitPreview['ready']): ?>
                    <p role="alert">Periksa admin darurat dan status sinkronisasi sebelum menerapkan pilihan.</p>
                <?php else: ?>
                    <p>Periksa semua kelompok. Pilihan berlaku untuk seluruh pegawai yang memenuhi syarat, bukan hanya halaman ini. MeetingKu langsung memproses data terakhir, lalu mengulangi proses setiap sinkronisasi selesai dengan sukses.</p>
                    <form class="sso-form" method="post" action="<?= $url ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="unit_preview" value="<?= esc($unitPreview['token'], 'attr') ?>">
                        <?php foreach ($unitFlags as $flag => $value): ?>
                            <input type="hidden" name="<?= esc($flag, 'attr') ?>" value="1">
                        <?php endforeach; ?>
                        <button type="submit" class="btn btn-primary" name="action" value="unit_automation">Terapkan pilihan unit 6500</button>
                    </form>
                <?php endif; ?>
            </div>
            <script>
            document.getElementById('unitOptions').addEventListener('change', () => {
                document.getElementById('hasilUnit').hidden = true;
                document.getElementById('unitChanged').hidden = false;
            });
            </script>
        <?php endif; ?>
    </section>

    <section class="card" id="konflik">
        <div class="card-section">
            <h2 id="reviewTitle">Konflik data (<?= count($conflicts) ?>)</h2>
            <p class="page-subtitle"><?= $conflicts ? 'Periksa NIP dan identitas di kedua sistem. Tandai selesai setelah perbaikan. Konflik yang belum diperbaiki dapat muncul kembali.' : 'Tidak ada konflik yang perlu diperiksa.' ?></p>
        </div>
        <?php if ($conflicts): ?>
            <div class="table-scroll" tabindex="0" role="region" aria-labelledby="reviewTitle">
                <table class="table-modern">
                    <thead><tr><th scope="col">MeetingKu</th><th scope="col">Menara</th><th scope="col">Masalah</th><th scope="col">Tindakan</th></tr></thead>
                    <tbody>
                    <?php foreach ($conflicts as $conflict): ?>
                        <tr>
                            <td><?= esc($conflict['username'] ?? $conflict['pegawai_id'] ?? 'Belum diketahui') ?></td>
                            <td><?= esc($conflict['menara_id'] ?? 'Tidak ditemukan') ?><br><?= esc($conflict['nama'] ?? '') ?> <?= esc($conflict['nip'] ?? '') ?></td>
                            <td><?= esc($conflict['reason']) ?><br><small><?= esc($conflict['created_at']) ?></small></td>
                            <td>
                                <form method="post" action="<?= $url ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="conflict_id" value="<?= (int) $conflict['id'] ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm" name="action" value="resolve">Tandai selesai</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-section">
            <h2 id="akses">Tautan dan akses pegawai</h2>
            <p class="page-subtitle">Tautan baru memerlukan akun lokal aktif dan NIP 18 digit yang sama dan unik di kedua sistem. Pegawai Menara harus berstatus AKTIF atau CUTI dan tidak terhapus, termasuk saat login lokal.</p>
            <p class="page-subtitle">Melepas tautan mengakhiri sesi SSO dan menghapus pemeriksaan Menara untuk login lokal. Tautkan kembali secara manual jika diperlukan.</p>
            <?php if (!$emergencyReady): ?>
                <p>Tetapkan admin darurat lokal yang aktif dan belum tertaut sebelum menghubungkan akun atau mengganti ID Menara.</p>
            <?php elseif ($activity['warning'] !== null): ?>
                <p role="alert">Penautan dan penggantian ID belum tersedia. <?= esc($activity['warning']) ?></p>
                <a href="<?= site_url('pegawai') ?>">Minta sinkronisasi di Manajemen Pengguna</a>
            <?php else: ?>
                <p class="page-subtitle">Jika ID lama terhapus atau tidak aktif, penggantian hanya tersedia untuk satu ID aktif yang belum tertaut dengan NIP yang sama. Jika pilihan tidak muncul, periksa status, NIP dan konflik data.</p>
                <?php foreach ($employees as $employee): ?>
                    <?php
                        $id = (int) $employee['id'];
                        if (!isset($replacements[$id])) {
                            continue;
                        }
                        $new = $replacements[$id];
                        $old = $new['old'];
                    ?>
                    <details>
                        <summary>Ganti ID Menara: <?= esc($employee['nama']) ?> (<?= esc($employee['username']) ?>)</summary>
                        <p>MeetingKu #<?= $id ?> · <?= esc($employee['nama']) ?> · NIP <?= esc($employee['nip']) ?> · <?= $employee['is_active'] ? 'Aktif' : 'Nonaktif' ?> ·
                            <?= $localRole($employee) ?><?= $employee['sso_only'] ? ' · Khusus SSO' : '' ?></p>
                        <p>ID lama: <strong><?= esc($old['menara_id']) ?></strong> · <?= esc($old['nama'] ?? 'Tanpa nama') ?> · NIP <?= esc($old['nip']) ?> · <?= $old['deleted'] ? 'Terhapus' : esc($old['status']) ?></p>
                        <p>ID baru: <strong><?= esc($new['menara_id']) ?></strong> · <?= esc($new['nama'] ?? 'Tanpa nama') ?> · NIP <?= esc($new['nip']) ?> · <?= esc($new['status']) ?></p>
                        <p>Pastikan kedua ID milik pegawai yang sama. Sesi lama berakhir dan pesan WhatsApp pribadi yang masih menunggu dibatalkan. Rapat dan blokir manual tetap berlaku. Hak admin perlu persetujuan ulang di Manajemen Pengguna.</p>
                        <form class="sso-form" method="post" action="<?= $url ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="pegawai_id" value="<?= $id ?>">
                            <input type="hidden" name="old_menara_id" value="<?= esc($employee['menara_id'], 'attr') ?>">
                            <input type="hidden" name="menara_id" value="<?= esc($new['menara_id'], 'attr') ?>">
                            <input type="hidden" name="revision" value="<?= esc($new['revision'], 'attr') ?>">
                            <div class="field">
                                <label class="field-label" for="confirmNip<?= $id ?>">Ketik ulang NIP untuk mengonfirmasi</label>
                                <input class="input" id="confirmNip<?= $id ?>" name="confirm_nip" type="text" inputmode="numeric" pattern="[0-9]{18}" maxlength="18" autocomplete="off" required>
                            </div>
                            <button type="submit" class="btn btn-primary" name="action" value="replace">Ganti ID Menara</button>
                        </form>
                    </details>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="akses">
            <table class="table-modern">
                <thead><tr><th scope="col">MeetingKu</th><th scope="col">Status lokal</th><th scope="col">Menara</th><th scope="col">Tindakan</th></tr></thead>
                <tbody>
                <?php foreach ($employees as $employee): ?>
                    <?php $id = (int) $employee['id']; ?>
                    <tr>
                        <td><?= esc($employee['nama']) ?> (<?= esc($employee['username']) ?>)<br><?= esc($employee['nip']) ?></td>
                        <td><?= $employee['is_active'] ? 'Aktif' : 'Nonaktif' ?><br><?= $localRole($employee) ?></td>
                        <td>
                            <?php if ($employee['menara_id'] === null): ?>
                                <?php if (isset($available[$id])): ?>
                                    Calon tautan: <?= esc($available[$id]['menara_id']) ?> · <?= esc($available[$id]['status']) ?><br>
                                    <?= esc($available[$id]['nama'] ?? 'Tanpa nama') ?> <?= esc($available[$id]['nip']) ?>
                                <?php else: ?>
                                    Belum terhubung
                                <?php endif; ?>
                                <?php if ($employee['menara_origin'] === 'unlinked'): ?><br>Tautan dilepas manual<?php endif; ?>
                            <?php else: ?>
                                <?= esc($employee['menara_id']) ?> · <?= $employee['deleted'] ? 'Terhapus' : esc($employee['status'] ?? 'Tidak diketahui') ?><br>
                                <?= esc($employee['menara_nama'] ?? '') ?> <?= esc($employee['menara_nip'] ?? '') ?>
                                <?php if (\App\Libraries\AccountAccess::unitManaged($employee)): ?>
                                    <br><?= $employee['menara_origin'] === 'unit_link' ? 'Ditautkan' : 'Dibuat' ?> otomatis · Unit 6500
                                    <?php if (!\App\Libraries\AccountAccess::unitAllowed($employee)): ?>
                                        <br><strong>Akses ditangguhkan: <?= match (true) {
                                            $employee['unit_code'] === '6500' && bool_val($employee['unit_suspended']) => 'menunggu sinkronisasi selesai dengan sukses',
                                            trim((string) $employee['unit_code']) === '' => 'unit tidak diketahui',
                                            default => 'kode unit tidak persis 6500',
                                        } ?></strong>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <br>Tautan lama atau manual
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($id === $emergencyId): ?>
                                Admin darurat
                            <?php else: ?>
                                <form method="post" class="sso-actions" action="<?= $url ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="pegawai_id" value="<?= $id ?>">
                                    <?php if ($id !== (int) session()->get('pegawai_id')): ?>
                                        <button type="submit" class="btn btn-secondary btn-sm" name="action" value="<?= $employee['is_active'] ? 'deactivate' : 'activate' ?>"><?= $employee['is_active'] ? 'Nonaktifkan' : 'Aktifkan' ?></button>
                                    <?php else: ?>
                                        Akun Anda
                                    <?php endif; ?>
                                    <?php if ($employee['menara_id'] !== null && !$employee['sso_only'] && \App\Libraries\AccountAccess::eligible($employee)): ?>
                                        <input type="hidden" name="menara_id" value="<?= esc($employee['menara_id'], 'attr') ?>">
                                        <button type="submit" class="btn btn-secondary btn-sm" name="action" value="unlink">Lepas tautan</button>
                                    <?php endif; ?>
                                </form>
                                <?php if (isset($available[$id])): ?>
                                    <?php $match = $available[$id]; ?>
                                    <details class="link-review" name="reviewLink">
                                        <summary aria-label="Periksa tautan untuk <?= esc($employee['username'], 'attr') ?>">Periksa tautan</summary>
                                        <p>MeetingKu #<?= $id ?>: <strong><?= esc($employee['nama']) ?> (<?= esc($employee['username']) ?>)</strong><br>
                                            NIP <?= esc($employee['nip']) ?> · <?= $localRole($employee) ?></p>
                                        <p>Menara: <strong><?= esc($match['nama'] ?? 'Tanpa nama') ?></strong> · <?= esc($match['status']) ?><br>
                                            ID <?= esc($match['menara_id']) ?> · NIP <?= esc($match['nip']) ?><br>
                                            Unit <?= esc($match['unit_code'] ?? 'tidak diketahui') ?></p>
                                        <p>Pastikan kedua akun milik orang yang sama. Peran lokal tetap berlaku. Status Menara juga menentukan akses saat login lokal.</p>
                                        <form method="post" action="<?= $url ?>">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="pegawai_id" value="<?= $id ?>">
                                            <input type="hidden" name="menara_id" value="<?= esc($match['menara_id'], 'attr') ?>">
                                            <input type="hidden" name="revision" value="<?= esc($match['revision'], 'attr') ?>">
                                            <button type="submit" class="btn btn-primary" name="action" value="link">Hubungkan akun</button>
                                        </form>
                                    </details>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
<?= $this->endSection() ?>
