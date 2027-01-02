<?php

namespace App\Commands;

use App\Libraries\AccountAccess;
use App\Libraries\GowaClient;
use App\Libraries\GowaDeliveryUncertain;
use App\Libraries\MeetingNotice;
use App\Libraries\WaDailySummaryFormatter;
use App\Libraries\WaRetrySchedule;
use App\Models\MeetingModel;
use App\Models\PegawaiModel;
use App\Models\RuanganModel;
use App\Models\WaMessageQueueModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use RuntimeException;

class WaWorker extends BaseCommand
{
    protected $group = 'WhatsApp';
    protected $name = 'wa:worker';
    protected $description = 'Process WhatsApp database queue.';
    protected $options = [
        '--once' => 'Process at most one batch and exit.',
        '--limit' => 'Maximum messages to claim in one batch (default: 10).',
        '--sleep' => 'Seconds between batches (default: 3).',
    ];

    public function run(array $params)
    {
        $once = array_key_exists('once', $params);
        $limit = max(1, (int) ($params['limit'] ?? 10));
        $sleep = max(1, (int) ($params['sleep'] ?? 3));
        $queue = new WaMessageQueueModel();
        $client = new GowaClient();
        $meetings = new MeetingModel();
        $rooms = new RuanganModel();
        $employees = new PegawaiModel();

        do {
            $processed = $this->processBatch($limit, $queue, $client, $meetings, $rooms, $employees);
            CLI::write('Processed: ' . $processed);

            if ($once) {
                break;
            }

            sleep($sleep);
        } while (true);
    }

    private function processBatch(
        int $limit,
        WaMessageQueueModel $queue,
        GowaClient $client,
        MeetingModel $meetings,
        RuanganModel $rooms,
        PegawaiModel $employees,
    ): int {
        $access = $employees->accessPolicy();
        $expired = $queue->quarantineExpiredClaims();
        if ($expired > 0) {
            CLI::error("WhatsApp messages requiring reconciliation: {$expired}. Run wa:queue-reconcile list.");
        }

        $processed = 0;
        while ($processed < $limit && ($claim = $queue->claimNext()) !== null) {
            $processed++;
            $message = $this->prepareClaim($claim, $meetings, $rooms, $employees, $access);
            if (is_array($message)) {
                if (!$queue->finishClaim($claim, $message) || $message['status'] === 'needs_review') {
                    CLI::error("Check WhatsApp queue item {$claim['id']}. Run wa:queue-reconcile show {$claim['id']}.");
                }
                continue;
            }

            if ($message !== $claim['message'] && !$queue->updateClaimMessage($claim, $message)) {
                CLI::error("Lost the WhatsApp queue claim for item {$claim['id']} before sending.");
                continue;
            }
            if (strtotime($claim['processing_at']) <= time() - WaMessageQueueModel::CLAIM_TIMEOUT_SECONDS) {
                $queue->quarantineExpiredClaims();
                break;
            }

            // Only the provider call can trigger a retry, never a failure to record its result.
            try {
                $result = $client->sendMessage($claim['to_number'], $message);
                $changes = [
                    'status' => 'sent',
                    'sent_at' => date('Y-m-d H:i:s'),
                    'provider_message_id' => $result['id'],
                    'last_error' => null,
                ];
            } catch (GowaDeliveryUncertain $e) {
                $changes = [
                    'status' => 'needs_review',
                    'last_error' => 'WhatsApp delivery outcome is unknown. ' . $e->getMessage(),
                ];
            } catch (RuntimeException $e) {
                $attempts = (int) $claim['attempts'] + 1;
                $failed = $attempts >= (int) $claim['max_attempts'];
                $changes = [
                    'status' => $failed ? 'failed' : 'pending',
                    'attempts' => $attempts,
                    'failed_at' => $failed ? date('Y-m-d H:i:s') : null,
                    'scheduled_at' => $failed ? $claim['scheduled_at'] : WaRetrySchedule::nextScheduledAt($attempts),
                    'last_error' => $e->getMessage(),
                ];
            }

            if (!$queue->finishClaim($claim, $changes) || $changes['status'] === 'needs_review') {
                CLI::error("Check WhatsApp queue item {$claim['id']}. Run wa:queue-reconcile show {$claim['id']}.");
            }
        }

        return $processed;
    }

    private function prepareClaim(
        array $claim,
        MeetingModel $meetings,
        RuanganModel $rooms,
        PegawaiModel $employees,
        AccountAccess $access,
    ): array|string {
        $kind = $claim['meta_kind'];
        $recipient = $claim['to_number'];
        $date = $claim['summary_date'];
        $cancel = ['status' => 'cancelled'];
        if ($kind === 'daily_summary_auto' || $kind === 'daily_summary_manual') {
            if ($date === null || !MeetingNotice::isGroup($recipient)) {
                return $this->hold('Daily summary is missing a verified date or group.');
            }
            if ($kind === 'daily_summary_auto'
                && ($recipient !== WaDailySummary::configuredGroupId() || $date < date('Y-m-d'))) {
                return $cancel;
            }

            return WaDailySummaryFormatter::format($date, $meetings->getDailyAgenda($date));
        }
        if ($date !== null || preg_match('/\A📋 Agenda kegiatan(?: besok| hari ini)?\r?(?:\n|\z)/', $claim['message'])) {
            return $this->hold('Legacy daily summary has no verified delivery intent.');
        }

        $meetingId = $claim['meta_meeting_id'];
        if ($meetingId === null) {
            return $this->hold('WhatsApp notice is missing a verified meeting.');
        }
        $meeting = $meetings->find($meetingId);
        if ($meeting === null) {
            return $cancel;
        }

        $group = in_array($kind, ['new_meeting', 'edit_meeting', 'meeting_cancelled', 'meeting_zoom_link'], true);
        $zoom = in_array($kind, ['zoom_created', 'zoom_manual_created', 'zoom_manual_updated', 'zoom_updated', 'meeting_zoom_link'], true);
        $approval = $kind === 'meeting_approved';
        $handover = $kind === 'meeting_handover';
        $cancellation = $kind === 'cancelled' || $kind === 'meeting_cancelled';
        if (!$group && !$zoom && !$approval && !$handover && !$cancellation) {
            return $this->hold('WhatsApp notice is missing a verified kind.');
        }
        $now = time();
        if ($cancellation) {
            if (!in_array($meeting['status'], ['cancelled', 'rejected'], true)) {
                return $cancel;
            }
        } elseif (!in_array($meeting['status'], ['pending', 'approved'], true)
            || (($zoom || $approval) && $meeting['status'] !== 'approved')
            || ($zoom && empty($meeting['zoom_join_url']))
            || strtotime($meeting['waktu_selesai']) <= $now) {
            return $cancel;
        }
        if ($group && (!MeetingNotice::isGroup($recipient) || $recipient !== MeetingNotice::groupId())) {
            return $cancel;
        }

        if ($kind === 'new_meeting') {
            $when = MeetingNotice::scheduledAt($meeting['waktu_mulai'], $now);
            if (strtotime($when) > $now) {
                return ['status' => 'pending', 'scheduled_at' => max($when, $claim['scheduled_at']), 'processing_at' => null];
            }

            $room = $rooms->find($meeting['ruangan_id']);
            $employee = isset($meeting['pegawai_id']) ? $employees->find($meeting['pegawai_id']) : null;

            return MeetingNotice::newMessage($meeting, $room ?? [], $employee);
        }

        if ($kind === 'edit_meeting' && (
            str_ends_with($claim['message'], "\n*Perubahan*:\n• *Status*: pending → approved")
            || ($meeting['status'] !== 'pending' && str_ends_with($claim['message'], "\n*Perubahan*:\n• *Status*: approved → pending"))
        )) {
            return $cancel;
        }

        if ($claim['meta_revision'] === null || (!$group && $claim['meta_pegawai_id'] === null)) {
            return $this->hold('WhatsApp notice is missing a verified revision or employee.');
        }
        if (!MeetingNotice::matchesRevision($meeting, $kind, $claim['meta_revision'])) {
            return $cancel;
        }
        if (!$group) {
            if ((string) ($meeting['pegawai_id'] ?? '') !== (string) $claim['meta_pegawai_id']) {
                return $cancel;
            }
            $employee = $access->recipient((int) $claim['meta_pegawai_id']);
            if ($employee === null) {
                return $cancel;
            }
            $currentPhone = $this->phoneDigits($employee['no_hp'] ?? '');
            if ($currentPhone === null || $currentPhone !== $this->phoneDigits($recipient)) {
                return $cancel;
            }
        }

        return match ($kind) {
            'meeting_handover' => MeetingNotice::handoverMessage($meeting),
            'meeting_zoom_link' => MeetingNotice::zoomLinkMessage($meeting),
            default => $claim['message'],
        };
    }

    private function hold(string $reason): array
    {
        return ['status' => 'needs_review', 'last_error' => $reason];
    }

    private function phoneDigits(string $phone): ?string
    {
        $phone = trim($phone);
        if (preg_match('/\A([0-9]+)@(?:c\.us|s\.whatsapp\.net)\z/', $phone, $parts)) {
            return $parts[1];
        }
        if (preg_match('/\A\+?[0-9\s().-]+\z/', $phone)) {
            $digits = preg_replace('/\D+/', '', $phone);

            return $digits !== '' ? $digits : null;
        }

        return null;
    }
}
