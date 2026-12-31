<?= $this->extend('layout') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('css/meeting.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php $today = new IntlDateFormatter('id_ID', 0, 0, date_default_timezone_get(), null, 'EEEE, d MMMM yyyy'); ?>
<div class="page-header">
    <div>
        <h1 class="page-title">Meeting terjadwal</h1>
        <p class="page-subtitle"><?= esc($today->format(time())) ?></p>
    </div>
    <?php require __DIR__ . '/toolbar.php'; ?>
</div>
<?php foreach (['today' => 'Hari ini', 'upcoming' => 'Mendatang'] as $group => $title): ?>
    <section class="schedule-group">
        <h2 id="<?= $group ?>TableTitle"><?= $title ?></h2>
        <?= view('meeting/table', [
            'rows' => $group === 'today' ? $today_meetings : $upcoming_meetings,
            'offset' => $group === 'today' ? 0 : count($today_meetings),
            'group' => $group,
            'titleId' => $group . 'TableTitle',
            'empty' => 'Tidak ada meeting ' . strtolower($title) . '.',
            'pager' => $pager,
            'pagerLabel' => 'Halaman meeting ' . strtolower($title),
        ]) ?>
    </section>
<?php endforeach; ?>
<?php require __DIR__ . '/dialogs.php'; ?>
<?= $this->endSection() ?>
