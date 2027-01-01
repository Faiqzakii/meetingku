<?php

namespace App\Libraries;

use App\Models\MeetingModel;
use Closure;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

final class ManagedZoom
{
    private const TIMEZONE = 'Asia/Makassar';

    private BaseConnection $db;
    private MeetingModel $meetings;
    private ZoomLibrary $zoom;

    public function __construct(?BaseConnection $db = null, ?ZoomLibrary $zoom = null)
    {
        $this->db = $db ?? Database::connect();
        $this->meetings = new MeetingModel($this->db);
        $this->zoom = $zoom ?? new ZoomLibrary();
    }

    /** Call under the booking lock, outside any transaction spanning provider calls. */
    public function create(array $meeting, Closure $authorize, Closure $persist): ?array
    {
        $this->requireCommittedIntent();

        $meetingId = (int) $meeting['id'];
        $key = 'create:' . $meetingId;
        if (!$this->zoom->isEnabled() || $this->operation($key) !== null) {
            return null;
        }

        $schedule = $this->schedule($meeting);
        $intent = $this->meetings->writeBooking(function () use ($authorize, $key, $meetingId): array|false {
            if (!$authorize()) {
                return false;
            }
            return $this->record($key, 'create', $meetingId, [
                'marker' => bin2hex(random_bytes(16)),
                'last_error' => 'Create outcome unknown. Verify in Zoom before clearing this operation.',
            ]);
        });
        if ($intent === false) {
            return null;
        }
        $outcome = $this->zoom->createMeetingOutcome(
            $schedule['topic'],
            $schedule['start_time'],
            $schedule['duration'],
            $this->agendaMarker($intent) . "\nMeeting: " . $schedule['topic'],
        );
        if ($outcome['status'] === 'rejected') {
            $this->complete($intent);
            return null;
        }
        if ($outcome['status'] !== 'created') {
            $this->setResult($intent, ['last_error' => $outcome['error']]);
            return null;
        }

        $remote = $outcome['meeting'];
        $this->recordCreatedId($intent, $remote['id']);
        if (empty($remote['join_url']) || empty($remote['start_url'])) {
            return null;
        }

        $fields = [
            'zoom_meeting_id' => $remote['id'],
            'zoom_join_url' => $remote['join_url'],
            'zoom_start_url' => $remote['start_url'],
            'zoom_source_meeting_id' => null,
        ];
        if (isset($meeting['start_token'])) {
            $fields['start_token'] = $meeting['start_token'];
        }
        // Revocation during the provider call must leave the recorded Zoom ID for reconciliation.
        $saved = $this->meetings->withZoomLocks($meetingId, [$remote['id']], fn (): bool =>
            $this->meetings->writeBooking(fn (): bool => $authorize() && $persist($fields)));
        if (!$saved) {
            return null;
        }

        $this->complete($intent);
        return $fields;
    }

    public function stageSync(array $meeting): ?array
    {
        if (!self::isManagedRoot($meeting) || $this->meetings->hasOtherZoomBookings($meeting)) {
            return null;
        }

        $meetingId = (int) $meeting['id'];
        $key = 'patch:' . $meetingId;
        $zoomId = (string) $meeting['zoom_meeting_id'];
        $intent = $this->operation($key);
        if ($intent === null) {
            return $this->record($key, 'patch', $meetingId, ['zoom_id' => $zoomId]);
        }
        if ((string) $intent['zoom_id'] !== $zoomId) {
            $this->setResult($intent, ['zoom_id' => $zoomId, 'last_error' => null]);
            $intent['zoom_id'] = $zoomId;
        }

        return $intent;
    }

    public function sync(array $meeting): bool
    {
        $this->requireCommittedIntent();
        $intent = $this->stageSync($meeting);

        return $intent === null || $this->syncCurrent($intent);
    }

    public function stageRemove(array $detached): ?array
    {
        if (!self::isManagedRoot($detached)) {
            return null;
        }

        $zoomId = (string) $detached['zoom_meeting_id'];
        $key = 'delete:' . $zoomId;
        $intent = $this->operation($key);
        if ($intent !== null || $this->hasReferences($zoomId)) {
            return $intent;
        }

        return $this->record($key, 'delete', (int) $detached['id'], ['zoom_id' => $zoomId]);
    }

    public function remove(array $detached): bool
    {
        $this->requireCommittedIntent();
        $intent = $this->stageRemove($detached);

        return $intent === null || $this->deleteUnreferenced($intent);
    }

    public function pending(int $after = 0): array
    {
        return $this->operations()->select('id, action, meeting_id, zoom_id, marker, created_at, last_error')
            ->where('id >', $after)->orderBy('id')->get(50)->getResultArray();
    }

    public function reconcile(int $id, string $action, ?string $zoomId = null): bool
    {
        $this->requireCommittedIntent();

        if ($action === 'confirm-created' && !preg_match('/\A\d{9,15}\z/', $zoomId ?? '')) {
            return false;
        }

        $intent = $this->operations()->where('id', $id)->get()->getRowArray();
        if ($intent === null) {
            return false;
        }

        $lockId = $intent['zoom_id'] ?? $zoomId;
        return $this->meetings->withZoomLocks((int) $intent['meeting_id'], $lockId === null ? [] : [$lockId], function () use ($id, $intent, $action, $zoomId): bool {
            if ($this->operations()->where('id', $id)->get()->getRowArray() !== $intent) {
                return false;
            }
            if ($action === 'retry') {
                return match ($intent['action']) {
                    'patch' => $this->syncCurrent($intent),
                    'create', 'delete' => $intent['zoom_id'] !== null && $this->deleteUnreferenced($intent),
                };
            }
            if ($intent['action'] !== 'create' || $intent['zoom_id'] !== null) {
                return false;
            }
            if ($action === 'confirm-not-created') {
                return $this->complete($intent);
            }
            if ($action !== 'confirm-created' || !$this->zoom->isEnabled()) {
                return false;
            }

            $remote = $this->zoom->getMeeting($zoomId);
            $agenda = $remote['agenda'] ?? '';
            $firstLine = substr($agenda, 0, strcspn($agenda, "\r\n"));
            if (($remote['id'] ?? null) !== $zoomId || $firstLine !== $this->agendaMarker($intent)) {
                return false;
            }

            $this->recordCreatedId($intent, $zoomId);
            $intent['zoom_id'] = $zoomId;
            return $this->deleteUnreferenced($intent);
        });
    }

    private function syncCurrent(array $intent): bool
    {
        $current = $this->meetings->find($intent['meeting_id']);
        if ($current === null || (string) $current['zoom_meeting_id'] !== (string) $intent['zoom_id']
            || !self::isManagedRoot($current) || $this->meetings->hasOtherZoomBookings($current)) {
            return $this->complete($intent);
        }

        if (!$this->zoom->isEnabled() || !$this->zoom->updateMeeting($intent['zoom_id'], $this->schedule($current))) {
            $this->setResult($intent, ['last_error' => 'Zoom update not confirmed. Retry to apply the current booking.']);
            return false;
        }

        return $this->complete($intent);
    }

    private function deleteUnreferenced(array $intent): bool
    {
        if ($this->hasReferences($intent['zoom_id'])) {
            return $this->complete($intent);
        }

        if (!$this->zoom->isEnabled() || !$this->zoom->deleteMeeting($intent['zoom_id'])) {
            $this->setResult($intent, ['last_error' => 'Zoom deletion not confirmed. Retry to check and clean up the meeting.']);
            return false;
        }

        return $this->complete($intent);
    }

    public static function isManagedRoot(array $meeting): bool
    {
        $zoomId = (string) ($meeting['zoom_meeting_id'] ?? '');
        if (!preg_match('/\A\d{9,15}\z/', $zoomId)
            || !empty($meeting['zoom_source_meeting_id']) || empty($meeting['zoom_start_url'])) {
            return false;
        }

        // Check only the stored host URL; user-entered Zoom links are join-only.
        $url = parse_url($meeting['zoom_start_url']);
        if (strcasecmp($url['scheme'] ?? '', 'https') !== 0
            || preg_match('/(?:\A|\.)zoom\.us\z/i', $url['host'] ?? '') !== 1) {
            return false;
        }

        $path = rtrim($url['path'] ?? '', '/');
        if ($path === '/s/' . $zoomId) {
            return true;
        }
        if ($path !== '/j/' . $zoomId) {
            return false;
        }

        parse_str($url['query'] ?? '', $query);
        return is_string($query['zak'] ?? null) && $query['zak'] !== '';
    }

    private function hasReferences(string $zoomId): bool
    {
        return $this->db->table('meeting')->select('id')->where('zoom_meeting_id', $zoomId)->get(1)->getRowArray() !== null;
    }

    private function schedule(array $meeting): array
    {
        $timezone = new DateTimeZone(self::TIMEZONE);
        $start = new DateTimeImmutable($meeting['waktu_mulai'], $timezone);
        $end = new DateTimeImmutable($meeting['waktu_selesai'], $timezone);

        return [
            'topic' => $meeting['nama_keg'],
            'start_time' => $start->format('Y-m-d\TH:i:s'),
            'duration' => max(30, (int) round(($end->getTimestamp() - $start->getTimestamp()) / 60)),
            'timezone' => self::TIMEZONE,
        ];
    }

    private function agendaMarker(array $intent): string
    {
        return 'MeetingKu operation: ' . $intent['marker'];
    }

    private function recordCreatedId(array $intent, string $zoomId): void
    {
        $this->setResult($intent, [
            'zoom_id' => $zoomId,
            'last_error' => 'Zoom meeting created; local persistence not confirmed.',
        ]);
    }

    private function requireCommittedIntent(): void
    {
        if ($this->db->transDepth !== 0) {
            throw new RuntimeException('Commit the Zoom operation before contacting the provider.');
        }
    }

    private function operations(): BaseBuilder
    {
        return $this->db->table('zoom_operations');
    }

    private function operation(string $key): ?array
    {
        return $this->operations()->where('operation_key', $key)->get()->getRowArray();
    }

    private function record(string $key, string $action, int $meetingId, array $data): array
    {
        $data += ['operation_key' => $key, 'action' => $action, 'meeting_id' => $meetingId, 'created_at' => gmdate('Y-m-d H:i:s')];
        if (!$this->operations()->insert($data)) {
            throw new RuntimeException('Could not record the Zoom operation.');
        }

        return ['id' => $this->db->insertID()] + $data;
    }

    private function setResult(array $intent, array $data): void
    {
        if (!$this->operations()->where('id', $intent['id'])->update($data)) {
            throw new RuntimeException('Could not save the Zoom operation result.');
        }
    }

    private function complete(array $intent): bool
    {
        if (!$this->operations()->where('id', $intent['id'])->delete()) {
            throw new RuntimeException('Could not clear the completed Zoom operation.');
        }

        return true;
    }
}
