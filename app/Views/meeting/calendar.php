<?= $this->extend('layout') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('css/meeting.css') ?>">
<link rel="stylesheet" href="<?= base_url('css/calendar.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
    $selected = new DateTimeImmutable($calendarDate);
    $first = new DateTimeImmutable($calendarStart);
    $today = date('Y-m-d');
    $month = $calendarView === 'dayGridMonth';
    $day = $calendarView === 'timeGridDay';
    $period = $month ? 'month' : ($day ? 'day' : 'week');
    $heading = new IntlDateFormatter('id_ID', 0, 0, date_default_timezone_get(), null, $day ? 'd MMMM yyyy' : 'MMMM yyyy');
    $label = new IntlDateFormatter('id_ID', 0, 0, date_default_timezone_get(), null, 'EEEE, d MMMM yyyy');
    $nav = static function (string $direction) use ($month, $selected, $period, $calendarView, $roomId): string {
        $target = $month ? $selected->modify('first day of this month') : $selected;
        $date = $direction === 'today' ? date('Y-m-d') : $target->modify("$direction $period")->format('Y-m-d');
        return current_url() . '?' . http_build_query(['date' => $date, 'view' => $calendarView, 'room' => $roomId]);
    };
    $weekdays = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
?>
<div class="schedule" data-calendar data-selected="<?= $calendarDate ?>" data-start="<?= $calendarStart ?>" data-days="<?= $calendarDays ?>">
    <div class="calendar-nav">
        <h1><?= esc($heading->format($selected)) ?></h1>
        <div class="calendar-arrows">
            <a href="<?= esc($nav('-1'), 'attr') ?>" aria-label="Periode sebelumnya"><span aria-hidden="true"></span></a>
            <a href="<?= esc($nav('+1'), 'attr') ?>" aria-label="Periode berikutnya"><span aria-hidden="true"></span></a>
        </div>
        <a class="btn btn-secondary calendar-today" href="<?= esc($nav('today'), 'attr') ?>">Hari ini</a>
    </div>
    <?php require __DIR__ . '/toolbar.php'; ?>
    <div class="calendar-board card<?= $month ? '' : ' time-board' ?>" aria-label="Kalender meeting">
        <?php if ($month): ?>
            <div class="month-grid" style="--weeks:<?= intdiv($calendarDays, 7) ?>">
                <?php foreach ($weekdays as $weekday): ?>
                    <span class="weekday"><span><?= $weekday ?></span><abbr title="<?= $weekday ?>"><?= substr($weekday, 0, 3) ?></abbr></span>
                <?php endforeach; ?>
                <?php for ($i = 0; $i < $calendarDays; $i++): ?>
                    <?php
                        $date = $first->modify("+$i days");
                        $iso = $date->format('Y-m-d');
                        $outside = $date->format('m') !== $selected->format('m');
                    ?>
                    <div class="month-cell<?= $outside ? ' outside' : '' ?>">
                        <button type="button" class="day-number" data-date="<?= $iso ?>" aria-label="<?= esc($label->format($date), 'attr') ?>" aria-pressed="<?= $iso === $calendarDate ? 'true' : 'false' ?>"<?= $iso === $today ? ' aria-current="date"' : '' ?>>
                            <span><?= $date->format('j') ?></span>
                            <?php if ($iso === $today): ?><small>Hari ini</small><?php endif; ?>
                        </button>
                        <div class="day-events"></div>
                    </div>
                <?php endfor; ?>
            </div>
        <?php else: ?>
            <div class="timeline" style="--days:<?= $calendarDays ?>" tabindex="0" role="region" aria-label="Jam meeting dalam WITA">
                <div class="time-scale">
                    <span>WITA</span>
                    <?php for ($hour = 0; $hour < 24; $hour++): ?><span><?= sprintf('%02d.00', $hour) ?></span><?php endfor; ?>
                </div>
                <?php for ($i = 0; $i < $calendarDays; $i++): ?>
                    <?php $date = $first->modify("+$i days"); $iso = $date->format('Y-m-d'); ?>
                    <div class="time-column">
                        <button class="time-day" type="button" data-date="<?= $iso ?>" aria-label="<?= esc($label->format($date), 'attr') ?>" aria-pressed="<?= $iso === $calendarDate ? 'true' : 'false' ?>">
                            <?= substr($weekdays[$date->format('N') - 1], 0, 3) ?> <?= $date->format('j') ?>
                        </button>
                        <div class="day-events"></div>
                    </div>
                <?php endfor; ?>
            </div>
        <?php endif; ?>
    </div>
    <aside class="agenda-day card" aria-labelledby="agendaHeading">
        <header class="agenda-heading" aria-live="polite">
            <svg aria-hidden="true" width="118" height="128" viewBox="0 0 118 128" fill="none" stroke="#41516a">
                <circle cx="100" cy="22" r="98"/><circle cx="100" cy="22" r="77"/><circle cx="100" cy="22" r="56"/><circle cx="100" cy="22" r="35"/><circle cx="43" cy="52" r="6" fill="#ff5b18" stroke="none"/>
            </svg>
            <h2 id="agendaHeading"></h2>
            <p><span id="agendaCount"></span>WITA</p>
        </header>
        <div class="agenda-body"></div>
        <a class="btn agenda-link" href="<?= esc(base_url('upcoming') . ($roomId ? '?room=' . $roomId : ''), 'attr') ?>">Lihat semua meeting</a>
    </aside>
    <div class="calendar-foot">
        <div class="calendar-key" aria-label="Legenda status">
            <span class="status-mark badge-approved">Disetujui</span>
            <span class="status-mark badge-pending">Menunggu</span>
            <span class="status-mark badge-rejected">Ditolak</span>
        </div>
        <a class="btn btn-secondary calendar-today" href="<?= esc($nav('today'), 'attr') ?>">Hari ini</a>
        <label class="view-mode"><span class="visually-hidden">Tampilan kalender</span>
            <select class="input" name="view" form="roomFilter">
                <?php foreach (['dayGridMonth' => 'Bulan', 'timeGridWeek' => 'Minggu', 'timeGridDay' => 'Hari'] as $value => $text): ?>
                    <option value="<?= $value ?>"<?= $value === $calendarView ? ' selected' : '' ?>><?= $text ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <span class="time-zone">Waktu Indonesia Tengah (WITA)</span>
    </div>
</div>
<?php require __DIR__ . '/dialogs.php'; ?>
<?= $this->endSection() ?>
