<?php

namespace App\Commands;

use App\Libraries\MeetingNotice;
use App\Libraries\WaDailySummaryFormatter;
use App\Models\MeetingModel;
use App\Models\WaMessageQueueModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use DateTimeImmutable;

class WaDailySummary extends BaseCommand
{
    protected $group = 'WhatsApp';
    protected $name = 'wa:daily-summary';
    protected $description = 'Enqueue daily meeting summary to WhatsApp group once per day.';
    protected $options = [
        '--date' => 'Agenda date (defaults to tomorrow).',
        '--group' => 'WhatsApp group ID (defaults to WA_DAILY_SUMMARY_GROUP_ID).',
        '--force' => 'Always enqueue an extra summary and count today as queued for unforced runs.',
    ];

    public function run(array $params): int
    {
        return $this->enqueue(
            new DateTimeImmutable(),
            $params['date'] ?? (array_key_exists('date', $params) ? '' : null),
            $params['group'] ?? (array_key_exists('group', $params) ? '' : null),
            array_key_exists('force', $params),
        );
    }

    public function enqueue(
        DateTimeImmutable $now,
        ?string $date = null,
        ?string $groupId = null,
        bool $force = false,
    ): int {
        $automatic = $date === null && $groupId === null && !$force;
        $sendDay = $now->format('Y-m-d');
        $date ??= $now->modify('+1 day')->format('Y-m-d');
        $agendaDate = preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $date)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $date)
            : false;
        if ($agendaDate === false || $agendaDate->format('Y-m-d') !== $date) {
            CLI::error('Use a valid YYYY-MM-DD date for --date.');

            return EXIT_ERROR;
        }

        $groupId ??= self::configuredGroupId();
        if (!MeetingNotice::isGroup($groupId)) {
            CLI::error('Set WA_DAILY_SUMMARY_GROUP_ID or use --group with a valid WhatsApp group ID.');

            return EXIT_ERROR;
        }

        $queue = new WaMessageQueueModel();
        if (!$force && $queue->hasDailySummary($sendDay)) {
            CLI::write('Daily summary already queued today (' . $sendDay . ')');

            return EXIT_SUCCESS;
        }

        $message = WaDailySummaryFormatter::format($date, (new MeetingModel())->getDailyAgenda($date));
        $queueId = $queue->enqueueDailySummary($sendDay, $groupId, $date, $message, $force, $automatic);
        CLI::write($queueId === null
            ? 'Daily summary already queued today (' . $sendDay . ')'
            : 'Daily summary queued: ' . $queueId);

        return EXIT_SUCCESS;
    }

    public static function configuredGroupId(): string
    {
        return trim((string) env('WA_DAILY_SUMMARY_GROUP_ID', ''));
    }
}
