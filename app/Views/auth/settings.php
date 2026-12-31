<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<?php
    $url = site_url('admin/sso');
    $candidates = [];
    $unlinked = [];
    $emergencyName = 'Belum ditetapkan';
    foreach ($employees as $employee) {
        $id = (int) $employee['id'];
        $label = $employee['nama'] . ' (' . $employee['username'] . ')';
        if ($id === $emergencyId) {
            $emergencyName = $label;
        } elseif ($employee['menara_id'] === null) {
            $unlinked[$id] = $label . ' · ' . $employee['nip'];
            if (bool_val($employee['is_admin']) && $employee['is_active']) {
                $candidates[$id] = $label;
            }
        }
    }
?>
<style>
    .sso-settings { overflow-wrap: anywhere; }
    .sso-settings h2 { font-size: 1rem; font-weight: 700; }
    .sso-settings .sso-form { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; margin-top: 16px; }
    .sso-settings .sso-form .field { flex: 1 1 240px; }
    .sso-settings .input { min-width: 0; text-overflow: ellipsis; }
    .sso-settings .table-modern { min-width: 660px; }
    .sso-settings .table-modern td { max-width: 280px; }
    .sso-settings .sso-actions { display: flex; gap: 8px; flex-wrap: wrap; }
</style>
<div class="sso-settings">
    <div class="page-header">
        <div>
            <h1 class="page-title"><i class="fas fa-key" aria-hidden="true"></i> Pengaturan SSO</h1>
            <p class="page-subtitle">Sinkronisasi terakhir: <?= esc($lastSync ?? 'belum pernah') ?>. Snapshot terakhir: <?= esc($lastSnapshot ?? 'belum pernah') ?>.</p>
        </div>
        <a class="btn btn-secondary" href="<?= site_url('pegawai') ?>">Kelola pegawai</a>
    </div>
    <?php if ($error = session()->getFlashdata('error')): ?>
        <p class="alert alert-danger" role="alert"><?= esc($error) ?></p>
    <?php elseif ($message = session()->getFlashdata('success')): ?>
        <p class="alert alert-success" role="status"><?= esc($message) ?></p>
    <?php endif; ?>

    <section class="card card-section">
        <h2>Login Accounts <?= $enabled ? 'aktif' : 'nonaktif' ?></h2>
        <p class="page-subtitle">Saat SSO aktif, hanya admin darurat yang dapat masuk dengan kata sandi MeetingKU. Perubahan metode login dapat mengakhiri sesi Anda.</p>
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
        <p class="page-subtitle">Siapkan satu akun admin aktif tanpa tautan Menara. Gunakan kata sandi acak sepanjang 20–72 byte dan simpan di pengelola kata sandi. Untuk mengubah akun darurat, tunjuk pengganti terlebih dahulu.</p>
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
                    <input class="input" type="password" id="emergencyPassword" name="password" autocomplete="current-password" minlength="20" maxlength="72" required>
                </div>
                <button type="submit" class="btn btn-secondary" name="action" value="emergency">Tetapkan admin darurat</button>
            </form>
        <?php else: ?>
            <p class="page-subtitle">Belum ada calon lain. Tambahkan admin lokal di menu Pegawai jika diperlukan.</p>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-section">
            <h2 id="reviewTitle">Konflik data (<?= count($conflicts) ?>)</h2>
            <p class="page-subtitle"><?= $conflicts ? 'Periksa NIP dan identitas di kedua sistem. Tandai selesai setelah perbaikan. Konflik yang belum diperbaiki dapat muncul kembali.' : 'Tidak ada konflik yang perlu diperiksa.' ?></p>
        </div>
        <?php if ($conflicts): ?>
            <div class="table-scroll" tabindex="0" role="region" aria-labelledby="reviewTitle">
                <table class="table-modern">
                    <thead><tr><th scope="col">MeetingKU</th><th scope="col">Menara</th><th scope="col">Masalah</th><th scope="col">Tindakan</th></tr></thead>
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
            <h2 id="accountTitle">Akses pegawai</h2>
            <p class="page-subtitle">Periksa NIP sebelum menghubungkan akun. Pegawai yang terhubung harus berstatus AKTIF atau CUTI di Menara, termasuk saat login lokal. Melepas tautan mengakhiri sesi SSO dan menghapus pemeriksaan status Menara untuk login lokal.</p>
            <?php if ($unlinked && $available): ?>
                <form class="sso-form" method="post" action="<?= $url ?>">
                    <?= csrf_field() ?>
                    <div class="field">
                        <label class="field-label" for="localAccount">Akun MeetingKU</label>
                        <select class="input" name="pegawai_id" id="localAccount" required>
                            <option value="">Pilih akun</option>
                            <?php foreach ($unlinked as $id => $label): ?>
                                <option value="<?= $id ?>"><?= esc($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label class="field-label" for="menaraAccount">Pegawai Menara</label>
                        <select class="input" name="menara_id" id="menaraAccount" required>
                            <option value="">Pilih pegawai</option>
                            <?php foreach ($available as $record): ?>
                                <option value="<?= esc($record['menara_id'], 'attr') ?>"><?= esc(($record['nama'] ?? 'Tanpa nama') . ' · ' . ($record['nip'] ?? 'Tanpa NIP') . ' · ' . $record['menara_id']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-secondary" name="action" value="link">Hubungkan akun</button>
                </form>
            <?php else: ?>
                <p class="page-subtitle"><?= $unlinked ? 'Tidak ada pegawai Menara yang tersedia untuk ditautkan.' : 'Semua akun selain admin darurat sudah terhubung.' ?></p>
            <?php endif; ?>
        </div>
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="accountTitle">
            <table class="table-modern">
                <thead><tr><th scope="col">MeetingKU</th><th scope="col">Status lokal</th><th scope="col">Menara</th><th scope="col">Tindakan</th></tr></thead>
                <tbody>
                <?php foreach ($employees as $employee): ?>
                    <?php $id = (int) $employee['id']; ?>
                    <tr>
                        <td><?= esc($employee['nama']) ?> (<?= esc($employee['username']) ?>)<br><?= esc($employee['nip']) ?></td>
                        <td><?= $employee['is_active'] ? 'Aktif' : 'Nonaktif' ?></td>
                        <td>
                            <?php if ($employee['menara_id'] === null): ?>
                                Belum terhubung
                            <?php else: ?>
                                <?= esc($employee['menara_id']) ?> · <?= $employee['deleted'] ? 'Terhapus' : esc($employee['status'] ?? 'Tidak diketahui') ?><br>
                                <?= esc($employee['menara_nama'] ?? '') ?> <?= esc($employee['menara_nip'] ?? '') ?>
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
                                    <?php if ($employee['menara_id'] !== null): ?>
                                        <input type="hidden" name="menara_id" value="<?= esc($employee['menara_id'], 'attr') ?>">
                                        <button type="submit" class="btn btn-secondary btn-sm" name="action" value="unlink">Lepas tautan</button>
                                    <?php endif; ?>
                                </form>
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
