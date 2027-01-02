<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database as DatabaseConfig;
use PDO;
use RuntimeException;
use Throwable;

class ImportMysqlDumpToPostgres extends BaseCommand
{
    protected $group = 'Database';
    protected $name = 'db:import-mysql-dump';
    protected $description = 'Import MeetingKu data-only MySQL dump INSERT rows into the configured PostgreSQL database.';

    protected $usage = 'db:import-mysql-dump --file mysql-data.sql [--group default] [--tables a,b] [--empty-tables a,b] [--legacy-summary-runs] [--truncate] [--dry-run]';

    protected $options = [
        '--file' => 'MySQL data dump with complete INSERT column lists (mysqldump --complete-insert).',
        '--group' => 'Target database group from app/Config/Database.php and .env. Default: current defaultGroup.',
        '--tables' => 'Comma-separated table set. Required with --truncate; otherwise defaults to all supported tables.',
        '--empty-tables' => 'Selected tables verified empty on the source snapshot; INSERT absence alone is not evidence.',
        '--legacy-summary-runs' => 'Reconstruct a missing pre-reservation table from the validated legacy summary marker.',
        '--truncate' => 'Replace exactly the explicitly selected tables. No cascade. Stop all writers first.',
        '--dry-run' => 'Validate the dump and table set only; do not connect to PostgreSQL.',
    ];

    /** @var list<string> */
    private array $defaultTables = [
        'pegawai',
        'ruangan',
        'meeting',
        'wa_settings',
        'wa_message_queue',
        'wa_daily_summary_runs',
    ];

    private const QUEUE = 'wa_message_queue';
    private const RUNS = 'wa_daily_summary_runs';
    private const SETTINGS = 'wa_settings';
    private const MEETING = 'meeting';
    private const ZOOM_OPERATIONS = 'zoom_operations';
    private const LEGACY_MARKER = 'wa_daily_summary_last_date';

    public function run(array $params): int
    {
        $dumpFile = $params['file'] ?? '';
        if (!is_string($dumpFile) || !is_file($dumpFile) || !is_readable($dumpFile)) {
            CLI::error('Dump file is required and must be readable. Use --file /path/mysql-data.sql');

            return EXIT_ERROR;
        }

        $pdo = null;
        try {
            $truncate = array_key_exists('truncate', $params);
            if ($truncate && !array_key_exists('tables', $params)) {
                throw new RuntimeException('--truncate requires an explicit --tables set.');
            }
            $tables = array_key_exists('tables', $params)
                ? $this->parseTableOption($params['tables'], '--tables', $this->defaultTables)
                : $this->defaultTables;
            $emptyTables = array_key_exists('empty-tables', $params)
                ? $this->parseTableOption($params['empty-tables'], '--empty-tables', $tables)
                : [];
            $batches = $this->planImport($dumpFile, $tables, $emptyTables, array_key_exists('legacy-summary-runs', $params));
            $total = 0;
            foreach ($batches as $table => $statements) {
                $count = 0;
                foreach ($statements as $statement) {
                    $count += count($statement['rows']);
                }
                $total += $count;
                CLI::write("{$table}: {$count} rows");
            }
            if (array_key_exists('dry-run', $params)) {
                CLI::write('Dump validated. PostgreSQL target was not checked.', 'green');

                return EXIT_SUCCESS;
            }

            $database = config(DatabaseConfig::class);
            $group = array_key_exists('group', $params) ? $params['group'] : $database->defaultGroup;
            $target = is_string($group) ? ($database->{$group} ?? null) : null;
            if (!is_array($target) || ($target['DBDriver'] ?? '') !== 'Postgre') {
                throw new RuntimeException('Choose a configured Postgre database group with --group.');
            }
            $schema = $target['schema'] ?? '';
            if (!is_string($schema) || $schema === '' || $schema === '$user') {
                throw new RuntimeException('Set the database group schema to a concrete PostgreSQL schema name.');
            }
            $pdo = $this->createPostgresPdo($target);
            if ($pdo->query('SELECT pg_catalog.current_database()')->fetchColumn() !== $target['database']) {
                throw new RuntimeException('Connected PostgreSQL database does not match the configured target.');
            }
            [$inserted, $held] = $this->restore($pdo, $schema, (string) ($target['DBPrefix'] ?? ''), $batches, $total, $truncate);
        } catch (Throwable $e) {
            if ($pdo !== null && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }

        CLI::write("Imported {$inserted} rows into database group '{$group}', schema '{$schema}'.", 'green');
        if ($held > 0) {
            CLI::write("Held {$held} WhatsApp queue rows. Review them with wa:queue-reconcile before requeueing.");
        }

        return EXIT_SUCCESS;
    }

    /**
     * @param list<string> $allowed
     * @return list<string>
     */
    private function parseTableOption(mixed $value, string $option, array $allowed): array
    {
        $tables = is_string($value) ? array_map('trim', explode(',', $value)) : [''];
        if (array_diff($tables, $allowed) !== [] || count(array_unique($tables)) !== count($tables)) {
            throw new RuntimeException("{$option} must name distinct tables from: " . implode(', ', $allowed));
        }

        return $tables;
    }

    /**
     * @param list<string> $tables
     * @param list<string> $emptyTables
     * @return array<string, list<array{columns: list<string>, rows: list<list<mixed>>}>>
     */
    private function planImport(string $file, array $tables, array $emptyTables, bool $legacyRuns): array
    {
        $selected = array_fill_keys(array_intersect($this->defaultTables, $tables), []);
        $queueSelected = isset($selected[self::QUEUE]);
        if ($queueSelected !== isset($selected[self::RUNS])) {
            throw new RuntimeException('Import wa_message_queue and wa_daily_summary_runs together.');
        }
        if ($legacyRuns && (!$queueSelected || !isset($selected[self::SETTINGS]) || in_array(self::RUNS, $emptyTables, true))) {
            throw new RuntimeException('--legacy-summary-runs requires queue, reservations, and settings; do not declare the reservations empty.');
        }

        foreach ($this->readInsertStatements($file) as $sql) {
            if (preg_match('/\A\s*INSERT\s+INTO\s+(?:`([a-zA-Z0-9_]+)`|([a-zA-Z0-9_]+))(?=\s|\()/i', $sql, $matches, PREG_UNMATCHED_AS_NULL)) {
                $dumpTable = $matches[1] ?? $matches[2];
                if (strcasecmp($dumpTable, self::ZOOM_OPERATIONS) === 0 && isset($selected[self::MEETING])) {
                    throw new RuntimeException('The dump contains unresolved Zoom operations. Resolve the source operations before taking a meeting snapshot.');
                }
                if (!isset($selected[$dumpTable])) {
                    continue;
                }
            }
            $statement = $this->parseInsertStatement($sql);
            if ($statement === null) {
                throw new RuntimeException('Unsupported INSERT syntax; generate the dump with --complete-insert and without --insert-ignore or --replace.');
            }
            $table = $statement['table'];
            unset($statement['table']);
            $selected[$table][] = $statement;
        }

        foreach ($selected as $table => $statements) {
            $declaredEmpty = in_array($table, $emptyTables, true);
            if ($statements !== [] && ($declaredEmpty || ($table === self::RUNS && $legacyRuns))) {
                throw new RuntimeException("Dump contains {$table} rows contrary to the selected restore options.");
            }
            if ($statements === [] && !$declaredEmpty && !($table === self::RUNS && $legacyRuns)) {
                throw new RuntimeException("No {$table} rows found. Use --empty-tables only after verifying the source table was empty.");
            }
        }
        if ($queueSelected) {
            if ($legacyRuns) {
                $selected[self::RUNS] = $this->legacySummaryRuns($selected[self::SETTINGS], $selected[self::QUEUE]);
            }
            $this->validateSummaryRuns($selected[self::QUEUE], $selected[self::RUNS]);
        }

        return $selected;
    }

    private function legacySummaryRuns(array $settings, array $queue): array
    {
        $day = null;
        foreach ($settings as $batch) {
            foreach ($batch['rows'] as $row) {
                $fields = array_combine($batch['columns'], $row);
                if (($fields['key'] ?? null) !== self::LEGACY_MARKER) {
                    continue;
                }
                if ($day !== null || !$this->isDate($fields['value'] ?? null)) {
                    throw new RuntimeException('The legacy daily summary marker is invalid or duplicated.');
                }
                $day = $fields['value'];
            }
        }

        foreach ($queue as $batch) {
            if (array_intersect(['claim_token', 'summary_date', 'meta_revision', 'meta_pegawai_id'], $batch['columns']) !== []) {
                throw new RuntimeException('This queue dump is not from before summary reservations; restore its original reservations.');
            }
            foreach ($batch['rows'] as $row) {
                $fields = array_combine($batch['columns'], $row);
                if ($this->isSummary($fields) && $day === null) {
                    throw new RuntimeException('Legacy summaries are present without a validated send-day marker.');
                }
            }
        }

        return $day === null ? [] : [['columns' => ['send_day', 'queue_id'], 'rows' => [[$day, 0]]]];
    }

    private function validateSummaryRuns(array $queue, array $runs): void
    {
        $summaryIds = [];
        foreach ($queue as $batch) {
            foreach ($batch['rows'] as $row) {
                $fields = array_combine($batch['columns'], $row);
                if (!$this->isSummary($fields)) {
                    continue;
                }
                $id = filter_var($fields['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false) {
                    throw new RuntimeException('A summary row is missing its original queue ID.');
                }
                $summaryIds[$id] = true;
            }
        }
        if ($summaryIds !== [] && $runs === []) {
            throw new RuntimeException('The dump contains daily summaries but has no summary reservations.');
        }

        $sendDays = [];
        foreach ($runs as $batch) {
            foreach ($batch['rows'] as $row) {
                $fields = array_combine($batch['columns'], $row);
                $day = $fields['send_day'] ?? null;
                $id = filter_var($fields['queue_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if (!$this->isDate($day) || isset($sendDays[$day]) || $id === false || ($id !== 0 && !isset($summaryIds[$id]))) {
                    throw new RuntimeException('Invalid summary reservation: expected a unique send day with its restored summary queue ID or the legacy ID 0.');
                }
                $sendDays[$day] = true;
                unset($summaryIds[$id]);
            }
        }
    }

    private function isDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private function isSummary(array $fields): bool
    {
        return in_array($fields['meta_kind'] ?? null, ['daily_summary_auto', 'daily_summary_manual'], true)
            || !empty($fields['summary_date'])
            || preg_match('/\A📋 Agenda kegiatan(?: besok| hari ini)?\r?(?:\n|\z)/u', (string) ($fields['message'] ?? ''));
    }

    /**
     * @param array<string, list<array{columns: list<string>, rows: list<list<mixed>>}>> $batches
     * @return array{int, int} Inserted and held row counts
     */
    private function restore(PDO $pdo, string $schema, string $prefix, array $batches, int $expected, bool $truncate): array
    {
        $qualified = [];
        $quotedSchema = $this->quoteIdent($schema);
        foreach (array_keys($batches) as $table) {
            $qualified[$table] = $quotedSchema . '.' . $this->quoteIdent($prefix . $table);
        }
        $tableList = 'ONLY ' . implode(', ONLY ', $qualified);
        $pdo->beginTransaction();
        $pdo->exec('SET LOCAL search_path = pg_catalog');
        $pdo->exec('SET LOCAL row_security = off');
        $settings = $quotedSchema . '.' . $this->quoteIdent($prefix . 'sso_settings');
        $checkAccounts = isset($qualified['pegawai']) && $this->tableExists($pdo, $settings);
        if ($checkAccounts) {
            // Match account administration's lock order, including SELECT FOR UPDATE.
            $pdo->exec("LOCK TABLE ONLY {$settings} IN EXCLUSIVE MODE");
        }
        $pdo->exec("LOCK TABLE {$tableList} IN ACCESS EXCLUSIVE MODE");
        if ($checkAccounts) {
            $this->guardEmployeeRestore($pdo, $settings, $qualified['pegawai'], $truncate);
        }
        if ($truncate && isset($qualified[self::MEETING])) {
            $journal = $quotedSchema . '.' . $this->quoteIdent($prefix . self::ZOOM_OPERATIONS);
            if ($this->tableExists($pdo, $journal)) {
                $pdo->exec("LOCK TABLE ONLY {$journal} IN SHARE MODE");
                if ($pdo->query("SELECT 1 FROM ONLY {$journal} LIMIT 1")->fetchColumn() !== false) {
                    throw new RuntimeException('Resolve the target Zoom operations before replacing meetings.');
                }
            }
        }
        $types = $this->loadColumnTypes($pdo, $schema, array_map(static fn (string $table): string => $prefix . $table, array_keys($batches)));
        foreach ($batches as $table => $statements) {
            $columns = $types[$prefix . $table] ?? [];
            if ($columns === []) {
                throw new RuntimeException("{$qualified[$table]} is not a visible ordinary table.");
            }
            $required = match ($table) {
                self::QUEUE => ['id', 'status', 'claim_token', 'last_error', 'summary_date', 'meta_pegawai_id', 'meta_revision'],
                self::RUNS => ['send_day', 'queue_id'],
                default => [],
            };
            if (array_diff($required, array_keys($columns)) !== []) {
                throw new RuntimeException("Migrate the target table {$qualified[$table]} before importing.");
            }
            if (!$truncate && in_array($table, [self::QUEUE, self::RUNS], true)
                && $pdo->query("SELECT 1 FROM ONLY {$qualified[$table]} LIMIT 1")->fetchColumn() !== false) {
                throw new RuntimeException('Cannot merge WhatsApp queue and reservation snapshots. The target pair must be empty or explicitly replaced.');
            }
            foreach ($statements as $statement) {
                $unknown = array_diff($statement['columns'], array_keys($columns));
                if ($unknown !== []) {
                    throw new RuntimeException("Unknown columns in {$qualified[$table]}: " . implode(', ', $unknown));
                }
                if (isset($columns['id']) && !in_array('id', $statement['columns'], true)) {
                    throw new RuntimeException("{$qualified[$table]} rows must include their original IDs.");
                }
            }
        }

        if ($truncate) {
            $pdo->exec("TRUNCATE TABLE {$tableList} CONTINUE IDENTITY RESTRICT");
        }

        $inserted = 0;
        foreach ($batches as $table => $statements) {
            $columnTypes = $types[$prefix . $table];
            foreach ($statements as $statement) {
                $columns = $statement['columns'];
                $creatorIndex = $table === self::MEETING && isset($columnTypes['created_by']) && !in_array('created_by', $columns, true)
                    ? array_search('pegawai_id', $columns, true) : false;
                $inserted += $this->importRows($pdo, $qualified[$table], $columns, $statement['rows'], $columnTypes, $creatorIndex);
            }
        }
        if ($inserted !== $expected) {
            throw new RuntimeException("Expected {$expected} inserted rows; PostgreSQL inserted {$inserted}.");
        }
        $held = 0;
        if (isset($qualified[self::QUEUE])) {
            $stmt = $pdo->prepare('UPDATE ONLY ' . $qualified[self::QUEUE] . " SET last_error = (CASE WHEN status = 'pending' THEN ? ELSE ? END)"
                . " || COALESCE(E'\\nPrevious error: ' || last_error, ''),"
                . " status = 'needs_review', claim_token = NULL WHERE status IN ('pending', 'processing')");
            $stmt->execute([WaQueueHold::PENDING_REASON, WaQueueHold::PROCESSING_REASON]);
            $held = $stmt->rowCount();
            if ($pdo->query('SELECT 1 FROM ONLY ' . $qualified[self::QUEUE]
                . " WHERE status IN ('pending', 'processing') LIMIT 1")->fetchColumn() !== false) {
                throw new RuntimeException('The restored queue still contains active messages; no rows were committed.');
            }
        }
        foreach ($qualified as $table => $identifier) {
            if (isset($types[$prefix . $table]['id'])) {
                $this->resetSequence($pdo, $identifier, $truncate);
            }
        }
        $pdo->commit();

        return [$inserted, $held];
    }

    private function tableExists(PDO $pdo, string $identifier): bool
    {
        $lookup = $pdo->prepare('SELECT 1 WHERE pg_catalog.to_regclass(?) IS NOT NULL');
        $lookup->execute([$identifier]);
        return $lookup->fetchColumn() !== false;
    }

    private function guardEmployeeRestore(PDO $pdo, string $settings, string $employees, bool $truncate): void
    {
        if (!$truncate) {
            // An INSERT cannot replace an existing primary key, but can fill a dangling designation.
            $dangling = $pdo->query("SELECT 1 FROM ONLY {$settings} s WHERE s.emergency_pegawai_id IS NOT NULL"
                . " AND NOT EXISTS (SELECT 1 FROM ONLY {$employees} p WHERE p.id = s.emergency_pegawai_id) LIMIT 1");
            if ($dangling->fetchColumn() !== false) {
                throw new RuntimeException('Missing target emergency account. Import pegawai into a fresh, migrated target without SSO configuration.');
            }
            return;
        }

        // The initial SSO migration predates the automation flags.
        foreach ($pdo->query("SELECT * FROM ONLY {$settings}") as $row) {
            if (isset($row['emergency_pegawai_id']) || !empty($row['enabled']) || !empty($row['auto_create'])
                || !empty($row['sync_identity']) || !empty($row['unit_auto_link']) || !empty($row['unit_auto_create'])) {
                throw new RuntimeException('Target has an emergency account, SSO or automation configured. Replace pegawai only on a fresh, migrated target without SSO configuration.');
            }
        }
    }

    /** @param array<string, mixed> $config */
    private function createPostgresPdo(array $config): PDO
    {
        $host = (string) ($config['hostname'] ?? '');
        $port = (int) ($config['port'] ?? 5432);
        $database = (string) ($config['database'] ?? '');
        $username = (string) ($config['username'] ?? '');
        $password = (string) ($config['password'] ?? '');
        if ($host === '' || $database === '' || $username === '' || $port < 1
            || strpbrk($host . $database, ";\0") !== false || !empty($config['DSN']) || !empty($config['failover'])) {
            throw new RuntimeException('Configure an explicit PostgreSQL hostname, port, database, and username without a DSN or failover.');
        }

        return new PDO("pgsql:host={$host};port={$port};dbname={$database}", $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    /**
     * Load `data_type` per column from information_schema for the given tables.
     *
     * @param list<string> $tables
     * @return array<string, array<string, string>>
     */
    private function loadColumnTypes(PDO $pdo, string $schema, array $tables): array
    {
        $placeholders = implode(', ', array_fill(0, count($tables), '?'));
        $sql = 'SELECT c.table_name, c.column_name, c.data_type FROM information_schema.columns c'
            . ' JOIN pg_catalog.pg_namespace n ON n.nspname = c.table_schema'
            . ' JOIN pg_catalog.pg_class t ON t.relnamespace = n.oid AND t.relname = c.table_name'
            . " WHERE c.table_schema = ? AND t.relkind = 'r' AND NOT t.relispartition AND c.table_name IN ({$placeholders})";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$schema, ...$tables]);

        $types = [];
        while (($col = $stmt->fetch()) !== false) {
            $types[$col['table_name']][$col['column_name']] = $col['data_type'];
        }

        return $types;
    }

    /** @return iterable<string> */
    private function readInsertStatements(string $file): iterable
    {
        $buffer = '';
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Could not open the MySQL dump.');
        }

        try {
            $firstLine = true;
            while (($line = fgets($handle)) !== false) {
                if ($firstLine && str_starts_with($line, "\xef\xbb\xbf")) {
                    $line = substr($line, 3);
                }
                $firstLine = false;
                if ($buffer === '' && !preg_match('/\A\s*(?:INSERT|REPLACE)\b/i', $line)) {
                    continue;
                }

                $buffer .= $line;
                if (str_ends_with(rtrim($line), ';')) {
                    yield $buffer;
                    $buffer = '';
                }
            }
            if ($buffer !== '' || !feof($handle)) {
                throw new RuntimeException('The MySQL dump ended while reading its INSERT statements.');
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return array{table:string,columns:list<string>,rows:list<list<mixed>>}|null */
    private function parseInsertStatement(string $statement): ?array
    {
        if (!preg_match('/\A\s*INSERT\s+INTO\s+(?:`([a-zA-Z0-9_]+)`|([a-zA-Z0-9_]+))\s*\((.*?)\)\s+VALUES\s*(.*);\s*\z/is', $statement, $matches, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }

        $table = $matches[1] ?? $matches[2];
        $columns = [];
        foreach (explode(',', $matches[3]) as $column) {
            if (!preg_match('/\A(?:`([a-zA-Z0-9_]+)`|([a-zA-Z0-9_]+))\z/', trim($column), $parts, PREG_UNMATCHED_AS_NULL)) {
                throw new RuntimeException("Invalid INSERT column list for {$table}.");
            }
            $columns[] = $parts[1] ?? $parts[2];
        }
        if (count(array_unique($columns)) !== count($columns)) {
            throw new RuntimeException("Duplicate INSERT columns for {$table}.");
        }
        $rows = $this->parseValuesList($matches[4]);
        foreach ($rows as $row) {
            if (count($row) !== count($columns)) {
                throw new RuntimeException("INSERT values do not match the column list for {$table}.");
            }
        }

        // Legacy queue dumps contain a credential association removed from the current schema.
        if ($table === self::QUEUE) {
            $keyIndex = array_search('api_key_id', $columns, true);
            if ($keyIndex !== false) {
                array_splice($columns, $keyIndex, 1);
                foreach ($rows as &$row) {
                    array_splice($row, $keyIndex, 1);
                }
                unset($row);
            }
            if ($columns === []) {
                throw new RuntimeException('The WhatsApp queue INSERT contains no current columns.');
            }
        }

        return ['table' => $table, 'columns' => $columns, 'rows' => $rows];
    }

    /** @return list<list<mixed>> */
    private function parseValuesList(string $values): array
    {
        $rows = [];
        $row = [];
        $value = '';
        $inString = false;
        $escape = false;
        $inRow = false;
        $expectRow = true;
        $wasQuoted = false;
        $length = strlen($values);

        for ($i = 0; $i < $length; $i++) {
            $char = $values[$i];

            if ($inString) {
                if ($escape) {
                    $value .= match ($char) {
                        'n' => "\n",
                        'b' => "\x08",
                        'r' => "\r",
                        't' => "\t",
                        '0' => "\0",
                        'Z' => "\x1a",
                        default => $char,
                    };
                    $escape = false;
                    continue;
                }

                if ($char === '\\') {
                    $escape = true;
                    continue;
                }

                if ($char === "'") {
                    if (($values[$i + 1] ?? '') === "'") {
                        $value .= "'";
                        $i++;
                        continue;
                    }

                    $inString = false;
                    continue;
                }

                $value .= $char;
                continue;
            }

            if (!$inRow) {
                if (ctype_space($char)) {
                    continue;
                }
                if ($char === '(' && $expectRow) {
                    $inRow = true;
                    $expectRow = false;
                    continue;
                }
                if ($char === ',' && !$expectRow) {
                    $expectRow = true;
                    continue;
                }
                throw new RuntimeException('Malformed INSERT row list.');
            }

            if ($char === "'" && !$wasQuoted && trim($value) === '') {
                $inString = true;
                $wasQuoted = true;
                $value = '';
                continue;
            }

            if ($char === ',') {
                $row[] = $this->parseScalar($value, $wasQuoted);
                $value = '';
                $wasQuoted = false;
                continue;
            }

            if ($char === ')') {
                $row[] = $this->parseScalar($value, $wasQuoted);
                $rows[] = $row;
                $row = [];
                $value = '';
                $wasQuoted = false;
                $inRow = false;
                continue;
            }

            if ($wasQuoted) {
                if (ctype_space($char)) {
                    continue;
                }
                throw new RuntimeException('Unexpected data after a quoted INSERT value.');
            }

            $value .= $char;
        }
        if ($expectRow || $inRow || $inString) {
            throw new RuntimeException('Incomplete INSERT row list.');
        }

        return $rows;
    }

    private function parseScalar(string $value, bool $wasQuoted = false): mixed
    {
        if ($wasQuoted) {
            // Quoted value: keep as string verbatim (already stripped of outer quotes).
            return $value;
        }

        $trimmed = trim($value);
        if (strcasecmp($trimmed, 'NULL') === 0) {
            return null;
        }
        if (is_numeric($trimmed)) {
            $integer = filter_var($trimmed, FILTER_VALIDATE_INT);

            return $integer === false ? $trimmed : $integer;
        }

        throw new RuntimeException('Use literal MySQL INSERT values (quoted strings, numbers, or NULL).');
    }

    /**
     * Coerce values to types Postgres can accept via PDO string binding.
     *
     * @param list<string> $columns
     * @param list<mixed> $row
     * @param array<string, string> $columnTypes Map of column_name => PG data_type
     * @return list<mixed>
     */
    private function normalizeRow(array $columns, array $row, array $columnTypes): array
    {
        foreach ($row as $index => $value) {
            $column = $columns[$index] ?? '';
            $type = $columnTypes[$column] ?? '';

            if (is_string($value) && str_contains($value, "\0")) {
                throw new RuntimeException("PostgreSQL cannot preserve a NUL byte in {$column}.");
            }
            if ((str_starts_with($type, 'timestamp') || $type === 'date')
                && in_array($value, ['0000-00-00', '0000-00-00 00:00:00'], true)) {
                $row[$index] = null;
                continue;
            }

            if ($value === null) {
                continue;
            }

            // Empty string in non-text PG columns -> NULL (avoids 22P02 invalid input syntax).
            if ($value === '' && ! $this->isTextLikeType($type)) {
                $row[$index] = null;
                continue;
            }

            if ($type === 'boolean') {
                $row[$index] = $this->coerceBoolean($value);
                continue;
            }

            // Bool inputs targeting non-bool columns: convert to 1/0.
            if (is_bool($value)) {
                $row[$index] = $value ? 1 : 0;
            }
        }

        return $row;
    }

    private function coerceBoolean(mixed $value): ?string
    {
        if (is_bool($value)) {
            return $value ? 't' : 'f';
        }

        if (is_int($value) || is_float($value)) {
            return ((int) $value) === 0 ? 'f' : 't';
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if ($normalized === '') {
                return null;
            }
            if (in_array($normalized, ['1', 't', 'true', 'y', 'yes', 'on'], true)) {
                return 't';
            }
            if (in_array($normalized, ['0', 'f', 'false', 'n', 'no', 'off'], true)) {
                return 'f';
            }
        }

        throw new RuntimeException('Invalid MySQL boolean value.');
    }

    private function isTextLikeType(string $type): bool
    {
        return in_array($type, [
            '',
            'text',
            'character varying',
            'character',
            'varchar',
            'char',
            'json',
            'jsonb',
            'uuid',
            'bytea',
        ], true);
    }

    /** @param list<string> $columns @param list<list<mixed>> $rows @param array<string, string> $types */
    private function importRows(PDO $pdo, string $table, array $columns, array $rows, array $types, int|false $creatorIndex): int
    {
        if ($creatorIndex !== false) {
            $columns[] = 'created_by';
        }
        $columnSql = implode(', ', array_map($this->quoteIdent(...), $columns));
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $stmt = $pdo->prepare("INSERT INTO {$table} ({$columnSql}) VALUES ({$placeholders})");
        $idColumn = array_search('id', $columns, true);
        $inserted = 0;
        foreach ($rows as $row) {
            try {
                $values = $this->normalizeRow($columns, $row, $types);
                if ($creatorIndex !== false) {
                    $values[] = $values[$creatorIndex];
                }
                $stmt->execute($values);
                $inserted += $stmt->rowCount();
            } catch (Throwable $e) {
                $id = $idColumn === false ? 'n/a' : (int) $row[$idColumn];
                throw new RuntimeException("Failed importing {$table} row id {$id}: " . $e->getMessage(), 0, $e);
            }
        }

        return $inserted;
    }

    private function resetSequence(PDO $pdo, string $table, bool $truncate): void
    {
        $lookup = $pdo->prepare('SELECT n.nspname, c.relname, s.seqstart, s.seqincrement, s.seqmax'
            . ' FROM pg_catalog.pg_sequence s JOIN pg_catalog.pg_class c ON c.oid = s.seqrelid'
            . ' JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace'
            . " WHERE s.seqrelid = pg_catalog.pg_get_serial_sequence(?, 'id')::pg_catalog.regclass");
        $lookup->execute([$table]);
        $sequence = $lookup->fetch();
        if ($sequence === false) {
            return;
        }
        $identifier = $this->quoteIdent($sequence['nspname']) . '.' . $this->quoteIdent($sequence['relname']);
        if ((int) $sequence['seqincrement'] !== 1) {
            throw new RuntimeException("Cannot resync {$identifier}: expected an ascending unit increment.");
        }

        $start = (int) $sequence['seqstart'];
        $max = (int) $sequence['seqmax'];
        $id = $pdo->query("SELECT MAX(id) FROM ONLY {$table}")->fetchColumn();
        if ($id !== null && (int) $id >= $max) {
            throw new RuntimeException("Cannot resync {$identifier}: sequence exhausted.");
        }
        $next = $id === null ? $start : max($start, (int) $id + 1);
        if (!$truncate) {
            $current = $pdo->query("SELECT last_value, is_called FROM {$identifier}")->fetch();
            if ($current['is_called'] && (int) $current['last_value'] >= $max) {
                throw new RuntimeException("Cannot resync {$identifier}: sequence exhausted.");
            }
            $next = max($next, (int) $current['last_value'] + (int) $current['is_called']);
        }
        // Unlike setval(), RESTART is transactional.
        $pdo->exec("ALTER SEQUENCE {$identifier} RESTART WITH {$next}");
    }

    private function quoteIdent(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}
