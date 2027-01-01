<?= $this->extend('layout') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('css/meeting.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="meeting-edit">
    <div class="page-header">
        <h1 class="page-title">Edit meeting</h1>
        <a href="<?= base_url('upcoming') ?>" class="btn btn-secondary">Kembali</a>
    </div>
    <?php if ($canHandover || $handoverError): ?>
        <section class="handover-panel" id="handover" aria-labelledby="handoverHeading">
            <h2 id="handoverHeading">Alihkan penanggung jawab</h2>
            <?php if ($handoverError): ?>
                <div role="alert" class="booking-error"><?= esc($handoverError) ?></div>
            <?php endif; ?>
            <?php if ($canHandover): ?>
                <p><?= esc($meeting['nama_keg']) ?> · <?= esc($meeting['nama_pegawai'] ?? 'Tanpa pemilik') ?> tidak dapat mengakses MeetingKu. Riwayat pembuat tetap tersimpan.</p>
            <?php endif; ?>
            <?php if ($handoverEmployees): ?>
                <form method="post" action="<?= base_url('meeting/transfer/' . $meeting['id']) ?>" id="handoverForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="booking_version" value="<?= esc(\App\Models\MeetingModel::formVersion($meeting), 'attr') ?>">
                    <div class="field">
                        <label class="field-label" for="handoverPegawai">Pegawai penerima</label>
                        <select class="input" id="handoverPegawai" name="pegawai_id" required>
                            <option value="">Pilih pegawai</option>
                            <?php foreach ($handoverEmployees as $employee): ?>
                                <option value="<?= (int) $employee['id'] ?>"><?= esc($employee['nama'] . ' (' . $employee['username'] . ')') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary">Alihkan meeting</button>
                </form>
            <?php elseif ($canHandover): ?>
                <p>Belum ada pegawai aktif yang dapat menerima meeting. Periksa <a href="<?= site_url('pegawai') ?>">Manajemen Pengguna</a>.</p>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <form action="<?= base_url('meeting/update/' . $meeting['id']) ?>" method="post" class="card booking-form" id="editMeetingForm">
        <?= csrf_field() ?>
        <input type="hidden" name="form_token" value="<?= esc($formToken, 'attr') ?>">
        <input type="hidden" name="booking_version" value="<?= esc(\App\Models\MeetingModel::formVersion($meeting), 'attr') ?>">
        <?php if (!$handoverError && ($error = $bookingRetry['error'] ?? session()->getFlashdata('error'))): ?>
            <div role="alert" class="booking-error">
                <?= esc($error) ?>
                <?php foreach ($bookingRetry['errors'] ?? [] as $message): ?>
                    <div><?= esc($message) ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php require __DIR__ . '/fields.php'; ?>
        <?php if ($isAdmin): ?>
            <details>
                <summary>Log aktivitas</summary>
                <ul>
                    <?php
                        $status = ['approved' => 'Disetujui', 'rejected' => 'Ditolak'][$meeting['status']] ?? 'Status diubah';
                        $log = [
                            ['Dibuat', 'created_by_name', 'created_by', 'created_at'],
                            ['Diedit', 'last_edited_by_name', 'last_edited_by', 'last_edited_at'],
                            [$status, 'status_changed_by_name', 'status_changed_by', 'status_changed_at'],
                        ];
                    ?>
                    <?php foreach ($log as [$action, $name, $id, $at]): ?>
                        <?php if (!empty($meeting[$at])): ?>
                            <li><?= esc($action) ?> oleh <?= esc($meeting[$name] ?: (!empty($meeting[$id]) ? 'Pegawai #' . $meeting[$id] : '–')) ?> pada <?= date('d M Y H.i', strtotime($meeting[$at])) ?> WITA</li>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php foreach (json_decode((string) ($meeting['handover_history'] ?? ''), true) ?: [] as $handover): ?>
                        <li>Dialihkan dari <?= esc($handover['from_name'] ?? 'Pegawai #' . ($handover['from_id'] ?? '?')) ?> ke <?= esc($handover['to_name'] ?? 'Pegawai #' . ($handover['to_id'] ?? '?')) ?> pada <?= !empty($handover['at']) ? date('d M Y H.i', strtotime($handover['at'])) : '–' ?> WITA</li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
        <footer class="meeting-actions">
            <a href="<?= base_url('upcoming') ?>" class="btn btn-secondary">Batal</a>
            <button type="submit" class="btn btn-primary">Simpan perubahan</button>
        </footer>
    </form>
</div>
<script type="module" src="<?= base_url('js/meeting.js') ?>"></script>
<?= $this->endSection() ?>
