<?php
    $editing = isset($meeting);
    $start = $editing ? new DateTimeImmutable($meeting['waktu_mulai']) : null;
    $duration = 60;
    if ($editing) {
        $end = new DateTimeImmutable($meeting['waktu_selesai']);
        $close = $start->setTime(17, (int) $start->format('N') <= 4 ? 0 : 30);
        $duration = $end == $close ? 'Penuh' : intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
    }
    $durations = [60 => '1 jam', 120 => '2 jam', 180 => '3 jam', 240 => '4 jam', 'Penuh' => 'Satu hari penuh'];
    if (!isset($durations[$duration])) {
        $durations[$duration] = $duration . ' menit';
    }
    $facilities = [
        'Microphone' => 'Mikrofon', 'Dokumentasi' => 'Dokumentasi', 'Zoom (Hybrid)' => 'Zoom (hybrid)',
        'Snack' => 'Kudapan', 'Makanan Berat' => 'Makan berat', 'Air Minum' => 'Air minum', 'Lainnya' => 'Lainnya',
    ];
    $input = $bookingRetry['input'] ?? [];
    $selectedFacilities = $input['fasilitas'] ?? \App\Libraries\MeetingNotice::facilities($meeting['fasilitas'] ?? null);
    $other = '';
    foreach ($selectedFacilities as $item) {
        if (is_string($item) && !isset($facilities[$item])) {
            $other = preg_replace('/^(?:\s*Lainnya\s*:\s*)+/i', '', $item);
            $selectedFacilities[] = 'Lainnya';
            break;
        }
    }
    $value = static fn (string $key, $default = ''): string => (string) ($input[$key] ?? $default);
    $selectedRoom = $value('ruangan_id', $meeting['ruangan_id'] ?? $roomId ?? '');
?>
<div class="booking-fields">
    <div class="field">
        <label class="field-label" for="nama_keg">Nama kegiatan</label>
        <input class="input" id="nama_keg" name="nama_keg" value="<?= esc($value('nama_keg', $meeting['nama_keg'] ?? ''), 'attr') ?>" required minlength="3" maxlength="100"<?= !$editing ? ' autofocus' : '' ?>>
    </div>
    <div class="booking-room">
        <div class="field">
            <label class="field-label" for="ruangan_id">Ruangan</label>
            <select class="input" id="ruangan_id" name="ruangan_id" required>
                <option value="">Pilih ruangan</option>
                <?php foreach ($ruangan as $room): ?>
                    <option value="<?= (int) $room['id'] ?>" data-tipe="<?= esc($room['tipe'], 'attr') ?>"<?= (string) $room['id'] === $selectedRoom ? ' selected' : '' ?>>
                        <?= esc($room['nama_ruangan'] . ' (' . $room['tipe'] . (bool_val($room['is_active']) ? '' : ', nonaktif') . ')') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field" id="participants_container">
            <label class="field-label" for="jumlah_peserta">Jumlah peserta</label>
            <input class="input" type="number" id="jumlah_peserta" name="jumlah_peserta" min="1" max="9999" required value="<?= esc($value('jumlah_peserta', $meeting['jumlah_peserta'] ?? ''), 'attr') ?>">
        </div>
    </div>
    <div class="booking-time">
        <?php if ($editing): ?>
            <div class="field">
                <label class="field-label" for="waktu_mulai">Waktu mulai</label>
                <input class="input" type="datetime-local" id="waktu_mulai" name="waktu_mulai" value="<?= esc($value('waktu_mulai', $start->format('Y-m-d\TH:i')), 'attr') ?>" required>
            </div>
        <?php else: ?>
            <div class="field">
                <label class="field-label" for="tanggal_mulai">Tanggal</label>
                <input class="input" type="date" id="tanggal_mulai" name="tanggal_mulai" required value="<?= esc($value('tanggal_mulai', $calendarDate ?? date('Y-m-d')), 'attr') ?>">
            </div>
            <div class="field">
                <label class="field-label" for="jam_mulai">Jam mulai</label>
                <select class="input" id="jam_mulai" name="jam_mulai" required>
                    <?php $time = $value('jam_mulai', '07:00'); ?>
                    <?php for ($minutes = 420; $minutes <= 1020; $minutes += 15): ?>
                        <?php $slot = sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60); ?>
                        <option value="<?= $slot ?>"<?= $slot === $time ? ' selected' : '' ?>><?= $slot ?></option>
                    <?php endfor; ?>
                </select>
            </div>
        <?php endif; ?>
        <div class="field">
            <label class="field-label" for="durasi">Durasi</label>
            <select class="input" id="durasi" name="durasi" required aria-describedby="bookingSummary">
                <?php $chosen = $value('durasi', $duration); ?>
                <?php foreach ($durations as $duration => $text): ?>
                    <option value="<?= $duration ?>"<?= (string) $duration === $chosen ? ' selected' : '' ?>><?= esc($text) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <output id="bookingSummary" aria-live="polite"></output>
    <div id="bookingConflictWarning" class="booking-warning" role="status" aria-live="polite" hidden></div>
    <fieldset id="fasilitas_container">
        <legend>Fasilitas rapat</legend>
        <div class="check-grid">
            <?php foreach ($facilities as $name => $text): ?>
                <label>
                    <input type="checkbox" name="fasilitas[]" value="<?= esc($name, 'attr') ?>"<?= in_array($name, $selectedFacilities, true) ? ' checked' : '' ?>>
                    <?= esc($text) ?>
                </label>
            <?php endforeach; ?>
            <input type="text" class="input check-pill-wide" name="fasilitas_lainnya" maxlength="200" placeholder="Sebutkan fasilitas lainnya" aria-label="Fasilitas lainnya" value="<?= esc($value('fasilitas_lainnya', $other), 'attr') ?>">
        </div>
    </fieldset>
</div>
