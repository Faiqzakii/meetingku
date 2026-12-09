<?php

namespace App\Libraries;

final class MeetingNotice
{
    public static function groupId(): string
    {
        return trim((string) env('MEETING_NOTIFICATION_GROUP_ID', '120363425375670792@g.us'));
    }

    public static function isGroup(string $recipient): bool
    {
        return preg_match('/\A[0-9]+(?:-[0-9]+)?@g\.us\z/', $recipient) === 1;
    }

    public static function revision(array $meeting, string $kind = ''): string
    {
        $fields = [
            'pegawai_id', 'ruangan_id', 'nama_keg', 'waktu_mulai', 'waktu_selesai', 'jumlah_peserta', 'status',
        ];
        if ($kind !== 'edit_meeting' && $kind !== 'meeting_cancelled') {
            array_push($fields, 'zoom_meeting_id', 'zoom_source_meeting_id', 'zoom_join_url', 'zoom_start_url', 'start_token');
        }
        $values = [];
        foreach ($fields as $field) {
            $values[] = isset($meeting[$field]) ? (string) $meeting[$field] : null;
        }
        $facilities = self::facilities($meeting['fasilitas'] ?? null);
        sort($facilities, SORT_STRING);
        $values[] = $facilities;

        return hash('sha256', serialize($values));
    }

    public static function newMessage(array $meeting, array $room, ?array $employee): string
    {
        $start = strtotime($meeting['waktu_mulai']);
        $end = strtotime($meeting['waktu_selesai']);
        $place = ($room['nama_ruangan'] ?? '') . ' - ' . ($room['tipe'] ?? '');
        $endFormat = date('Y-m-d', $start) === date('Y-m-d', $end) ? 'H:i' : 'd M Y H:i';
        $time = date('d M Y H:i', $start) . ' - ' . date($endFormat, $end);
        $facilities = implode(', ', self::facilities($meeting['fasilitas'] ?? null));

        $header = $meeting['status'] === 'approved' ? 'Meeting telah disetujui' : 'Terdapat pengajuan meeting baru';
        $status = $meeting['status'] === 'approved' ? 'Disetujui' : 'Menunggu persetujuan';

        return "*[Meetingku]*\n{$header}\n\n"
            . '*Nama Kegiatan*: ' . $meeting['nama_keg'] . "\n"
            . "*Tempat*: {$place}\n"
            . '*Jumlah Peserta*: ' . ($meeting['jumlah_peserta'] ?? '') . "\n"
            . "*Waktu*: {$time}\n"
            . "*Status*: {$status}\n"
            . '*Fasilitas*: ' . ($facilities !== '' ? $facilities : '-') . "\n"
            . '*Oleh*: ' . ($employee['nama'] ?? '');
    }

    public static function scheduledAt(string $start, ?int $now = null): string
    {
        $now ??= time();
        $hMinusTwo = strtotime('-2 days', strtotime(date('Y-m-d 09:00:00', strtotime($start))));

        return date('Y-m-d H:i:s', max($now, $hMinusTwo));
    }

    private static function facilities(?string $value): array
    {
        $facilities = json_decode($value ?? '[]', true);

        return is_array($facilities) ? array_values(array_filter($facilities, 'is_string')) : [];
    }
}
