<div class="meeting-toolbar">
    <form method="get" id="roomFilter" action="<?= esc(current_url(), 'attr') ?>">
        <?php if (isset($calendarDate)): ?>
            <input type="hidden" name="date" value="<?= $calendarDate ?>">
        <?php endif; ?>
        <select class="input" name="room" id="ruanganFilter" aria-label="Filter ruangan">
            <option value="">Semua ruangan</option>
            <?php foreach ($ruangan as $room): ?>
                <option value="<?= (int) $room['id'] ?>"<?= (int) $room['id'] === $roomId ? ' selected' : '' ?>><?= esc($room['nama_ruangan'] . ' (' . $room['tipe'] . ')') ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button class="btn btn-secondary">Terapkan</button></noscript>
    </form>
    <?php if ($formToken !== null): ?>
        <button type="button" class="btn btn-primary" aria-haspopup="dialog" data-create>
            <svg aria-hidden="true" width="18" height="18" viewBox="0 0 18 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M9 2v14M2 9h14"/></svg>
            Buat meeting
        </button>
    <?php endif; ?>
</div>
