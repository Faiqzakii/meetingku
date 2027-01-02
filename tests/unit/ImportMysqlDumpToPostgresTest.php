<?php

use App\Commands\ImportMysqlDumpToPostgres;
use App\Commands\WaQueueHold;
use CodeIgniter\CLI\Commands;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\StreamFilterTrait;
use Config\Database;
use Psr\Log\NullLogger;

/**
 * @internal
 */
final class ImportMysqlDumpToPostgresTest extends CIUnitTestCase
{
    use StreamFilterTrait;

    private function makeCommand(): ImportMysqlDumpToPostgres
    {
        return new ImportMysqlDumpToPostgres(new NullLogger(), new Commands(new NullLogger()));
    }

    public function testReplacementRequiresExplicitTablesAndVerifiedEmptyTables(): void
    {
        $this->withDump("INSERT INTO pegawai (id) VALUES (7);\n", function (string $file): void {
            $command = $this->makeCommand();
            $options = ['file' => $file, 'truncate' => null, 'dry-run' => null];
            $this->assertSame(EXIT_ERROR, $command->run($options));
            $this->assertStringContainsString('explicit --tables', $this->getStreamFilterBuffer());
            $this->resetStreamFilterBuffer();

            $options['tables'] = 'pegawai,ruangan';
            $this->assertSame(EXIT_ERROR, $command->run($options));
            $this->assertStringContainsString('No ruangan rows found', $this->getStreamFilterBuffer());
            $this->assertSame(EXIT_ERROR, $command->run($options + ['empty-tables' => 'pegawai,ruangan']));
            $this->assertSame(EXIT_SUCCESS, $command->run($options + ['empty-tables' => 'ruangan']));
            $this->assertStringContainsString('ruangan: 0 rows', $this->getStreamFilterBuffer());
        });
    }

    public function testRestorePlanPreservesEachInsertColumnListAndIgnoresRetiredApiKeys(): void
    {
        $this->withDump(<<<'SQL'
            INSERT INTO wa_api_keys VALUES (42, 'discarded');
            INSERT INTO pegawai (id, nama) VALUES (9, 'First');
            INSERT INTO pegawai (nama, id) VALUES ('Second', 10);
            SQL, function (string $file): void {
            $plan = new ReflectionMethod($this->makeCommand(), 'planImport');
            $this->assertSame([
                'pegawai' => [
                    ['columns' => ['id', 'nama'], 'rows' => [[9, 'First']]],
                    ['columns' => ['nama', 'id'], 'rows' => [['Second', 10]]],
                ],
            ], $plan->invoke($this->makeCommand(), $file, ['pegawai'], [], false));
        });
    }

    public function testRejectsTruncatedInsertEvenAfterValidRows(): void
    {
        $this->withDump("INSERT INTO pegawai (id) VALUES (9);\nINSERT INTO pegawai (id) VALUES (10", function (string $file): void {
            $this->assertSame(EXIT_ERROR, $this->makeCommand()->run(['file' => $file, 'tables' => 'pegawai', 'dry-run' => null]));
            $this->assertStringContainsString('ended while reading', $this->getStreamFilterBuffer());
        });
    }

    public function testMeetingSnapshotCannotDiscardUnresolvedSourceZoomIntents(): void
    {
        $this->withDump(<<<'SQL'
            INSERT INTO meeting (id) VALUES (9);
            INSERT INTO zoom_operations (id, meeting_id) VALUES (42, 9);
            SQL, function (string $file): void {
            $this->assertSame(EXIT_ERROR, $this->makeCommand()->run(['file' => $file, 'tables' => 'meeting', 'dry-run' => null]));
            $this->assertStringContainsString('Resolve the source operations', $this->getStreamFilterBuffer());
        });
    }

    public function testRejectsReservationThatDoesNotReferenceItsRestoredSummary(): void
    {
        $this->withDump(<<<'SQL'
            INSERT INTO wa_message_queue (id, message, summary_date) VALUES (9, 'Agenda', '2026-12-10'), (10, 'Non-summary', NULL);
            INSERT INTO wa_daily_summary_runs (send_day, queue_id) VALUES ('2026-12-09', 10);
            SQL, function (string $file): void {
            $command = $this->makeCommand();
            $options = ['file' => $file, 'dry-run' => null];
            $this->assertSame(EXIT_ERROR, $command->run($options + ['tables' => 'wa_message_queue']));
            $this->assertStringContainsString('wa_message_queue and wa_daily_summary_runs together', $this->getStreamFilterBuffer());
            $this->resetStreamFilterBuffer();

            $this->assertSame(EXIT_ERROR, $command->run($options + ['tables' => 'wa_message_queue,wa_daily_summary_runs']));
            $this->assertStringContainsString('Invalid summary reservation', $this->getStreamFilterBuffer());
        });
    }

    public function testReconstructsOnlyARealLegacySendDay(): void
    {
        $tables = ['wa_settings', 'wa_message_queue', 'wa_daily_summary_runs'];
        $sql = <<<'SQL'
            INSERT INTO wa_settings (`key`, value) VALUES ('wa_daily_summary_last_date', '%s');
            INSERT INTO wa_message_queue (id, message) VALUES (9, '📋 Agenda kegiatan besok\nKamis, 10 Desember 2026');
            SQL;
        $plan = new ReflectionMethod($this->makeCommand(), 'planImport');
        $this->withDump(sprintf($sql, '2026-12-09'), function (string $file) use ($plan, $tables): void {
            $selected = $plan->invoke($this->makeCommand(), $file, $tables, [], true);
            $this->assertSame([['columns' => ['send_day', 'queue_id'], 'rows' => [['2026-12-09', 0]]]],
                $selected['wa_daily_summary_runs']);
        });
        $this->withDump(sprintf($sql, '2026-02-29'), function (string $file) use ($plan, $tables): void {
            $this->expectExceptionMessage('The legacy daily summary marker is invalid');
            $plan->invoke($this->makeCommand(), $file, $tables, [], true);
        });
    }

    private function withDump(string $sql, callable $exercise): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mysql-restore-');
        $this->assertNotFalse($file);
        try {
            $this->assertSame(strlen($sql), file_put_contents($file, $sql));
            $exercise($file);
        } finally {
            unlink($file);
        }
    }

    public function testLocalPostgresRestoreUsesOnlyTheConfiguredSchemaAndHoldsReplay(): void
    {
        $name = getenv('MEETINGKU_TEST_PG_DATABASE');
        $user = getenv('MEETINGKU_TEST_PG_USER');
        if (!extension_loaded('pdo_pgsql') || !$name || !$user) {
            $this->markTestSkipped('Set MEETINGKU_TEST_PG_DATABASE and MEETINGKU_TEST_PG_USER to use a loopback PostgreSQL fixture.');
        }

        $this->assertDoesNotMatchRegularExpression('/[;\x00]/', $name);
        $port = (int) (getenv('MEETINGKU_TEST_PG_PORT') ?: 5432);
        $password = (string) getenv('MEETINGKU_TEST_PG_PASSWORD');
        $pdo = new PDO("pgsql:host=127.0.0.1;port={$port};dbname={$name}", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $schema = 'restore_' . bin2hex(random_bytes(6));
        $shadow = $schema . '_shadow';
        $pdo->exec("CREATE SCHEMA {$schema}");
        try {
            $pdo->exec("CREATE SCHEMA {$shadow}");
            $pdo->exec("CREATE TABLE {$shadow}.fixture_pegawai (id BIGSERIAL PRIMARY KEY, aktif TEXT)");
            $pdo->exec("INSERT INTO {$shadow}.fixture_pegawai (aktif) VALUES ('untouched')");
            $pdo->exec("CREATE TABLE {$schema}.fixture_pegawai (id BIGSERIAL PRIMARY KEY, aktif BOOLEAN)");
            $pdo->exec("CREATE TABLE {$schema}.fixture_ruangan (id BIGSERIAL PRIMARY KEY)");
            $pdo->exec("INSERT INTO {$schema}.fixture_ruangan DEFAULT VALUES");
            $pdo->exec("CREATE TABLE {$schema}.fixture_wa_message_queue (id BIGSERIAL PRIMARY KEY, message TEXT, status TEXT,
                claim_token TEXT, last_error TEXT, summary_date DATE, meta_pegawai_id BIGINT, meta_revision VARCHAR(64))");
            $pdo->exec("CREATE TABLE {$schema}.fixture_wa_daily_summary_runs (send_day DATE PRIMARY KEY, queue_id BIGINT)");

            $config = new class extends Database {
                public array $restoreFixture;
            };
            $config->restoreFixture = [
                'hostname' => '127.0.0.1', 'port' => $port, 'database' => $name, 'username' => $user, 'password' => $password,
                'DBDriver' => 'Postgre', 'DBPrefix' => 'fixture_', 'schema' => $schema,
            ];
            Factories::injectMock('config', Database::class, $config);
            $command = $this->makeCommand();
            $options = ['group' => 'restoreFixture', 'truncate' => null];
            $this->withDump(<<<'SQL'
                INSERT INTO pegawai (id, aktif) VALUES (20, 1);
                INSERT INTO pegawai (aktif, id) VALUES (0, 21);
                INSERT INTO wa_message_queue (id, message, status, claim_token, last_error, summary_date) VALUES
                    (30, '📋 Agenda kegiatan besok\nKamis, 10 Desember 2026', 'pending', NULL, NULL, NULL),
                    (31, 'Regular message', 'processing', 'active-claim', 'network error', NULL),
                    (32, 'Sent message', 'sent', NULL, NULL, NULL);
                INSERT INTO wa_daily_summary_runs (send_day, queue_id) VALUES ('2026-12-09', 30);
                SQL, function (string $file) use ($command, $options): void {
                $this->assertSame(EXIT_SUCCESS, $command->run($options + [
                    'file' => $file,
                    'tables' => 'pegawai,ruangan,wa_message_queue,wa_daily_summary_runs',
                    'empty-tables' => 'ruangan',
                ]), $this->getStreamFilterBuffer());
                $this->assertStringContainsString('Imported 6 rows', $this->getStreamFilterBuffer());
                $this->assertStringContainsString('Held 2 WhatsApp queue rows', $this->getStreamFilterBuffer());
            });
            $this->assertSame(['20:true', '21:false'], $pdo->query("SELECT id || ':' || aktif::text FROM {$schema}.fixture_pegawai ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
            $this->assertSame('untouched', $pdo->query("SELECT aktif FROM {$shadow}.fixture_pegawai")->fetchColumn());
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM {$schema}.fixture_ruangan")->fetchColumn());
            $this->assertSame(['needs_review', 'needs_review', 'sent'], $pdo->query("SELECT status FROM {$schema}.fixture_wa_message_queue ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
            $this->assertSame(WaQueueHold::PROCESSING_REASON . "\nPrevious error: network error",
                $pdo->query("SELECT last_error FROM {$schema}.fixture_wa_message_queue WHERE id = 31")->fetchColumn());
            $this->assertNull($pdo->query("SELECT claim_token FROM {$schema}.fixture_wa_message_queue WHERE id = 31")->fetchColumn());
            $this->assertSame(30, (int) $pdo->query("SELECT queue_id FROM {$schema}.fixture_wa_daily_summary_runs")->fetchColumn());

            $this->withDump("INSERT INTO pegawai (id, aktif) VALUES (1, 1), (1, 0);\n", function (string $file) use ($command, $options): void {
                $this->assertSame(EXIT_ERROR, $command->run($options + ['file' => $file, 'tables' => 'pegawai']));
            });
            $this->assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM {$schema}.fixture_pegawai")->fetchColumn());

            $settings = "{$schema}.fixture_sso_settings";
            $pdo->exec("CREATE TABLE {$settings} (emergency_pegawai_id BIGINT, enabled SMALLINT, auto_create SMALLINT, "
                . 'sync_identity SMALLINT, unit_auto_link SMALLINT, unit_auto_create SMALLINT)');
            $pdo->exec("INSERT INTO {$settings} VALUES (20, 0, 0, 0, 0, 0)");
            $pdo->exec("CREATE TABLE {$shadow}.fixture_sso_settings AS SELECT * FROM {$settings}");
            $this->withDump("INSERT INTO pegawai (id, aktif) VALUES (20, 0);\n", function (string $file) use ($command, $options, $pdo, $settings, $schema): void {
                $params = $options + ['file' => $file, 'tables' => 'pegawai'];
                $this->assertSame(EXIT_SUCCESS, $command->run($params + ['dry-run' => null]));
                foreach (['20, 0, 0, 0, 0, 0', 'NULL, 1, 0, 0, 0, 0', 'NULL, 0, 1, 0, 0, 0',
                    'NULL, 0, 0, 1, 0, 0', 'NULL, 0, 0, 0, 1, 0', 'NULL, 0, 0, 0, 0, 1'] as $values) {
                    $pdo->exec("UPDATE {$settings} SET (emergency_pegawai_id, enabled, auto_create, sync_identity, "
                        . "unit_auto_link, unit_auto_create) = ({$values})");
                    $before = $pdo->query("SELECT * FROM {$settings}")->fetch();
                    $this->resetStreamFilterBuffer();
                    $this->assertSame(EXIT_ERROR, $command->run($params));
                    $this->assertStringContainsString('emergency account', $this->getStreamFilterBuffer());
                    $this->assertSame($before, $pdo->query("SELECT * FROM {$settings}")->fetch());
                    $this->assertSame(['20:true', '21:false'], $pdo->query("SELECT id || ':' || aktif::text FROM {$schema}.fixture_pegawai ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
                }
            });
            $pdo->exec("UPDATE {$settings} SET unit_auto_create = 0");
            $this->withDump("INSERT INTO pegawai (id, aktif) VALUES (20, 1), (21, 1);\n", function (string $file) use ($command, $options): void {
                $this->assertSame(EXIT_SUCCESS, $command->run($options + ['file' => $file, 'tables' => 'pegawai']), $this->getStreamFilterBuffer());
            });
            $this->withDump("INSERT INTO pegawai (id, aktif) VALUES (19, 1);\n", function (string $file) use ($command, $options, $pdo, $schema, $settings): void {
                $params = ['file' => $file, 'tables' => 'pegawai', 'group' => $options['group']];
                $pdo->exec("UPDATE {$settings} SET emergency_pegawai_id = 19");
                $this->resetStreamFilterBuffer();
                $this->assertSame(EXIT_ERROR, $command->run($params));
                $this->assertStringContainsString('emergency account', $this->getStreamFilterBuffer());
                $this->assertFalse($pdo->query("SELECT id FROM {$schema}.fixture_pegawai WHERE id = 19")->fetchColumn());
                $pdo->exec("UPDATE {$settings} SET emergency_pegawai_id = 20, enabled = 1");
                $this->assertSame(EXIT_SUCCESS, $command->run($params), $this->getStreamFilterBuffer());
                $this->assertSame(19, (int) $pdo->query("SELECT id FROM {$schema}.fixture_pegawai WHERE id = 19")->fetchColumn());
            });

            $pdo->exec("UPDATE {$settings} SET emergency_pegawai_id = NULL, enabled = 0");
            $pdo->exec("CREATE TABLE {$schema}.untouched_child (id BIGINT REFERENCES {$schema}.fixture_pegawai(id))");
            $pdo->exec("INSERT INTO {$schema}.untouched_child VALUES (20)");
            $this->withDump("INSERT INTO pegawai (id, aktif) VALUES (99, 1);\n", function (string $file) use ($command, $options): void {
                $this->assertSame(EXIT_ERROR, $command->run($options + ['file' => $file, 'tables' => 'pegawai']));
            });
            $this->assertSame(20, (int) $pdo->query("SELECT id FROM {$schema}.untouched_child")->fetchColumn());
            $this->assertSame(22, (int) $pdo->query("INSERT INTO {$schema}.fixture_pegawai DEFAULT VALUES RETURNING id")->fetchColumn());
            $this->assertSame(2, (int) $pdo->query("INSERT INTO {$shadow}.fixture_pegawai DEFAULT VALUES RETURNING id")->fetchColumn());

            $pdo->exec("UPDATE {$settings} SET emergency_pegawai_id = 20, enabled = 1");
            $pdo->exec("CREATE TABLE {$schema}.fixture_meeting (id BIGSERIAL PRIMARY KEY, pegawai_id BIGINT)");
            $pdo->exec("INSERT INTO {$schema}.fixture_meeting (id) VALUES (9)");
            $pdo->exec("CREATE TABLE {$schema}.fixture_zoom_operations (meeting_id BIGINT)");
            $pdo->exec("CREATE TABLE {$shadow}.fixture_zoom_operations (meeting_id BIGINT)");
            $pdo->exec("INSERT INTO {$schema}.fixture_zoom_operations VALUES (9)");
            $pdo->exec("INSERT INTO {$shadow}.fixture_zoom_operations VALUES (9)");
            $this->withDump("INSERT INTO meeting (id, pegawai_id) VALUES (10, 20);\n", function (string $file) use ($command, $options, $pdo, $schema): void {
                $params = $options + ['file' => $file, 'tables' => 'meeting'];
                $this->resetStreamFilterBuffer();
                $this->assertSame(EXIT_ERROR, $command->run($params));
                $this->assertStringContainsString('Resolve the target Zoom operations', $this->getStreamFilterBuffer());
                $this->assertSame(9, (int) $pdo->query("SELECT id FROM {$schema}.fixture_meeting")->fetchColumn());
                $pdo->exec("DROP TABLE {$schema}.fixture_zoom_operations");
                $this->assertSame(EXIT_SUCCESS, $command->run($params), $this->getStreamFilterBuffer());
                $this->assertSame(10, (int) $pdo->query("SELECT id FROM {$schema}.fixture_meeting")->fetchColumn());
            });

            $pdo->exec("ALTER TABLE {$schema}.fixture_meeting ADD COLUMN created_by BIGINT, ADD COLUMN handover_history TEXT");
            $this->withDump(<<<'SQL'
                INSERT INTO meeting (`pegawai_id`, `id`) VALUES (21, 11), (NULL, 12);
                INSERT INTO meeting (id, created_by, pegawai_id, handover_history) VALUES (13, 19, 21, '[{"from_id":19}]'), (14, NULL, 20, '[]');
                INSERT INTO meeting (id, pegawai_id) VALUES (15, 20);
                INSERT INTO meeting (id) VALUES (16);
                SQL, function (string $file) use ($command, $options): void {
                $this->assertSame(EXIT_SUCCESS, $command->run([
                    'file' => $file, 'group' => $options['group'], 'tables' => 'meeting',
                ]), $this->getStreamFilterBuffer());
            });
            $this->assertSame([
                ['10', '20', null, null],
                ['11', '21', '21', null],
                ['12', null, null, null],
                ['13', '21', '19', '[{"from_id":19}]'],
                ['14', '20', null, '[]'],
                ['15', '20', '20', null],
                ['16', null, null, null],
            ], $pdo->query("SELECT id::text, pegawai_id::text, created_by::text, handover_history
                FROM {$schema}.fixture_meeting ORDER BY fixture_meeting.id")->fetchAll(PDO::FETCH_NUM));
        } finally {
            $pdo->exec("DROP SCHEMA IF EXISTS {$shadow} CASCADE");
            $pdo->exec("DROP SCHEMA {$schema} CASCADE");
        }
    }

    public function testParseInsertStatementRemovesLegacyQueueKeyWithoutChangingHistory(): void
    {
        $command = $this->makeCommand();
        $method = new ReflectionMethod($command, 'parseInsertStatement');
        $method->setAccessible(true);

        $parsed = $method->invoke($command, "INSERT INTO `wa_message_queue` (`id`, `api_key_id`, `message`, `status`, `attempts`, `sent_at`) VALUES (1, 42, 'First', 'sent', 2, '2026-10-22 10:00:00'), (2, NULL, 'Second', 'pending', 0, NULL);");

        $this->assertSame('wa_message_queue', $parsed['table']);
        $this->assertSame(['id', 'message', 'status', 'attempts', 'sent_at'], $parsed['columns']);
        $this->assertSame([
            [1, 'First', 'sent', 2, '2026-10-22 10:00:00'],
            [2, 'Second', 'pending', 0, null],
        ], $parsed['rows']);
    }

    public function testParseInsertStatementPreservesCurrentQueueAndOtherTableColumns(): void
    {
        $command = $this->makeCommand();
        $method = new ReflectionMethod($command, 'parseInsertStatement');
        $method->setAccessible(true);

        $this->assertSame([
            'table' => 'wa_message_queue',
            'columns' => ['id', 'message'],
            'rows' => [[1, 'Current']],
        ], $method->invoke($command, "INSERT INTO `wa_message_queue` (`id`, `message`) VALUES (1, 'Current');"));
        $this->assertSame([
            'table' => 'other_table',
            'columns' => ['id', 'api_key_id'],
            'rows' => [[1, 42]],
        ], $method->invoke($command, 'INSERT INTO `other_table` (`id`, `api_key_id`) VALUES (1, 42);'));
    }

    public function testNormalizeRowConvertsMysqlBooleanIntegers(): void
    {
        $command = $this->makeCommand();
        $method  = new ReflectionMethod($command, 'normalizeRow');
        $method->setAccessible(true);

        $columns = ['id', 'nama_ruangan', 'is_active', 'is_admin'];
        $types   = [
            'id'           => 'integer',
            'nama_ruangan' => 'character varying',
            'is_active'    => 'boolean',
            'is_admin'     => 'boolean',
        ];

        $row = $method->invoke($command, $columns, [1, 'Aula', 1, 0], $types);

        $this->assertSame([1, 'Aula', 't', 'f'], $row);
    }

    public function testNormalizeRowConvertsZeroDatesToNull(): void
    {
        $command = $this->makeCommand();
        $method  = new ReflectionMethod($command, 'normalizeRow');
        $method->setAccessible(true);

        $columns = ['id', 'created_at', 'updated_at'];
        $types   = [
            'id'         => 'integer',
            'created_at' => 'timestamp without time zone',
            'updated_at' => 'timestamp without time zone',
        ];

        $row = $method->invoke($command, $columns, [1, '0000-00-00', '0000-00-00 00:00:00'], $types);

        $this->assertSame([1, null, null], $row);
    }

    public function testNormalizeRowEmptyStringInNonTextColumnBecomesNull(): void
    {
        $command = $this->makeCommand();
        $method  = new ReflectionMethod($command, 'normalizeRow');
        $method->setAccessible(true);

        $columns = ['id', 'is_admin', 'created_at'];
        $types   = [
            'id'         => 'integer',
            'is_admin'   => 'boolean',
            'created_at' => 'timestamp without time zone',
        ];

        $row = $method->invoke($command, $columns, [1, '', ''], $types);

        $this->assertSame([1, null, null], $row);
    }

    public function testParseValuesListStripsPaddingAroundQuotedValues(): void
    {
        $command = $this->makeCommand();
        $method  = new ReflectionMethod($command, 'parseValuesList');
        $method->setAccessible(true);

        // Mimic phpMyAdmin output where commas have padding spaces around quoted values.
        $values = "(6, 'Admin', '123456789123456789', '6281252622621', 'admin', 1)";

        $rows = $method->invoke($command, $values);

        $this->assertCount(1, $rows);
        $this->assertSame([6, 'Admin', '123456789123456789', '6281252622621', 'admin', 1], $rows[0]);
        $this->assertSame(18, strlen($rows[0][2]));
    }

    public function testParseValuesListPreservesEscapedSingleQuoteInsideString(): void
    {
        $command = $this->makeCommand();
        $method  = new ReflectionMethod($command, 'parseValuesList');
        $method->setAccessible(true);

        // Backslash-escaped single quote, as produced by mysqldump.
        $values = "(19, 'Ferika Ainun Nisa\\', S.Tr.Stat.', '199803312019122001')";

        $rows = $method->invoke($command, $values);

        $this->assertCount(1, $rows);
        $this->assertSame(19, $rows[0][0]);
        $this->assertSame("Ferika Ainun Nisa', S.Tr.Stat.", $rows[0][1]);
        $this->assertSame('199803312019122001', $rows[0][2]);
    }
}