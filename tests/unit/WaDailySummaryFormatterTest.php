<?php

use App\Libraries\WaDailySummaryFormatter;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class WaDailySummaryFormatterTest extends CIUnitTestCase
{
    public function testFormatListsAgendaForTheGivenDate(): void
    {
        $message = WaDailySummaryFormatter::format('2026-05-21', [
            ['nama_keg' => 'Rapat Pimpinan', 'waktu_mulai' => '2026-05-21 08:00:00', 'waktu_selesai' => '2026-05-21 09:30:00', 'nama_ruangan' => 'Ruang A'],
            ['nama_keg' => 'Evaluasi', 'waktu_mulai' => '2026-05-21 10:00:00', 'waktu_selesai' => '2026-05-21 11:00:00', 'nama_ruangan' => 'Ruang B'],
        ]);

        $this->assertStringStartsWith("📋 Agenda kegiatan\nKamis, 21 Mei 2026\n", $message);
        $this->assertStringContainsString('1. 08:00-09:30 — Rapat Pimpinan', $message);
        $this->assertStringContainsString('📍 Ruang A', $message);
        $this->assertStringContainsString('2. 10:00-11:00 — Evaluasi', $message);
    }

    public function testOvernightAgendaShowsTheDateOnTheOtherSideOfMidnight(): void
    {
        $meetings = [[
            'nama_keg' => 'Rapat lintas hari',
            'waktu_mulai' => '2026-05-21 23:30:00',
            'waktu_selesai' => '2026-05-22 00:30:00',
            'nama_ruangan' => 'Ruang A',
        ]];

        $this->assertStringContainsString('23:30-22 May 00:30', WaDailySummaryFormatter::format('2026-05-21', $meetings));
        $this->assertStringContainsString('21 May 23:30-00:30', WaDailySummaryFormatter::format('2026-05-22', $meetings));
    }

    public function testFormatWithoutMeetingsReturnsEmptyAgendaMessage(): void
    {
        $message = WaDailySummaryFormatter::format('2026-05-21', []);

        $this->assertStringContainsString('Tidak ada kegiatan terjadwal pada tanggal ini.', $message);
    }
}
