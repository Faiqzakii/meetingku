<?= $this->extend('layout') ?>

<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('css/directory.css') ?>">
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php
    $suspended = bool_val($pegawai['admin_suspended']);
    $storedAdmin = bool_val($pegawai['is_admin']);
    $selectedAdmin = ($storedAdmin || $canPromote) && bool_val(old('is_admin', $storedAdmin));
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Edit pengguna</h1>
        <p class="page-subtitle"><?= esc($pegawai['nama']) ?> · <?= esc($pegawai['nip']) ?></p>
    </div>
    <div class="page-actions">
        <a href="<?= base_url('pegawai') ?>" class="btn btn-ghost">
            <i class="fas fa-arrow-left" aria-hidden="true"></i> Kembali
        </a>
    </div>
</div>

<?php if ($errors = session()->getFlashdata('errors')): ?>
    <div class="card directory-error" role="alert">
        <div class="card-section">
            <strong>Periksa kembali isian:</strong>
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= esc($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>
<?php endif; ?>

<div class="card">
    <div class="card-section">
        <form action="<?= base_url('pegawai/update/' . $pegawai['id']) ?>" method="post" class="form-grid js-validated employee-edit" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="_method" value="PUT">
            <input type="hidden" name="revision" value="<?= esc(old('revision', $revision), 'attr') ?>">

            <?php if (!$editIdentity): ?>
                <p id="identityHelp" class="col-span-2">Nama dan NIP berasal dari Menara. Perbaiki data tersebut di Menara.</p>
            <?php endif; ?>
            <div class="field">
                <label class="field-label" for="nama">Nama lengkap</label>
                <?php if ($editIdentity): ?>
                    <input class="input" type="text" id="nama" name="nama" value="<?= esc(old('nama', $pegawai['nama'], false), 'attr') ?>"
                           required minlength="3" maxlength="100" data-rule-label="Nama" data-rule-min="3" data-rule-max="100">
                <?php else: ?>
                    <input class="input" type="text" id="nama" value="<?= esc($pegawai['nama'], 'attr') ?>" readonly aria-describedby="identityHelp">
                <?php endif; ?>
            </div>

            <div class="field">
                <label class="field-label" for="nip">NIP</label>
                <?php if ($editIdentity): ?>
                    <input class="input" type="text" id="nip" name="nip" value="<?= esc(old('nip', $pegawai['nip'], false), 'attr') ?>"
                           required minlength="18" maxlength="18" inputmode="numeric" pattern="\d{18}"
                           data-rule-label="NIP" data-rule-min="18" data-rule-max="18" data-rule-pattern="^\d{18}$"
                           data-rule-pattern-message="NIP harus terdiri dari 18 digit angka.">
                <?php else: ?>
                    <input class="input" type="text" id="nip" value="<?= esc($pegawai['nip'], 'attr') ?>" readonly aria-describedby="identityHelp">
                <?php endif; ?>
            </div>

            <div class="field">
                <label class="field-label" for="no_hp">Nomor telepon</label>
                <input class="input" type="tel" id="no_hp" name="no_hp" value="<?= esc(old('no_hp', $pegawai['no_hp'] ?? '', false), 'attr') ?>"
                       placeholder="08xxxxxxxxxx" maxlength="20" inputmode="tel" pattern="[0-9+\-\s]{8,20}"
                       data-rule-label="Nomor telepon" data-rule-max="20" data-rule-pattern="^[0-9+\-\s]{8,20}$"
                       data-rule-pattern-message="Masukkan 8–20 karakter berupa angka, +, tanda hubung, atau spasi.">
            </div>

            <div class="field">
                <label class="field-label" for="is_admin">Peran MeetingKu</label>
                <select class="input" id="is_admin" name="is_admin" required aria-describedby="roleHelp">
                    <option value="0" <?= $selectedAdmin ? '' : 'selected' ?>>Pegawai</option>
                    <option value="1" <?= $selectedAdmin ? 'selected' : '' ?> <?= !$canPromote && !$storedAdmin ? 'disabled' : '' ?>>Admin</option>
                </select>
                <span id="roleHelp" class="field-help">
                    <?php if ($suspended): ?>
                        Hak admin sebelumnya ditangguhkan. Setelah pegawai kembali aktif, admin MeetingKu harus mengonfirmasi ulang hak tersebut.
                        Pilih Pegawai untuk melepas peran admin.
                    <?php elseif (!$canPromote && !$storedAdmin): ?>
                        Periksa status Menara dan blokir manual sebelum menjadikan pengguna ini admin.
                    <?php else: ?>
                        Peran ini hanya berlaku di MeetingKu.
                    <?php endif; ?>
                </span>
                <?php if ($suspended && $canPromote): ?>
                    <label class="admin-confirm" for="confirm_admin">
                        <input type="checkbox" id="confirm_admin" name="confirm_admin" value="1" <?= $selectedAdmin ? '' : 'disabled' ?>>
                        Konfirmasi ulang hak admin untuk <?= esc($pegawai['nama']) ?>
                    </label>
                <?php endif; ?>
            </div>

            <div class="field">
                <label class="field-label" for="username">Username</label>
                <?php if ($editCredentials): ?>
                    <input class="input" type="text" id="username" name="username" value="<?= esc(old('username', $pegawai['username'], false), 'attr') ?>"
                           required minlength="3" maxlength="25" autocapitalize="none" autocorrect="off"
                           data-rule-label="Username" data-rule-min="3" data-rule-max="25">
                <?php else: ?>
                    <input class="input" type="text" id="username" value="<?= esc($pegawai['username'], 'attr') ?>" readonly>
                    <?php if (bool_val($pegawai['sso_only'])): ?>
                        <span class="field-help">Akun ini hanya dapat masuk melalui Accounts, tanpa kata sandi lokal.</span>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <?php if ($editCredentials): ?>
                <div class="field">
                    <label class="field-label" for="password">Kata sandi lokal</label>
                    <input class="input" type="password" id="password" name="password" autocomplete="new-password"
                           minlength="3" maxlength="100" data-rule-label="Kata sandi" data-rule-min="3" data-rule-max="100"
                           aria-describedby="passwordHelp">
                    <span id="passwordHelp" class="field-help">Biarkan kosong untuk mempertahankan kata sandi lama.</span>
                </div>
            <?php endif; ?>

            <div class="row-actions col-span-2">
                <a href="<?= base_url('pegawai') ?>" class="btn btn-secondary">Batal</a>
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Simpan</button>
            </div>
        </form>
    </div>
</div>
<?= $this->endSection() ?>

<?php if ($suspended && $canPromote): ?>
    <?= $this->section('scripts') ?>
    <script>
    const role = document.getElementById('is_admin');
    const confirmation = document.getElementById('confirm_admin');
    role.addEventListener('change', () => {
        confirmation.checked = false;
        confirmation.disabled = role.value !== '1';
    });
    </script>
    <?= $this->endSection() ?>
<?php endif; ?>
