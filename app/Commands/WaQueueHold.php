<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use RuntimeException;
use Throwable;

class WaQueueHold extends BaseCommand
{
    public const PENDING_REASON = 'Held after restore: pending in the source snapshot. Verify that it was not sent before requeueing.';
    public const PROCESSING_REASON = 'Held after restore: processing in the source snapshot. Delivery outcome is unknown.';

    protected $group = 'WhatsApp';
    protected $name = 'wa:queue-hold';
    protected $description = 'Hold pending and processing messages after restoring a database snapshot.';
    protected $usage = 'wa:queue-hold [--group GROUP]';
    protected $options = [
        '--group' => 'Database connection group (defaults to the active group). Stop all workers and schedulers first.',
    ];

    public function run(array $params): int
    {
        $group = $params['group'] ?? null;
        if (array_key_exists('group', $params) && (!is_string($group) || $group === '')) {
            CLI::error('Pass a database group name with --group.');

            return EXIT_ERROR;
        }

        try {
            $db = Database::connect($group);
            if ($db->failover !== []) {
                throw new RuntimeException('Choose a database group without failover before holding restored messages.');
            }
            $table = $db->prefixTable('wa_message_queue');
            $identifier = $db->escapeIdentifiers($table);
            if ($db->DBDriver === 'Postgre') {
                if ($db->schema === '' || $db->schema === '$user') {
                    throw new RuntimeException('Set the database group schema to a concrete PostgreSQL schema name.');
                }
                $identifier = 'ONLY "' . str_replace('"', '""', $db->schema) . '"."' . str_replace('"', '""', $table) . '"';
            }

            $reason = "(CASE WHEN status = 'pending' THEN ? ELSE ? END)";
            $previous = "\nPrevious error: ";
            $lastError = $db->DBDriver === 'MySQLi'
                ? "CONCAT({$reason}, COALESCE(CONCAT(?, last_error), ''))"
                : "{$reason} || COALESCE(? || last_error, '')";
            $result = $db->query("UPDATE {$identifier} SET last_error = {$lastError},"
                . " status = 'needs_review', claim_token = NULL WHERE status IN ('pending', 'processing')",
                [self::PENDING_REASON, self::PROCESSING_REASON, $previous]);
            if ($result === false) {
                throw new RuntimeException('Could not hold the queue. Check the database group and migrate the queue schema before restarting workers.');
            }
            $held = $db->affectedRows();
        } catch (Throwable $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }

        CLI::write("Held {$held} WhatsApp queue rows. Use wa:queue-reconcile on the same database before requeueing any item.");

        return EXIT_SUCCESS;
    }
}
