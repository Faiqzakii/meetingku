<?php

namespace App\Commands;

use App\Libraries\ManagedZoom;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use RuntimeException;

class ZoomReconcile extends BaseCommand
{
    protected $group = 'Zoom';
    protected $name = 'zoom:reconcile';
    protected $description = 'Inspect and resolve incomplete managed Zoom operations.';
    protected $usage = 'zoom:reconcile [list | retry <id> | confirm-not-created <id> | confirm-created <id> <zoom-id>]';
    protected $arguments = [
        'list' => 'List up to 50 unresolved operations (default). IDs are operation IDs.',
        'retry <id>' => 'Sync the current booking or clean up an unreferenced Zoom with a known ID. Never retries creation.',
        'confirm-not-created <id>' => 'Clear an unknown create only after confirming no Zoom meeting with its marker exists.',
        'confirm-created <id> <zoom-id>' => 'Match the agenda marker in Zoom and clean up the meeting if no booking uses it.',
    ];
    protected $options = ['--after' => 'Continue listing after the supplied operation ID.'];

    public function run(array $params): int
    {
        $action = $params[0] ?? 'list';
        $zoom = new ManagedZoom();
        if ($action === 'list') {
            $after = filter_var($params['after'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($after === false || (array_key_exists('after', $params) && $params['after'] === null)) {
                CLI::error('Pass an operation ID with --after.');
                return EXIT_ERROR;
            }

            $rows = $zoom->pending($after);
            if ($rows === []) {
                CLI::write('No unresolved Zoom operations in this range.');
            }
            foreach ($rows as $row) {
                CLI::write(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
            }
            return EXIT_SUCCESS;
        }

        $id = filter_var($params[1] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $zoomId = $params[2] ?? null;
        if ($id === false || !in_array($action, ['retry', 'confirm-not-created', 'confirm-created'], true)
            || ($action === 'confirm-created' ? !preg_match('/\A\d{9,15}\z/', $zoomId ?? '') : $zoomId !== null)) {
            $this->showHelp();
            return EXIT_ERROR;
        }

        try {
            if ($zoom->reconcile($id, $action, $zoomId)) {
                CLI::write("Resolved Zoom operation {$id}.");
                return EXIT_SUCCESS;
            }
        } catch (RuntimeException $e) {
            CLI::error($e->getMessage());
            return EXIT_ERROR;
        }

        CLI::error("Operation {$id} was not resolved. Run zoom:reconcile list to check its state.");
        return EXIT_ERROR;
    }
}
