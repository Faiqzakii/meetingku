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
        if ($kind === 'meeting_handover') {
            return hash('sha256', serialize([
                $kind, (string) $meeting['id'], (string) $meeting['pegawai_id'], $meeting['handover_history'],
            ]));
        }
        if ($kind === 'meeting_zoom_link') {
            return hash('sha256', (string) ($meeting['zoom_join_url'] ?? ''));
        }

        return self::bookingRevision($meeting, $kind !== 'edit_meeting', !in_array($kind, ['edit_meeting', 'meeting_cancelled'], true));
    }

    public static function matchesRevision(array $meeting, string $kind, string $revision): bool
    {
        if (hash_equals(self::revision($meeting, $kind), $revision)) {
            return true;
        }
        if ($kind !== 'edit_meeting') {
            return false;
        }

        return in_array($revision, self::legacyEditRevisions($meeting), true);
    }

    public static function legacyEditRevisions(array $meeting): array
    {
        // Older edit notices included the approval status in their revision.
        return [
            self::bookingRevision(array_replace($meeting, ['status' => 'pending']), true, false),
            self::bookingRevision(array_replace($meeting, ['status' => 'approved']), true, false),
        ];
    }

    private static function bookingRevision(array $meeting, bool $includeStatus, bool $includeZoom): string
    {
        $fields = [
            'pegawai_id', 'ruangan_id', 'nama_keg', 'waktu_mulai', 'waktu_selesai', 'jumlah_peserta',
        ];
        if ($includeStatus) {
            $fields[] = 'status';
        }
        if ($includeZoom) {
            array_push($fields, 'zoom_meeting_id', 'zoom_source_meeting_id', 'zoom_join_url', 'zoom_start_url', 'start_token');
        }
        $values = [];
        foreach ($fields as $field) {
            $values[] = isset($meeting[$field]) ? (string) $meeting[$field] : null;
        }
        // Queued revisions predate list-only display and include string values from JSON objects.
        $decoded = json_decode($meeting['fasilitas'] ?? '[]', true);
        $facilities = is_array($decoded) ? array_filter($decoded, 'is_string') : [];
        sort($facilities, SORT_STRING);
        $values[] = $facilities;

        return hash('sha256', serialize($values));
    }

    public static function handoverMessage(array $meeting): string
    {
        return "*[Meetingku]*\nAnda menjadi penanggung jawab meeting. Periksa jadwal dan tautan terbaru di MeetingKu.\n\n"
            . '*Nama Kegiatan*: ' . $meeting['nama_keg'];
    }

    public static function zoomLinkMessage(array $meeting): string
    {
        return "*[Meetingku]*\nTautan Zoom meeting diperbarui.\n\n"
            . '*Nama Kegiatan*: ' . $meeting['nama_keg'] . "\n"
            . 'Cek detail meeting di MeetingKu sebelum bergabung.';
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
            . '*Oleh*: ' . ($employee['nama'] ?? '')
            . ($meeting['status'] === 'approved' && !empty($meeting['zoom_join_url'])
                ? "\n\nTautan Zoom tersedia di detail meeting di MeetingKu." : '');
    }

    public static function scheduledAt(string $start, ?int $now = null): string
    {
        $now ??= time();
        $hMinusTwo = strtotime('-2 days', strtotime(date('Y-m-d 09:00:00', strtotime($start))));

        return date('Y-m-d H:i:s', max($now, $hMinusTwo));
    }

    public static function facilities(?string $value): array
    {
        $facilities = json_decode($value ?? '[]');

        return is_array($facilities) ? array_values(array_filter($facilities, 'is_string')) : [];
    }
}
