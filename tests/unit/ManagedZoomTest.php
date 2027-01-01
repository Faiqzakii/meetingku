<?php

use App\Database\Migrations\CreateZoomOperations;
use App\Libraries\ManagedZoom;
use App\Libraries\ZoomLibrary;
use App\Models\MeetingModel;
use CodeIgniter\Database\SQLite3\Connection;
use CodeIgniter\Database\SQLite3\Forge;
use CodeIgniter\Test\CIUnitTestCase;

require_once APPPATH . 'Database/Migrations/2026-12-09-000003_CreateZoomOperations.php';

/** @internal */
final class ManagedZoomTest extends CIUnitTestCase
{
    private const ZOOM_ID = '12345678901';
    private const OTHER_ZOOM_ID = '23456789012';

    private ?Connection $fixtureDb = null;
    private MeetingModel $meetings;
    private ManagedZoom $managed;
    private ZoomProviderFixture $provider;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('SQLite3 is required for managed Zoom integration tests.');
        }

        $this->fixtureDb = new Connection(['database' => ':memory:', 'DBPrefix' => 'test_', 'DBDebug' => true]);
        $this->fixtureDb->query(<<<'SQL'
            CREATE TABLE test_meeting (
                id INTEGER PRIMARY KEY AUTOINCREMENT, nama_keg TEXT, waktu_mulai TEXT, waktu_selesai TEXT,
                zoom_meeting_id TEXT, zoom_join_url TEXT, zoom_start_url TEXT, zoom_source_meeting_id INTEGER,
                start_token TEXT
            )
            SQL);
        (new CreateZoomOperations(new Forge($this->fixtureDb)))->up();
        $this->meetings = new MeetingModel($this->fixtureDb);
        $this->provider = new ZoomProviderFixture();
        $this->managed = new ManagedZoom($this->fixtureDb, $this->provider);
    }

    protected function tearDown(): void
    {
        $this->fixtureDb?->close();
        parent::tearDown();
    }

    public function testLostCreateResponseBlocksAnotherPostUntilOperatorConfirmsAbsence(): void
    {
        $booking = $this->booking();
        $this->provider->create = function (string $agenda): array {
            $operation = $this->managed->pending()[0];
            $this->assertNull($operation['zoom_id']);
            $this->assertStringContainsString($operation['marker'], $agenda);
            return ['status' => 'uncertain', 'error' => 'Lost response'];
        };
        $neverPersist = fn () => $this->fail('An unconfirmed create must not update the local booking.');

        $this->assertNull($this->createZoom($booking, $neverPersist));
        $operation = $this->managed->pending()[0];
        $this->assertFalse($this->managed->reconcile($operation['id'], 'retry'));
        $this->assertNull($this->createZoom($booking, $neverPersist));
        $this->assertSame(1, $this->provider->creates);

        $this->assertTrue($this->managed->reconcile($operation['id'], 'confirm-not-created'));
        $this->provider->create = static fn () => ['status' => 'rejected'];
        $this->assertNull($this->createZoom($booking, $neverPersist));
        $this->assertSame(2, $this->provider->creates);
        $this->assertSame([], $this->managed->pending());
    }

    public function testKnownCreateIdIsRecordedBeforePersistenceCanFail(): void
    {
        $booking = $this->booking(['start_token' => 'existing-token']);
        $this->provider->create = static fn () => ['status' => 'created', 'meeting' => [
            'id' => self::ZOOM_ID,
            'join_url' => 'https://zoom.us/j/' . self::ZOOM_ID,
            'start_url' => 'https://zoom.us/s/' . self::ZOOM_ID,
        ]];
        $result = $this->createZoom($booking, function (array $fields): bool {
            $this->assertSame(self::ZOOM_ID, $this->managed->pending()[0]['zoom_id']);
            $this->assertSame('existing-token', $fields['start_token']);
            $this->assertNull($fields['zoom_source_meeting_id']);
            return false;
        });

        $this->assertNull($result);
        $this->assertNull($this->meetings->find($booking['id'])['zoom_meeting_id']);
        $this->assertTrue($this->managed->reconcile($this->managed->pending()[0]['id'], 'retry'));
        $this->assertSame([self::ZOOM_ID], $this->provider->deletes);
        $this->assertSame([], $this->managed->pending());
    }

    public function testUncertainCreateRequiresMatchingProviderAgendaBeforeCleanup(): void
    {
        $booking = $this->booking();
        $this->provider->create = static fn () => ['status' => 'uncertain', 'error' => 'Lost response'];
        $this->assertNull($this->createZoom($booking, fn () => $this->fail()));
        $operation = $this->managed->pending()[0];
        $this->provider->remote = ['id' => self::ZOOM_ID, 'agenda' => 'Some other meeting'];
        $this->assertFalse($this->managed->reconcile($operation['id'], 'confirm-created', self::ZOOM_ID));
        $this->assertSame([], $this->provider->deletes);

        $this->provider->remote['agenda'] = "MeetingKu operation: {$operation['marker']}\nMeeting: An agenda";
        $this->assertTrue($this->managed->reconcile($operation['id'], 'confirm-created', self::ZOOM_ID));
        $this->assertSame([self::ZOOM_ID], $this->provider->deletes);
    }

    public function testPatchRetryUsesLatestScheduleAndDoesNotTouchAReplacement(): void
    {
        $booking = $this->managedBooking();
        $this->provider->patchSucceeds = false;
        $this->assertFalse($this->underLock($booking, fn () => $this->managed->sync($booking)));
        $intentId = $this->managed->pending()[0]['id'];
        $this->update($booking, ['nama_keg' => 'Latest name', 'waktu_mulai' => '2099-06-01 09:00:00']);
        $this->provider->patchSucceeds = true;

        $this->assertTrue($this->managed->reconcile($intentId, 'retry'));
        $this->assertSame([self::ZOOM_ID, [
            'topic' => 'Latest name', 'start_time' => '2099-06-01T09:00:00', 'duration' => 120, 'timezone' => 'Asia/Makassar',
        ]], $this->provider->patches[1]);

        $latest = $this->meetings->find($booking['id']);
        $this->underLock($latest, fn () => $this->managed->stageSync($latest));
        $this->update($booking, ['zoom_meeting_id' => self::OTHER_ZOOM_ID, 'zoom_start_url' => null]);
        $this->assertTrue($this->managed->reconcile($this->managed->pending()[0]['id'], 'retry'));
        $this->assertCount(2, $this->provider->patches);
    }

    public function testDeleteRetryRechecksSharingAndNeverDeletesManualZoom(): void
    {
        $manual = $this->booking([
            'zoom_meeting_id' => self::OTHER_ZOOM_ID,
            'zoom_join_url' => 'https://zoom.us/j/' . self::OTHER_ZOOM_ID,
            'zoom_start_url' => 'https://outside.example/s/' . self::OTHER_ZOOM_ID,
        ]);
        $this->underLock($manual, function () use ($manual): void {
            $this->fixtureDb->table('meeting')->where('id', $manual['id'])->delete();
            $this->assertTrue($this->managed->remove($manual));
        });
        $this->assertSame([], $this->managed->pending());
        $this->assertSame([], $this->provider->deletes);

        $booking = $this->managedBooking();
        $this->provider->deleteSucceeds = false;
        $this->underLock($booking, function () use ($booking): void {
            $this->assertTrue($this->fixtureDb->transBegin());
            $this->fixtureDb->table('meeting')->where('id', $booking['id'])->delete();
            $this->managed->stageRemove($booking);
            $this->assertSame([], $this->provider->deletes);
            $this->assertTrue($this->fixtureDb->transCommit());
            $this->assertFalse($this->managed->remove($booking));
        });
        $this->assertSame([self::ZOOM_ID], $this->provider->deletes);
        $this->assertSame('delete', $this->managed->pending()[0]['action']);

        $this->booking(['zoom_meeting_id' => self::ZOOM_ID]);
        $this->provider->deleteSucceeds = true;
        $this->assertTrue($this->managed->reconcile($this->managed->pending()[0]['id'], 'retry'));
        $this->assertSame([self::ZOOM_ID], $this->provider->deletes);
        $this->assertSame([], $this->managed->pending());
    }

    public function testOnlyStoredProviderHostLinksAuthorizeCleanup(): void
    {
        $join = 'https://us06web.zoom.us/j/' . self::ZOOM_ID;
        $host = $join . '?pwd=participant-password&zak=host-credential';
        foreach ([[$host, null, false], [$join, $join . '?pwd=participant-password', false], [$join, $host, true]] as [$joinUrl, $startUrl, $owned]) {
            $booking = $this->booking([
                'zoom_meeting_id' => self::ZOOM_ID,
                'zoom_join_url' => $joinUrl,
                'zoom_start_url' => $startUrl,
            ]);
            $this->underLock($booking, function () use ($booking): void {
                $this->fixtureDb->table('meeting')->where('id', $booking['id'])->delete();
                $this->assertTrue($this->managed->remove($booking));
            });
            $this->assertSame($owned ? [self::ZOOM_ID] : [], $this->provider->deletes);
        }
    }

    private function booking(array $changes = []): array
    {
        $this->fixtureDb->table('meeting')->insert($changes + [
            'nama_keg' => 'An agenda', 'waktu_mulai' => '2099-06-01 10:00:00', 'waktu_selesai' => '2099-06-01 11:00:00',
        ]);
        return $this->meetings->find($this->fixtureDb->insertID());
    }

    private function managedBooking(): array
    {
        return $this->booking([
            'zoom_meeting_id' => self::ZOOM_ID,
            'zoom_join_url' => 'https://zoom.us/j/' . self::ZOOM_ID,
            'zoom_start_url' => 'https://zoom.us/s/' . self::ZOOM_ID,
        ]);
    }

    private function createZoom(array $booking, Closure $persist): ?array
    {
        return $this->underLock($booking, fn () => $this->managed->create($booking, static fn (): bool => true, $persist));
    }

    private function underLock(array $booking, Closure $work): mixed
    {
        return $this->meetings->withZoomWrite($booking, null, $work);
    }

    private function update(array $booking, array $changes): void
    {
        $this->fixtureDb->table('meeting')->where('id', $booking['id'])->update($changes);
    }
}

final class ZoomProviderFixture extends ZoomLibrary
{
    public Closure $create;
    public int $creates = 0;
    public array $patches = [];
    public array $deletes = [];
    public ?array $remote = null;
    public bool $patchSucceeds = true;
    public bool $deleteSucceeds = true;

    public function __construct()
    {
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function createMeetingOutcome(string $topic, string $startTime, int $duration, string $agenda): array
    {
        $this->creates++;
        return ($this->create)($agenda);
    }

    public function updateMeeting(string $meetingId, array $data): bool
    {
        $this->patches[] = [$meetingId, $data];
        return $this->patchSucceeds;
    }

    public function deleteMeeting(string $meetingId): bool
    {
        $this->deletes[] = $meetingId;
        return $this->deleteSucceeds;
    }

    public function getMeeting(string $meetingId): ?array
    {
        return $this->remote;
    }
}
