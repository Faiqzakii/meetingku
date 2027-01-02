<?php

namespace App\Controllers;

use App\Models\MeetingModel;
use App\Models\RuanganModel;
use App\Models\PegawaiModel;
use App\Models\WaMessageQueueModel;
use App\Libraries\ManagedZoom;
use App\Libraries\MeetingNotice;
use App\Libraries\ZoomLibrary;
use App\Libraries\AccountAccess;
use CodeIgniter\Controller;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\HTTP\RedirectResponse;
use DateTimeImmutable;
use RuntimeException;

class MeetingController extends Controller
{
    protected $meetingModel;
    protected $ruanganModel;
    protected $pegawaiModel;
    protected $zoomLibrary;
    private ManagedZoom $managedZoom;
    private AccountAccess $accountAccess;

    public function __construct(?AccountAccess $accountAccess = null, ?ZoomLibrary $zoomLibrary = null)
    {
        $this->meetingModel = new MeetingModel();
        $this->ruanganModel = new RuanganModel();
        $this->pegawaiModel = new PegawaiModel();
        $this->zoomLibrary = $zoomLibrary ?? new ZoomLibrary();
        $this->managedZoom = new ManagedZoom(null, $this->zoomLibrary);
        $this->accountAccess = $accountAccess ?? new AccountAccess(db_connect());
    }

    protected function isAdmin()
    {
        return session()->get('is_admin') === true;
    }

    private function ownerMayUseApp(int $id): bool
    {
        $settings = $this->accountAccess->settings();
        return AccountAccess::canUseApp($this->accountAccess->employee($id), $settings);
    }

    private function ownerIsEligible(int $id, bool $lock = false): bool
    {
        return AccountAccess::eligible($this->accountAccess->employee($id, $lock));
    }

    private function authorizeBookingWrite(int $actor, array $meeting, bool $allowOwner = false, bool $requireEligibleOwner = true): bool
    {
        $settings = $this->accountAccess->settings(true);
        $owner = (int) $meeting['pegawai_id'];
        if (!$this->isAdmin()) {
            return $allowOwner && $actor === $owner && $this->accountAccess->lockedSession($settings, $actor);
        }

        // Never fall back to ownership after an administrator's grant was revoked.
        return $this->accountAccess->lockedAdmin($settings, $actor)
            && (!$requireEligibleOwner || $actor === $owner || $this->ownerIsEligible($owner, true));
    }

    private function assignableEmployees(): array
    {
        $settings = $this->accountAccess->settings();
        $rows = $this->accountAccess->employeeQuery()->orderBy('p.nama')->get()->getResultArray();

        return array_values(array_filter($rows, static fn (array $employee): bool => AccountAccess::assignable($employee, $settings)));
    }

    private function appendHandoverHistory(array $meeting, array $from, array $to): string
    {
        $history = json_decode($meeting['handover_history'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $history[] = [
            'from_id' => (int) $from['id'],
            'from_name' => (string) ($from['nama'] ?? ''),
            'to_id' => (int) $to['id'],
            'to_name' => (string) ($to['nama'] ?? ''),
            'actor_id' => (int) session()->get('pegawai_id'),
            'at' => date('Y-m-d H:i:s'),
        ];

        return json_encode($history, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private const STALE_FORM = 'Meeting sudah berubah atau form telah dikirim. Periksa data terbaru.';

    private function meetingTarget(string $path, array $filters): string
    {
        $query = http_build_query($filters);
        return $path . ($query === '' ? '' : '?' . $query);
    }

    private function meetingDialogs(string $page, array $filters, array $events, ?string $start = null, ?string $end = null): array
    {
        if (!session('logged_in')) {
            return ['events' => $events, 'formToken' => null, 'bookingRetry' => null, 'actionResult' => null, 'approvedMeeting' => null];
        }

        $route = trim($this->request->getUri()->getRoutePath(), '/');
        $path = match ($page) {
            'calendar' => $route === '' ? '/' : 'meeting/calendar',
            'upcoming' => $route === 'upcoming' ? 'upcoming' : 'meeting/upcoming',
            'all' => 'meeting/all',
        };
        $target = $this->meetingTarget($path, $filters);
        $actionResult = $this->takeActionResult($target);
        $approvedMeeting = $this->approvedMeeting($actionResult['approvedId'] ?? null);

        // The page token selects a return destination, never permission to act on a booking.
        $actor = (int) session('pegawai_id');
        $admin = $this->isAdmin();
        $actionToken = bin2hex(random_bytes(16));
        $origins = session()->get('meeting_action_origins') ?? [];
        $origins[$actionToken] = compact('actor', 'admin', 'path', 'filters', 'start', 'end');
        session()->set('meeting_action_origins', array_slice($origins, -20, null, true));

        $data = compact('events', 'actionToken', 'actionResult', 'approvedMeeting');
        return $page === 'all' ? $data : $data + $this->bookingForm('create', $target);
    }

    private function dialogTarget(): string
    {
        $token = $this->request->getPost('action_token');
        $origins = session()->get('meeting_action_origins') ?? [];
        $origin = is_string($token) ? ($origins[$token] ?? null) : null;
        if (!$origin || $origin['actor'] !== (int) session('pegawai_id') || $origin['admin'] !== $this->isAdmin()) {
            return 'upcoming';
        }
        unset($origins[$token]);
        session()->set('meeting_action_origins', $origins);

        // Calendar day selection changes in the browser without a new page request.
        if ($origin['start'] !== null) {
            $day = $this->validDate($this->request->getPost('calendar_day'))?->format('Y-m-d');
            if ($day !== null && $day >= $origin['start'] && $day < $origin['end']) {
                $origin['filters']['date'] = $day;
            }
        }
        return $this->meetingTarget($origin['path'], $origin['filters']);
    }

    private function actionRedirect(
        ?string $error = null,
        ?string $success = null,
        ?string $title = null,
        ?int $approvedId = null,
        ?string $target = null,
    ): RedirectResponse {
        $target ??= $this->dialogTarget();
        $actor = (int) session('pegawai_id');
        $admin = $this->isAdmin();
        $expires = time() + 300;
        // Unlike flashdata, this result survives intervening requests, even to the same page.
        $receipt = bin2hex(random_bytes(8));
        $results = session()->getTempdata('meeting_action_results') ?? [];
        $results[$receipt] = compact('target', 'actor', 'admin', 'error', 'success', 'title', 'approvedId', 'expires');
        session()->setTempdata('meeting_action_results', array_slice($results, -20, null, true), 300);
        $separator = str_contains($target, '?') ? '&' : '?';
        $anchor = str_starts_with($target, 'meeting/edit/') ? '#handover' : '';
        return redirect()->to($target . $separator . 'meeting_receipt=' . $receipt . $anchor)->withCookies();
    }

    private function takeActionResult(string $target): ?array
    {
        $receipt = $this->request->getGet('meeting_receipt');
        if (!is_string($receipt)) {
            return null;
        }
        $results = session()->getTempdata('meeting_action_results');
        $result = $results[$receipt] ?? null;
        if (!$result || $result['target'] !== $target || $result['actor'] !== (int) session('pegawai_id')
            || $result['admin'] !== $this->isAdmin() || $result['expires'] <= time()) {
            return null;
        }
        unset($results[$receipt]);
        session()->set('meeting_action_results', $results);
        return $result;
    }

    private function bookingForm(string $action, string $target, ?string $version = null): array
    {
        $actor = (int) session('pegawai_id');
        $token = bin2hex(random_bytes(16));
        $tokens = session()->get('meeting_form_tokens') ?? [];
        $tokens[$token] = compact('actor', 'action', 'target', 'version');
        session()->set('meeting_form_tokens', array_slice($tokens, -20, null, true));

        $retry = $this->request->getGet('meeting_receipt') === null ? $this->takeRetry($target) : null;
        if ($retry !== null && $retry['version'] !== $version) {
            $retry = ['error' => self::STALE_FORM];
        }
        return ['formToken' => $token, 'bookingRetry' => $retry];
    }

    private function consumeFormToken(string $action): ?array
    {
        $token = $this->request->getPost('form_token');
        $tokens = session()->get('meeting_form_tokens') ?? [];
        $form = is_string($token) ? ($tokens[$token] ?? null) : null;
        if (($form['action'] ?? null) !== $action || $form['actor'] !== (int) session('pegawai_id')) {
            return null;
        }

        unset($tokens[$token]);
        session()->set('meeting_form_tokens', $tokens);
        return $form;
    }

    // An unrelated tab can use the next request, so consume only the matching redirect.
    private function takeRetry(string $target): ?array
    {
        $retries = session()->getTempdata('meeting_form_retries');
        if (!isset($retries[$target])) {
            return null;
        }
        $retry = $retries[$target];
        unset($retries[$target]);
        session()->set('meeting_form_retries', $retries);
        return $retry['actor'] === (int) session('pegawai_id') ? $retry : null;
    }

    private function retryForm(array $form, string $error, array $errors = []): RedirectResponse
    {
        $time = $form['action'] === 'create' ? ['tanggal_mulai', 'jam_mulai'] : ['waktu_mulai'];
        $fields = ['nama_keg', 'ruangan_id', 'jumlah_peserta', 'durasi', 'fasilitas_lainnya', ...$time];
        $input = [];
        foreach ($this->request->getPost($fields) as $key => $value) {
            $input[$key] = is_string($value) && mb_check_encoding($value, 'UTF-8') ? mb_substr($value, 0, 200) : '';
        }
        $facilities = $this->request->getPost('fasilitas') ?? [];
        $input['fasilitas'] = [];
        if (is_array($facilities) && array_is_list($facilities)) {
            foreach (array_slice($facilities, 0, 7) as $item) {
                if (is_string($item) && strlen($item) <= 200 && mb_check_encoding($item, 'UTF-8')) {
                    $input['fasilitas'][] = $item;
                }
            }
        }

        $retries = session()->getTempdata('meeting_form_retries') ?? [];
        $retries[$form['target']] = $form + compact('input', 'error', 'errors');
        session()->setTempdata('meeting_form_retries', array_slice($retries, -20, null, true), 300);
        return redirect()->to($form['target']);
    }

    private function submittedBooking(bool $creating): array|string
    {
        $room = filter_var($this->request->getPost('ruangan_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($room === false) {
            return 'Pilih ruangan yang aktif.';
        }
        $facilities = $this->resolveFasilitas();
        if ($facilities === false) {
            return 'Fasilitas tidak valid. Periksa pilihan dan isian fasilitas lainnya.';
        }
        $name = $this->request->getPost('nama_keg');
        $participants = $this->request->getPost('jumlah_peserta');
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8') || ($participants !== null && !is_string($participants))) {
            return 'Periksa nama kegiatan dan jumlah peserta.';
        }
        [$start, $end] = $this->resolveTimeRange($creating);
        return [
            'nama_keg' => $name,
            'jumlah_peserta' => $participants ?: null,
            'fasilitas' => $facilities,
            'waktu_mulai' => $start,
            'waktu_selesai' => $end,
            'ruangan_id' => $room,
        ];
    }

    private function matchesBookingVersion(array $meeting): bool
    {
        $version = $this->request->getPost('booking_version');

        return is_string($version) && hash_equals(MeetingModel::formVersion($meeting), $version);
    }

    private function emptyZoomFields(): array
    {
        return array_fill_keys(['zoom_meeting_id', 'zoom_source_meeting_id', 'zoom_join_url', 'zoom_start_url', 'start_token'], null);
    }

    // ── Shared meeting data helpers ─────────────────────────────────

    protected function resolveTimeRange(bool $calendarCreate = false): array
    {
        if ($calendarCreate) {
            $day = $this->request->getPost('tanggal_mulai');
            $time = $this->request->getPost('jam_mulai');
            $start = is_string($day) && $day !== '' && is_string($time) && $time !== '' ? "$day $time" : null;
        } else {
            $start = $this->request->getPost('waktu_mulai');
        }
        $duration = $this->request->getPost('durasi');

        if (!is_string($start) || !preg_match('/^[1-9]\d{3}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?$/D', $start)) {
            return ['', ''];
        }
        $start = str_replace('T', ' ', $start);
        if (strlen($start) === 16) {
            $start .= ':00';
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $start);
        if (!$parsed || $parsed->format('Y-m-d H:i:s') !== $start) {
            return ['', ''];
        }
        if ($duration === 'Penuh') {
            $end = $parsed->setTime(17, (int) $parsed->format('N') <= 4 ? 0 : 30);
        } else {
            $minutes = filter_var($duration, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1440]]);
            if ($minutes === false) {
                return [$start, ''];
            }
            $end = $parsed->modify("+$minutes minutes");
        }
        if ($end <= $parsed) {
            return [$start, ''];
        }
        return [$start, $end->format('Y-m-d H:i:s')];
    }

    protected function buildValidationRules(bool $isOnline): array
    {
        $rules = [
            'nama_keg' => 'required|min_length[3]|max_length[100]',
            'ruangan_id' => 'required|integer',
            'waktu_mulai' => 'required|valid_date[Y-m-d H:i:s]',
            'waktu_selesai' => 'required|valid_date[Y-m-d H:i:s]',
        ];
        $rules['jumlah_peserta'] = $isOnline
            ? 'permit_empty'
            : 'required|integer|greater_than[0]';
        return $rules;
    }

    protected function normalizeFasilitasLainnya(?string $value): string
    {
        return trim(preg_replace('/^(?:\s*Lainnya\s*:\s*)+/i', '', $value ?? '') ?? '');
    }

    protected function resolveFasilitas(): string|false|null
    {
        $fasilitas = $this->request->getPost('fasilitas') ?? [];
        $other = $this->request->getPost('fasilitas_lainnya') ?? '';
        if (!is_array($fasilitas) || !array_is_list($fasilitas)
            || !is_string($other) || !mb_check_encoding($other, 'UTF-8') || mb_strlen($other, 'UTF-8') > 200) {
            return false;
        }
        foreach ($fasilitas as $item) {
            if (!is_string($item)) {
                return false;
            }
        }

        $key = array_search('Lainnya', $fasilitas, true);
        if ($key !== false) {
            $other = $this->normalizeFasilitasLainnya($other);
            if ($other !== '') {
                $fasilitas[$key] = 'Lainnya: ' . $other;
            }
        }

        return $fasilitas === [] ? null : json_encode($fasilitas);
    }

    private function queueNewMeeting(array $meeting, array $room): void
    {
        if (!env('whatsapp.enabled', true)) {
            return;
        }
        $employee = empty($meeting['pegawai_id']) ? null : $this->pegawaiModel->find($meeting['pegawai_id']);
        if (!$this->sendWhatsAppToGroup(
            MeetingNotice::newMessage($meeting, $room, $employee),
            ['meta_kind' => 'new_meeting', 'meta_meeting_id' => $meeting['id']],
            $this->scheduleNewMeetingGroupNotification($meeting['waktu_mulai']),
        )) {
            throw new RuntimeException('Could not queue the new meeting notice.');
        }
    }

    /**
     * H-2 schedule for the new-meeting group notification:
   * fires two days before $waktuMulai at 09:00 local time.
   * Past H-2 (meeting <2 days away) collapses to "now" so we never miss it.
   */
    protected function scheduleNewMeetingGroupNotification(
        string $waktuMulai,
        ?int $now = null
    ): string {
        return MeetingNotice::scheduledAt($waktuMulai, $now);
    }

    private function mayHaveAnnounced(int $meetingId): bool
    {
        return db_connect()->table('wa_message_queue')->select('id')
            ->where('meta_kind', 'new_meeting')->where('meta_meeting_id', $meetingId)
            ->where('to_number', MeetingNotice::groupId())
            ->whereIn('status', ['sent', 'processing', 'needs_review'])
            ->get(1)->getRowArray() !== null;
    }

    private function refreshGroupNotices(array $before, array $after, array $room): void
    {
        if (!env('whatsapp.enabled', true) || strtotime($after['waktu_selesai']) <= time()
            || in_array($after['status'], ['rejected', 'cancelled'], true)) {
            return;
        }
        $id = (int) $after['id'];
        $employee = empty($after['pegawai_id']) ? null : $this->pegawaiModel->find($after['pegawai_id']);
        (new WaMessageQueueModel())->refreshPendingNewNotice(
            $id,
            MeetingNotice::newMessage($after, $room, $employee),
            $this->scheduleNewMeetingGroupNotification($after['waktu_mulai']),
        );
        if ($this->mayHaveAnnounced($id)) {
            $this->notifyGroupEditIfChanged($before, $after, $id);
        }
    }

    /**
     * Build a field-by-field diff of meeting editable columns.
     * Returns array of [label, before, after] for fields that actually
     * changed; empty array if nothing in the whitelisted set differs.
   * Fasilitas compared as a sorted set; waktu rendered for humans.
     */
    protected function buildMeetingEditDiff(array $before, array $after): array
    {
        $diff = [];

        if (($before['nama_keg'] ?? null) !== ($after['nama_keg'] ?? null)) {
            $diff[] = ['label' => 'Nama Kegiatan', 'before' => (string) ($before['nama_keg'] ?? '-'), 'after' => (string) ($after['nama_keg'] ?? '-')];
        }

        if ((string) ($before['jumlah_peserta'] ?? '') !== (string) ($after['jumlah_peserta'] ?? '')) {
            $diff[] = [
                'label' => 'Jumlah Peserta',
                'before' => (string) ($before['jumlah_peserta'] ?? '-'),
                'after'  => (string) ($after['jumlah_peserta'] ?? '-'),
            ];
        }

        if (($before['waktu_mulai'] ?? null) !== ($after['waktu_mulai'] ?? null)
            || ($before['waktu_selesai'] ?? null) !== ($after['waktu_selesai'] ?? null)) {
            $beforeWaktu = $this->formatWaktuRange(
                $before['waktu_mulai'] ?? null,
                $before['waktu_selesai'] ?? null
            );
            $afterWaktu = $this->formatWaktuRange(
                $after['waktu_mulai'] ?? null,
                $after['waktu_selesai'] ?? null
            );
            $diff[] = ['label' => 'Waktu', 'before' => $beforeWaktu, 'after' => $afterWaktu];
        }

        if ((string) ($before['ruangan_id'] ?? '') !== (string) ($after['ruangan_id'] ?? '')) {
            $diff[] = [
                'label' => 'Ruangan',
                'before' => $this->resolveRuanganLabel($before['ruangan_id'] ?? null),
                'after'  => $this->resolveRuanganLabel($after['ruangan_id'] ?? null),
            ];
        }
        if (($before['status'] ?? null) === 'approved' && ($after['status'] ?? null) === 'pending') {
            $diff[] = ['label' => 'Status', 'before' => 'approved', 'after' => 'pending'];
        }
        if ((string) ($before['zoom_join_url'] ?? '') !== (string) ($after['zoom_join_url'] ?? '')) {
            $diff[] = [
                'label' => 'Tautan Zoom',
                'before' => empty($before['zoom_join_url']) ? 'Belum tersedia' : 'Tautan lama',
                'after' => empty($after['zoom_join_url']) ? 'Dilepas' : 'Cek detail meeting di MeetingKu',
            ];
        }

        $beforeFasilitas = $this->normalizeFasilitasForDisplay($before['fasilitas'] ?? null);
        $afterFasilitas  = $this->normalizeFasilitasForDisplay($after['fasilitas'] ?? null);
        if ($beforeFasilitas !== $afterFasilitas) {
            $diff[] = ['label' => 'Fasilitas', 'before' => $beforeFasilitas, 'after' => $afterFasilitas];
        }

        return $diff;
    }

    /**
     * Render the edit WhatsApp message: header line, meeting context,
     * then a "Sebelum → Menjadi" line per changed field.
     */
    protected function renderMeetingEditMessage(array $after, array $diff, ?string $ruanganName, ?string $ruanganTipe, ?string $pegawaiName): string
    {
        $tempat = trim(($ruanganName ?? '-') . ' - ' . ($ruanganTipe ?? ''), " -");
        $waktu  = $this->formatWaktuRange($after['waktu_mulai'] ?? null, $after['waktu_selesai'] ?? null);
        $oleh   = $pegawaiName ?? '-';

        $lines = [
            '*[Meetingku]*',
            'Terdapat edit detail meeting',
            '',
            '*Nama Kegiatan*: ' . ($after['nama_keg'] ?? '-'),
            '*Tempat*: ' . $tempat,
            '*Waktu*: ' . $waktu,
            '*Oleh*: ' . $oleh,
            '',
            '*Perubahan*:',
        ];

        foreach ($diff as $change) {
            $lines[] = '• *' . $change['label'] . '*: ' . $change['before'] . ' → ' . $change['after'];
        }

        return implode("\n", $lines);
    }

    /**
     * Enqueue the edit-notification when the gate is open. Compares
     * the row before the update with the new payload, and short-circuits
     * if the whitelisted editable fields are all unchanged.
     */
    protected function notifyGroupEditIfChanged(array $before, array $after, int $meetingId): void
    {
        $diff = $this->buildMeetingEditDiff($before, $after);
        if ($diff === []) {
            log_message('info', 'Group edit notif skipped for meeting ' . $meetingId . ' (no whitelisted field changed)');
            return;
        }

        $ruangan = !empty($after['ruangan_id']) ? $this->ruanganModel->find($after['ruangan_id']) : null;
        $pegawai = !empty($after['pegawai_id']) ? $this->pegawaiModel->find($after['pegawai_id']) : null;

        $message = $this->renderMeetingEditMessage(
            $after,
            $diff,
            $ruangan['nama_ruangan'] ?? null,
            $ruangan['tipe'] ?? null,
            $pegawai['nama'] ?? null
        );

        (new WaMessageQueueModel())->supersedePendingNotices($meetingId, ['edit_meeting']);
        if (!$this->sendWhatsAppToGroup($message, [
            'meta_kind' => 'edit_meeting',
            'meta_meeting_id' => $meetingId,
            'meta_revision' => MeetingNotice::revision($after, 'edit_meeting'),
        ])) {
            throw new RuntimeException('Could not queue the meeting edit notice.');
        }
    }

    private function notifyGroupZoomLink(array $before, array $after): void
    {
        $id = (int) $after['id'];
        if (!env('whatsapp.enabled', true)
            || (string) ($before['zoom_join_url'] ?? '') === (string) ($after['zoom_join_url'] ?? '')
            || !$this->mayHaveAnnounced($id)) {
            return;
        }
        (new WaMessageQueueModel())->supersedePendingNotices($id, ['meeting_zoom_link']);
        if (!$this->sendWhatsAppToGroup(MeetingNotice::zoomLinkMessage($after), [
            'meta_kind' => 'meeting_zoom_link',
            'meta_meeting_id' => $id,
            'meta_revision' => MeetingNotice::revision($after, 'meeting_zoom_link'),
        ])) {
            throw new RuntimeException('Could not queue the group Zoom link notice.');
        }
    }

    protected function formatWaktuRange(?string $mulai, ?string $selesai): string
    {
        if (empty($mulai) || empty($selesai)) {
            return '-';
        }
        $start = strtotime($mulai);
        $end   = strtotime($selesai);
        if ($start === false || $end === false) {
            return '-';
        }

        return date('d M Y H:i', $start) . ' - ' . date(date('Y-m-d', $start) === date('Y-m-d', $end) ? 'H:i' : 'd M Y H:i', $end);
    }

    protected function resolveRuanganLabel($ruanganId): string
    {
        if (empty($ruanganId)) {
            return '-';
        }
        $row = $this->ruanganModel->find($ruanganId);
        if (!$row) {
            return '#' . $ruanganId;
        }

        return ($row['nama_ruangan'] ?? '-') . ' - ' . ($row['tipe'] ?? '-');
    }

    protected function normalizeFasilitasForDisplay(?string $value): string
    {
        $decoded = MeetingNotice::facilities($value);
        if ($decoded === []) {
            return '-';
        }
        sort($decoded, SORT_STRING);

        return implode(', ', $decoded);
    }


    // ── Zoom / WhatsApp helpers ─────────────────────────────────────
    protected function sendWhatsAppToGroup(string $message, array $meta = [], ?string $scheduledAt = null): bool
    {
        return $this->sendWhatsAppMessage(MeetingNotice::groupId(), $message, $meta, $scheduledAt);
    }


    protected function extractZoomMeetingIdFromUrl(string $zoomUrl): ?string
    {
        $parts = parse_url($zoomUrl);
        if ($parts === false) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!preg_match('/(^|\.)zoom\.us$/', $host)) {
            return null;
        }

        $path = trim((string) ($parts['path'] ?? ''), '/');
        if ($path === '') {
            return null;
        }

        if (preg_match('/(?:^|\/)j\/(\d{9,15})(?:\/|$)/', $path, $match) === 1) {
            return $match[1];
        }

        if (preg_match('/(?:^|\/)wc\/(\d{9,15})(?:\/|$)/', $path, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    protected function generateStartToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    protected function buildManualZoomUpdateData(
        string $zoomJoinUrl,
        ?string $zoomMeetingId,
        array $meeting,
        ?array $sourceMeeting
    ): array {
        $canonicalJoinUrl = $sourceMeeting['zoom_join_url'] ?? $zoomJoinUrl;

        return [
            'zoom_join_url' => $canonicalJoinUrl,
            'zoom_meeting_id' => $zoomMeetingId,
            'zoom_start_url' => $sourceMeeting === null && $zoomMeetingId === ($meeting['zoom_meeting_id'] ?? null)
                ? ($meeting['zoom_start_url'] ?? null)
                : null,
            'zoom_source_meeting_id' => isset($sourceMeeting['id']) ? (int) $sourceMeeting['id'] : null,
            'start_token' => !empty($meeting['start_token'])
                ? $meeting['start_token']
                : $this->generateStartToken(),
        ];
    }

    protected function findSharedZoomSource(?string $zoomMeetingId, int $excludeId): ?array
    {
        if (empty($zoomMeetingId)) {
            return null;
        }

        return $this->meetingModel
            ->where('zoom_meeting_id', $zoomMeetingId)
            ->where('id !=', $excludeId)
            ->where('zoom_source_meeting_id', null)
            ->where('start_token IS NOT NULL')
            ->orderBy('zoom_start_url IS NULL', 'ASC', false)
            ->orderBy('waktu_mulai', 'ASC')
            ->first();
    }

    private function isZoomHostSource(array $meeting): bool
    {
        return ManagedZoom::isManagedRoot($meeting);
    }

    private function zoomHostSource(array $meeting): ?array
    {
        if ($this->isZoomHostSource($meeting)) {
            return $meeting;
        }
        $root = $this->findSharedZoomSource($meeting['zoom_meeting_id'], (int) $meeting['id']);
        return $root !== null && $this->isZoomHostSource($root) ? $root : null;
    }

    private function finishZoomRemoval(array $meeting): bool
    {
        try {
            return $this->managedZoom->remove($meeting);
        } catch (\Throwable $e) {
            log_message('error', 'Managed Zoom cleanup failed: ' . $e->getMessage());

            return false;
        }
    }

    // ── Controller actions ──────────────────────────────────────────

    public function calendar()
    {
        $loggedIn = (bool) session()->get('logged_in');
        $admin = $loggedIn && $this->isAdmin();
        $viewerId = $loggedIn ? (int) session()->get('pegawai_id') : null;
        $view = $this->request->getGet('view');
        $view = in_array($view, ['dayGridMonth', 'timeGridWeek', 'timeGridDay'], true) ? $view : 'dayGridMonth';
        $today = new DateTimeImmutable('today');
        $date = $this->queryDate('date', $today) ?? $today;
        $roomId = $this->requestedRoomId();

        $anchor = $view === 'dayGridMonth' ? $date->modify('first day of this month') : $date;
        $start = $view === 'timeGridDay' ? $anchor : $anchor->modify('monday this week');
        $days = match ($view) {
            'dayGridMonth' => (int) $start->diff($anchor->modify('last day of this month')->modify('sunday this week'))->days + 1,
            'timeGridWeek' => 7,
            'timeGridDay' => 1,
        };
        $end = $start->modify("+$days days");
        $rows = $this->meetingModel->calendarMeetings(
            $start->format('Y-m-d H:i:s'),
            $end->format('Y-m-d H:i:s'),
            $roomId,
            $loggedIn,
            $admin,
        );
        if ($loggedIn) {
            $this->response->setHeader('Cache-Control', 'private, no-store');
        }

        $events = array_map(fn (array $row): array => $this->calendarEvent($row, $viewerId, $admin), $rows);
        return view('meeting/calendar', [
            'pageTitle' => 'Kalender',
            'calendarDate' => $date->format('Y-m-d'),
            'calendarStart' => $start->format('Y-m-d'),
            'calendarDays' => $days,
            'calendarView' => $view,
            'roomId' => $roomId,
            'ruangan' => $this->ruanganModel->getActiveRooms(),
            'isAdmin' => $admin,
        ] + $this->meetingDialogs('calendar', [
            'date' => $this->request->getGet('date') !== null ? $date->format('Y-m-d') : null,
            'view' => $this->request->getGet('view') !== null ? $view : null,
            'room' => $roomId,
        ], $events, $start->format('Y-m-d'), $end->format('Y-m-d')));
    }

    private function approvedMeeting(?int $id): ?array
    {
        if (!$id || !session()->get('logged_in') || !$this->isAdmin()) {
            return null;
        }

        // Approval can remove the row from a filtered list. Reload its new version for the next action.
        $meeting = $this->meetingModel->getMeetingDetails($id);
        if (!$meeting || $meeting['status'] !== 'approved' || !in_array($meeting['tipe'], ['Online', 'Hybrid'], true)
            || strtotime($meeting['waktu_selesai']) <= time()) {
            return null;
        }

        return $this->calendarEvent($meeting, null, true);
    }

    private function calendarEvent(array $meeting, ?int $viewerId, bool $admin): array
    {
        $canManage = $admin || ($viewerId !== null && $viewerId > 0 && $viewerId === (int) $meeting['pegawai_id']);
        $showDetails = $canManage || array_key_exists('nama_pegawai', $meeting);
        $props = [
            'ruangan' => $meeting['nama_ruangan'],
            'ruangan_id' => isset($meeting['ruangan_id']) ? (int) $meeting['ruangan_id'] : null,
            'tipe' => $meeting['tipe'],
            'status' => $meeting['status'],
            'pegawai' => $meeting['nama_pegawai'] ?? null,
            'jumlah_peserta' => $showDetails ? $meeting['jumlah_peserta'] : null,
            'fasilitas' => $showDetails ? implode(', ', MeetingNotice::facilities($meeting['fasilitas'] ?? null)) : '',
            'canManage' => $canManage,
        ];
        if ($canManage) {
            $props['bookingVersion'] = MeetingModel::formVersion($meeting);
            $props['waktu_mulai_ts'] = strtotime($meeting['waktu_mulai']);
            $props['waktu_selesai_ts'] = strtotime($meeting['waktu_selesai']);
            $props['zoom_join_url'] = $meeting['zoom_join_url'];
            $props['hasZoomMeeting'] = !empty($meeting['zoom_meeting_id']);
            if ($props['hasZoomMeeting'] && $meeting['status'] === 'approved' && !empty($meeting['start_token'])) {
                $props['zoomHostUrl'] = base_url('zoom/start/' . $meeting['start_token']);
            }
        }
        if ($admin) {
            foreach (['status_changed_by_name', 'status_changed_at', 'last_edited_by_name', 'last_edited_at', 'created_by_name', 'created_at'] as $key) {
                $props[$key] = $meeting[$key] ?? null;
            }
        }
        return [
            'id' => $meeting['id'],
            'title' => $meeting['nama_keg'],
            'start' => str_replace(' ', 'T', $meeting['waktu_mulai']),
            'end' => str_replace(' ', 'T', $meeting['waktu_selesai']),
            'extendedProps' => $props,
        ];
    }

    public function upcoming()
    {
        $loggedIn = (bool) session()->get('logged_in');
        $roomId = $this->requestedRoomId();
        $today = date('Y-m-d 00:00:00');
        $tomorrow = date('Y-m-d 00:00:00', strtotime('tomorrow'));
        $data['today_meetings'] = $this->paginate(
            $this->meetingModel->scheduleList($today, $tomorrow, $roomId, $loggedIn),
            'today',
        );
        $data['upcoming_meetings'] = $this->paginate(
            $this->meetingModel->scheduleList($tomorrow, null, $roomId, $loggedIn),
            'upcoming',
        );
        $data['pager'] = service('pager')->only(['room', 'page_today', 'page_upcoming']);
        $data['ruangan'] = $this->ruanganModel->getActiveRooms();
        $data['roomId'] = $roomId;
        $data['isAdmin'] = $loggedIn && $this->isAdmin();
        $data['pageTitle'] = 'Meeting terjadwal';
        $filters = ['room' => $roomId] + $this->pageNumbers(['page_today', 'page_upcoming']);
        $viewerId = $loggedIn ? (int) session()->get('pegawai_id') : null;
        $events = [];
        foreach (['today_meetings', 'upcoming_meetings'] as $group) {
            foreach ($data[$group] as $row) {
                $events[] = $this->calendarEvent($row, $viewerId, $data['isAdmin']);
            }
        }
        $data += $this->meetingDialogs('upcoming', $filters, $events);
        if ($loggedIn) {
            $this->response->setHeader('Cache-Control', 'private, no-store');
        }
        return view('meeting/upcoming', $data);
    }

    private function pageNumbers(array $keys): array
    {
        $pages = [];
        foreach ($keys as $key) {
            $pages[$key] = filter_var($this->request->getGet($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        }
        return $pages;
    }

    private function requestedRoomId(): ?int
    {
        return filter_var($this->request->getGet('room'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    private function queryDate(string $name, DateTimeImmutable $default): ?DateTimeImmutable
    {
        $raw = $this->request->getGet($name);
        return $raw === null || $raw === '' ? $default : $this->validDate($raw);
    }

    private function validDate(mixed $raw): ?DateTimeImmutable
    {
        if (!is_string($raw) || !preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $raw) || $raw >= '9999-01-01') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        return $date !== false && $date->format('Y-m-d') === $raw ? $date : null;
    }

    private function paginate(BaseBuilder $builder, string $group): array
    {
        $pager = service('pager');
        $total = $builder->countAllResults(false);
        $perPage = $pager->getPerPage($group);
        $pager->store($group, $pager->getCurrentPage($group), $perPage, $total);
        $offset = ($pager->getCurrentPage($group) - 1) * $perPage;
        return $total === 0 ? [] : $builder->get($perPage, $offset)->getResultArray();
    }

    public function all()
    {
        if (!session()->get('logged_in') || !$this->isAdmin()) {
            return redirect()->to('auth/login');
        }

        $this->response->setHeader('Cache-Control', 'private, no-store');

        $monday = new DateTimeImmutable('monday this week');
        $start = $this->queryDate('start_date', $monday);
        $end = $this->queryDate('end_date', $monday->modify('+6 days'));
        if ($start === null || $end === null || $end < $start || $end > $start->modify('+365 days')) {
            return redirect()->to('meeting/all')->with('error', 'Pilih periode tanggal yang valid dengan maksimal 366 hari.');
        }

        $status = $this->request->getGet('status');
        $status = in_array($status, ['pending', 'approved', 'rejected', 'cancelled'], true) ? $status : 'all';
        $query = $this->request->getGet('q');
        $query = is_string($query) ? mb_substr(trim($query), 0, 100) : '';
        $range = $this->request->getGet('range');
        $data['filters'] = [
            'start_date' => $start->format('Y-m-d'),
            'end_date' => $end->format('Y-m-d'),
            'status' => $status,
            'q' => $query,
            'range' => in_array($range, ['today', 'week', 'month', 'pending'], true) ? $range : 'custom',
        ];
        $builder = $this->meetingModel->reportList(
            $start->format('Y-m-d H:i:s'),
            $end->modify('+1 day')->format('Y-m-d H:i:s'),
            $status,
            $query,
        );
        $format = $this->request->getGet('format');
        if ($format === 'csv') {
            return $this->downloadMeetingReport($builder);
        }
        if ($format === 'print') {
            $data['meetings'] = $builder->get();
            return view('meeting/print', $data);
        }
        $data['meetings'] = $this->paginate($builder, 'default');
        $data['handoverMode'] = $this->request->getGet('handover') === '1';
        $handover = $this->meetingModel->handoverCandidates(date('Y-m-d H:i:s'), $this->accountAccess->settings());
        $data['handoverCandidates'] = $data['handoverMode'] ? $this->paginate($handover, 'handover') : [];
        $data['handoverCount'] = $data['handoverMode'] ? service('pager')->getTotal('handover') : $handover->countAllResults(false);
        $handoverIdRows = $data['handoverMode']
            ? $data['handoverCandidates']
            : ($data['handoverCount'] > 0 ? $handover->get()->getResultArray() : []);
        $data['handoverIds'] = [];
        foreach ($handoverIdRows as $candidate) {
            $data['handoverIds'][(int) $candidate['id']] = true;
        }
        $data['pendingMeetings'] = (!$data['handoverMode'] && $status !== 'pending')
            ? $this->meetingModel->pendingTriageList(10)->get()->getResultArray()
            : [];
        $data['pageTitle'] = 'Semua kegiatan';
        $data['isAdmin'] = true;
        $filters = array_intersect_key($data['filters'], $this->request->getGet()) + $this->pageNumbers(['page']);
        if ($data['handoverMode']) {
            $filters += ['handover' => '1'] + $this->pageNumbers(['page_handover']);
        }
        $events = [];
        $data['meetingEventMap'] = [];
        $data['pendingEventMap'] = [];
        foreach ($data['meetings'] as $idx => $row) {
            $data['meetingEventMap'][$idx] = count($events);
            $events[] = $this->calendarEvent($row, null, true);
        }
        foreach ($data['pendingMeetings'] as $idx => $row) {
            $data['pendingEventMap'][$idx] = count($events);
            $events[] = $this->calendarEvent($row, null, true);
        }
        $data += $this->meetingDialogs('all', $filters, $events);
        $data['pager'] = service('pager')->only(['page', 'start_date', 'end_date', 'status', 'q', 'range', 'handover', 'page_handover']);
        return view('meeting/all', $data);
    }

    private function downloadMeetingReport(BaseBuilder $builder)
    {
        $file = fopen('php://temp', 'w+b');
        fputcsv($file, ['Nama Kegiatan', 'Ruangan', 'Waktu', 'Status'], ',', '"', '');
        $results = $builder->get();
        while ($meeting = $results->getUnbufferedRow('array')) {
            $row = [
                $meeting['nama_keg'],
                $meeting['nama_ruangan'] . ' (' . $meeting['tipe'] . ')',
                date('d M Y H:i', strtotime($meeting['waktu_mulai'])) . ' – ' . date('H:i', strtotime($meeting['waktu_selesai'])),
                ucfirst($meeting['status']),
            ];
            // Keep text as text when opening the report in a spreadsheet.
            $row = array_map(static fn (string $value): string => preg_match('/^[\x00-\x20]*[=+@-]/', $value) ? "'" . $value : $value, $row);
            fputcsv($file, $row, ',', '"', '');
        }
        rewind($file);
        $content = stream_get_contents($file);
        fclose($file);
        return $this->response->download('meetingku-' . date('Y-m-d') . '.csv', $content, true)
            ->setHeader('Cache-Control', 'private, no-store');
    }

    public function create()
    {
        if (!session()->get('logged_in')) {
            return redirect()->to('auth/login');
        }
        $form = $this->consumeFormToken('create');
        if ($form === null) {
            $this->takeRetry('meeting/calendar');
            return redirect()->to('meeting/calendar')->with('error', 'Form tidak valid atau sudah dikirim. Buka kembali kalender.');
        }

        $this->takeRetry($form['target']);
        $data = $this->submittedBooking(true);
        if (is_string($data)) {
            return $this->retryForm($form, $data);
        }
        $ruanganId = $data['ruangan_id'];
        $data += [
            'pegawai_id' => (int) session()->get('pegawai_id'),
            'created_by' => (int) session()->get('pegawai_id'),
            'status' => 'pending'
        ];

        try {
            $result = $this->meetingModel->writeBooking(function () use ($data, $ruanganId): bool {
                if (!$this->authorizeBookingWrite($data['created_by'], $data, allowOwner: true)) {
                    return false;
                }
                $room = $this->ruanganModel->lockBookingRoom($ruanganId);
                if ($room === null) {
                    return false;
                }
                $this->meetingModel->setValidationRules($this->buildValidationRules($room['tipe'] === 'Online'));
                $id = $this->meetingModel->insert($data);
                if ($id === false) {
                    return false;
                }
                $this->queueNewMeeting($data + ['id' => (int) $id], $room);

                return true;
            });
            if (!$result) {
                return $this->retryForm($form, 'Meeting gagal dibuat. Periksa data dan pastikan ruangan masih aktif.', $this->meetingModel->errors());
            }

            return redirect()->to($form['target'])->with('success', $data['nama_keg'] . ' menunggu persetujuan admin.')
                ->with('meeting_result', 'Meeting tersimpan');
        } catch (\Throwable $e) {
            log_message('error', 'Meeting creation failed: ' . $e->getMessage());
            return $this->retryForm($form, 'Gagal membuat meeting.');
        }
    }

    public function edit($id = null)
    {
        if (!session()->get('logged_in')) {
            return redirect()->to('auth/login');
        }

        $meeting = $this->meetingModel->getMeetingDetails($id);
        $target = 'meeting/edit/' . ($meeting['id'] ?? $id);
        $handoverError = $this->takeActionResult($target)['error'] ?? null;
        if (!$meeting) {
            if ($handoverError !== null) {
                return $this->actionRedirect(error: 'Meeting tidak ditemukan', target: 'meeting/all?handover=1');
            }
            return redirect()->to('/upcoming')->with('error', 'Meeting tidak ditemukan');
        }

        $currentPegawaiId = (int) session()->get('pegawai_id');
        if (!$this->isAdmin() && ((int) $meeting['pegawai_id'] !== $currentPegawaiId
            || !$this->ownerIsEligible($currentPegawaiId))) {
            return redirect()->back()->with('error', 'Anda tidak memiliki akses untuk mengedit meeting ini');
        }

        $data['meeting'] = $meeting;
        $data['ruangan'] = $this->ruanganModel->getActiveRooms();
        $assigned = array_filter($data['ruangan'], static fn (array $room): bool => (int) $room['id'] === (int) $meeting['ruangan_id']);
        if ($assigned === []) {
            $data['ruangan'][] = $this->ruanganModel->find($meeting['ruangan_id']);
        }
        $data['isAdmin'] = $this->isAdmin();
        $data['canHandover'] = $this->isAdmin() && in_array($meeting['status'], ['pending', 'approved'], true)
            && strtotime($meeting['waktu_selesai']) > time() && !$this->ownerMayUseApp((int) ($meeting['pegawai_id'] ?? 0));
        $data['handoverEmployees'] = $data['canHandover'] ? $this->assignableEmployees() : [];
        $data['handoverError'] = $handoverError;
        $data += $this->bookingForm('edit:' . $meeting['id'], $target, MeetingModel::formVersion($meeting));
        $data['pageTitle'] = 'Edit meeting';
        return view('meeting/edit', $data);
    }

    public function update($id = null)
    {
        if (!session()->get('logged_in')) {
            return redirect()->to('auth/login');
        }

        $meeting = $this->meetingModel->find($id);
        if (!$meeting) {
            return redirect()->to('/upcoming')->with('error', 'Meeting tidak ditemukan');
        }

        $currentPegawaiId = (int) session()->get('pegawai_id');
        if (!$this->isAdmin() && ((int) $meeting['pegawai_id'] !== $currentPegawaiId
            || !$this->ownerIsEligible($currentPegawaiId))) {
            return redirect()->back()->with('error', 'Anda tidak memiliki akses untuk mengupdate meeting ini');
        }

        $target = 'meeting/edit/' . $meeting['id'];
        $this->takeRetry($target);
        $form = $this->consumeFormToken('edit:' . $meeting['id']);
        if ($form === null || !$this->matchesBookingVersion($meeting) || $form['version'] !== $this->request->getPost('booking_version')) {
            return redirect()->to($target)->with('error', self::STALE_FORM);
        }

        $data = $this->submittedBooking(false);
        if (is_string($data)) {
            return $this->retryForm($form, $data);
        }
        $ruanganId = $data['ruangan_id'];
        $data += [
            'last_edited_by' => (int) session()->get('pegawai_id'),
            'last_edited_at' => date('Y-m-d H:i:s'),
        ];

        try {
            $result = $this->meetingModel->withZoomWrite($meeting, null, function () use ($id, $meeting, $data, $ruanganId): string|false {
                $detach = false;
                $sync = false;
                $shared = false;
                $current = $this->meetingModel->writeBooking(function () use ($id, $meeting, $data, $ruanganId, &$detach, &$sync, &$shared): array|false {
                    if (!$this->authorizeBookingWrite($data['last_edited_by'], $meeting, allowOwner: true)) {
                        return false;
                    }
                    $room = $this->ruanganModel->lockBookingRoom($ruanganId, (int) $meeting['ruangan_id']);
                    if ($room === null || ($meeting['status'] === 'approved' && $room['tipe'] !== 'Online'
                        && $this->ruanganModel->hasApprovedOverlap($ruanganId, $data['waktu_mulai'], $data['waktu_selesai'], (int) $id))) {
                        return false;
                    }
                    $this->meetingModel->setValidationRules($this->buildValidationRules($room['tipe'] === 'Online'));
                    $scheduleChanged = $meeting['waktu_mulai'] !== $data['waktu_mulai'] || $meeting['waktu_selesai'] !== $data['waktu_selesai'];
                    $shared = !empty($meeting['zoom_meeting_id']) && $this->meetingModel->hasOtherZoomBookings($meeting);
                    $detach = !empty($meeting['zoom_join_url']) && ($room['tipe'] === 'Offline' || ($shared && $scheduleChanged));
                    if ($detach) {
                        if (!$this->meetingModel->detachZoomBooking($meeting, $data + $this->emptyZoomFields())) {
                            return false;
                        }
                        $this->managedZoom->stageRemove($meeting);
                    } elseif (!$this->meetingModel->update($id, $data)) {
                        return false;
                    }
                    $current = $this->meetingModel->find($id);
                    $this->refreshGroupNotices($meeting, $current, $room);
                    $sync = !$detach && !$shared && $this->isZoomHostSource($meeting)
                        && ($scheduleChanged || $meeting['nama_keg'] !== $current['nama_keg']);
                    if ($sync) {
                        $this->managedZoom->stageSync($current);
                    }

                    return $current;
                });
                if ($current === false) {
                    return false;
                }
                if ($detach && !$this->finishZoomRemoval($meeting)) {
                    return 'Meeting diperbarui. Penghapusan sesi Zoom lama belum tuntas.';
                }
                if ($detach && $shared) {
                    return 'Meeting diperbarui. Tautan Zoom bersama dilepas dari jadwal ini.';
                }
                if ($sync) {
                    try {
                        if ($this->managedZoom->sync($current)) {
                            return 'Meeting diperbarui.' . $this->zoomNoticeResult($current, 'zoom_updated');
                        }
                    } catch (\Throwable $e) {
                        log_message('error', 'Managed Zoom schedule sync failed: ' . $e->getMessage());
                    }

                    return 'Meeting diperbarui. Jadwal Zoom belum sinkron.';
                }

                return 'Meeting berhasil diupdate';
            });
            if ($result === false) {
                return $this->retryForm($form, 'Meeting gagal diubah. Periksa data, status ruangan, dan bentrok jadwal.', $this->meetingModel->errors());
            }

            return redirect()->to('/upcoming')->with('success', $result);
        } catch (\Throwable $e) {
            log_message('error', 'Meeting update failed: ' . $e->getMessage());
            return $this->retryForm($form, 'Gagal mengupdate meeting. Muat ulang halaman dan coba lagi.');
        }
    }

    public function transfer($id = null)
    {
        if (!session()->get('logged_in') || !$this->isAdmin()) {
            return redirect()->to('auth/login');
        }
        $meeting = $this->meetingModel->find($id);
        if (!$meeting) {
            return $this->actionRedirect(error: 'Meeting tidak ditemukan', target: 'meeting/all?handover=1');
        }
        $target = 'meeting/edit/' . $meeting['id'];
        if (!in_array($meeting['status'], ['pending', 'approved'], true) || strtotime($meeting['waktu_selesai']) <= time()) {
            return $this->actionRedirect(error: 'Hanya meeting mendatang yang dapat dialihkan.', target: $target);
        }
        $targetId = filter_var($this->request->getPost('pegawai_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($targetId === false) {
            return $this->actionRedirect(error: 'Pilih pegawai penerima yang valid.', target: $target);
        }
        if (!$this->matchesBookingVersion($meeting)) {
            return $this->actionRedirect(error: 'Meeting sudah berubah. Muat ulang sebelum mengalihkan.', target: $target);
        }
        try {
            $result = $this->meetingModel->withZoomLocks((int) $id, [$meeting['zoom_meeting_id'] ?? ''], function () use ($id, $meeting, $targetId): bool {
                return (bool) $this->meetingModel->writeBooking(function () use ($id, $meeting, $targetId): bool {
                    $settings = $this->accountAccess->settings(true);
                    if (!$this->accountAccess->lockedAdmin($settings, (int) session('pegawai_id'))) {
                        return false;
                    }
                    $current = $this->meetingModel->find($id);
                    if ($current === null || MeetingModel::formVersion($current) !== MeetingModel::formVersion($meeting)
                        || !in_array($current['status'], ['pending', 'approved'], true)
                        || strtotime($current['waktu_selesai']) <= time()) {
                        return false;
                    }
                    $from = $this->accountAccess->employee((int) $current['pegawai_id'], true);
                    $to = $this->accountAccess->employee($targetId, true);
                    if (AccountAccess::canUseApp($from, $settings) || !AccountAccess::assignable($to, $settings)) {
                        return false;
                    }
                    $from ??= ['id' => 0, 'nama' => 'Tidak diketahui'];
                    $history = $this->appendHandoverHistory($current, $from, $to);
                    $changed = $this->meetingModel->update((int) $id, [
                        'pegawai_id' => $targetId,
                        'handover_history' => $history,
                        'start_token' => $current['start_token'] === null ? null : $this->generateStartToken(),
                        'last_edited_by' => (int) session()->get('pegawai_id'),
                        'last_edited_at' => date('Y-m-d H:i:s'),
                    ]);
                    if (!$changed) {
                        return false;
                    }
                    $queue = new WaMessageQueueModel();
                    $queue->cancelPendingPersonal([(int) $from['id'], $targetId], (int) $id);
                    $saved = $this->meetingModel->find($id);
                    $queue->transferPendingEdits($current, $saved);
                    $room = $this->ruanganModel->find($saved['ruangan_id']);
                    $this->refreshGroupNotices($current, $saved, $room ?? []);
                    $this->sendWhatsAppToPegawai($saved, 'meeting_handover');
                    return true;
                });
            });
        } catch (\Throwable $e) {
            log_message('error', 'Meeting handover failed for booking {id}.', ['id' => (int) $id]);
            $result = false;
        }
        if (!$result) {
            return $this->actionRedirect(error: 'Meeting gagal dialihkan. Muat ulang data dan pilih pegawai aktif.', target: $target);
        }
        return $this->actionRedirect(success: 'Penanggung jawab meeting berhasil dialihkan.', target: 'meeting/all?handover=1');
    }

    public function delete($id = null)
    {
        if (!session()->get('logged_in')) {
            return redirect()->to('auth/login');
        }

        $meeting = $this->meetingModel->find($id);
        if (!$meeting) {
            return $this->actionRedirect(error: 'Meeting tidak ditemukan');
        }

        $currentPegawaiId = (int) session()->get('pegawai_id');
        if (!$this->isAdmin() && ((int) $meeting['pegawai_id'] !== $currentPegawaiId
            || !$this->ownerIsEligible($currentPegawaiId))) {
            return $this->actionRedirect(error: 'Anda tidak memiliki akses untuk menghapus meeting ini');
        }
        if (!$this->matchesBookingVersion($meeting)) {
            return $this->actionRedirect(error: 'Meeting sudah berubah. Muat ulang sebelum menghapus.');
        }

        try {
            $result = $this->meetingModel->withZoomWrite($meeting, null, function () use ($meeting, $currentPegawaiId): string|false {
                $deleted = $this->meetingModel->writeBooking(function () use ($meeting, $currentPegawaiId): bool {
                    if (!$this->authorizeBookingWrite($currentPegawaiId, $meeting, allowOwner: true, requireEligibleOwner: false)
                        || !$this->meetingModel->detachZoomBooking($meeting)) {
                        return false;
                    }
                    $this->managedZoom->stageRemove($meeting);

                    return true;
                });
                if (!$deleted) {
                    return false;
                }

                return $this->finishZoomRemoval($meeting)
                    ? 'Meeting berhasil dihapus'
                    : 'Meeting dihapus. Penghapusan sesi Zoom lama belum tuntas.';
            });
            if ($result === false) {
                return $this->actionRedirect(error: 'Gagal menghapus meeting.');
            }
        } catch (\Throwable $e) {
            log_message('error', 'Meeting deletion failed: ' . $e->getMessage());
            return $this->actionRedirect(error: 'Gagal menghapus meeting.');
        }

        return $this->actionRedirect(success: $result, title: 'Meeting dihapus');
    }

    public function updateStatus($id = null)
    {
        $meeting = $this->meetingModel->find($id);
        if (!$meeting) {
            return $this->actionRedirect(error: 'Meeting tidak ditemukan');
        }

        $status = $this->request->getPost('status');
        $currentPegawaiId = (int) session()->get('pegawai_id');
        $isOwner = (int) $meeting['pegawai_id'] === $currentPegawaiId;

        if (!$this->isAdmin()) {
            if (!$isOwner || $status !== 'cancelled') {
                return $this->actionRedirect(error: 'Anda tidak memiliki akses untuk mengubah status meeting ini');
            }
        }

        if (!in_array($status, ['approved', 'rejected', 'pending', 'cancelled'], true)) {
            return $this->actionRedirect(error: 'Status tidak valid');
        }
        if (!$this->matchesBookingVersion($meeting)) {
            return $this->actionRedirect(error: 'Meeting sudah berubah. Muat ulang sebelum mengubah status.');
        }
        if ($status === $meeting['status']) {
            return $this->actionRedirect();
        }

        try {
            $this->meetingModel->setValidationRules([
                'status' => 'required|in_list[pending,approved,rejected,cancelled]'
            ]);

            $updateData = [
                'status' => $status,
                'status_changed_by' => (int) session()->get('pegawai_id'),
                'status_changed_at' => date('Y-m-d H:i:s'),
            ];

            $inactive = in_array($status, ['rejected', 'cancelled'], true);
            $detach = $inactive && !empty($meeting['zoom_join_url']);
            $result = $this->meetingModel->withZoomWrite($meeting, null, function () use ($id, $meeting, $inactive, $detach, $updateData): string|false {
                $updated = $this->meetingModel->writeBooking(function () use ($id, $meeting, $inactive, $detach, $updateData): bool {
                    if (!$this->authorizeBookingWrite(
                        $updateData['status_changed_by'],
                        $meeting,
                        allowOwner: $updateData['status'] === 'cancelled',
                        requireEligibleOwner: !$inactive,
                    )) {
                        return false;
                    }
                    $room = null;
                    if (!$inactive) {
                        $roomId = (int) $meeting['ruangan_id'];
                        $room = $this->ruanganModel->lockBookingRoom($roomId);
                        if ($room === null || strtotime($meeting['waktu_selesai']) <= time()
                            || ($updateData['status'] === 'approved' && $room['tipe'] !== 'Online'
                                && $this->ruanganModel->hasApprovedOverlap($roomId, $meeting['waktu_mulai'], $meeting['waktu_selesai'], (int) $id))) {
                            return false;
                        }
                    }
                    if ($detach) {
                        if (!$this->meetingModel->detachZoomBooking($meeting, $updateData + $this->emptyZoomFields())) {
                            return false;
                        }
                        $this->managedZoom->stageRemove($meeting);
                    } elseif (!$this->meetingModel->update($id, $updateData)) {
                        return false;
                    }
                    $current = $this->meetingModel->find($id);
                    if ($inactive) {
                        $announced = $this->mayHaveAnnounced((int) $id);
                        (new WaMessageQueueModel())->cancelPendingForMeeting((int) $id);
                        if ($announced && env('whatsapp.enabled', true) && strtotime($current['waktu_selesai']) > time()
                            && !$this->sendWhatsAppToGroup("*[Meetingku]*\nMeeting {$current['status']}: {$current['nama_keg']}\n"
                                . $this->formatWaktuRange($current['waktu_mulai'], $current['waktu_selesai']), [
                                    'meta_kind' => 'meeting_cancelled',
                                    'meta_meeting_id' => $id,
                                    'meta_revision' => MeetingNotice::revision($current, 'meeting_cancelled'),
                                ])) {
                            throw new RuntimeException('Could not queue the meeting status notice.');
                        }
                        if ($detach) {
                            $this->sendWhatsAppToPegawai($current, 'cancelled');
                        }
                    } elseif (in_array($meeting['status'], ['rejected', 'cancelled'], true)) {
                        (new WaMessageQueueModel())->supersedePendingNotices((int) $id, ['meeting_cancelled', 'cancelled']);
                        $this->queueNewMeeting($current, $room);
                    } else {
                        $this->refreshGroupNotices($meeting, $current, $room);
                    }
                    if (!$inactive) {
                        (new WaMessageQueueModel())->supersedePendingNotices((int) $id, ['meeting_approved']);
                        if ($current['status'] === 'approved') {
                            $this->sendWhatsAppToPegawai($current, 'meeting_approved');
                        }
                    }

                    return true;
                });
                if (!$updated) {
                    return false;
                }
                $message = match ($updateData['status']) {
                    'approved' => 'Meeting disetujui.',
                    'rejected' => 'Permintaan untuk ' . $meeting['nama_keg'] . ' ditolak.',
                    'pending' => 'Meeting menunggu persetujuan.',
                    'cancelled' => 'Meeting dibatalkan.',
                };

                return !$detach || $this->finishZoomRemoval($meeting)
                    ? $message : $message . ' Penghapusan sesi Zoom lama belum tuntas.';
            });
            if ($result === false) {
                return $this->actionRedirect(error: 'Status gagal diubah. Periksa ruangan dan jadwal meeting.');
            }

            return $this->actionRedirect(
                success: $result,
                title: $status === 'rejected' ? 'Meeting ditolak' : null,
                approvedId: $status === 'approved' ? (int) $meeting['id'] : null,
            );
        } catch (\Exception $e) {
            log_message('error', 'Meeting status update failed: ' . $e->getMessage());
            return $this->actionRedirect(error: 'Gagal mengupdate status meeting. Muat ulang halaman dan coba lagi.');
        }
    }

    public function sendZoom($id = null)
    {
        if (!$this->isAdmin()) {
            return $this->actionRedirect(error: 'Hanya admin yang dapat mengirim link Zoom');
        }

        $meeting = $this->meetingModel->find($id);
        if (!$meeting) {
            return $this->actionRedirect(error: 'Meeting tidak ditemukan');
        }
        if (!$this->matchesBookingVersion($meeting)) {
            return $this->actionRedirect(error: 'Meeting sudah berubah. Muat ulang sebelum membuat Zoom.');
        }

        if ($meeting['status'] !== 'approved') {
            return $this->actionRedirect(error: 'Meeting harus disetujui terlebih dahulu');
        }
        if (empty($meeting['pegawai_id']) || !$this->ownerIsEligible((int) $meeting['pegawai_id'])) {
            return $this->actionRedirect(error: 'Pemilik meeting tidak lagi memenuhi syarat akses. Alihkan meeting terlebih dahulu.');
        }

        if (strtotime($meeting['waktu_selesai']) <= time()) {
            return $this->actionRedirect(error: 'Tidak bisa membuat Zoom — meeting sudah selesai/lewat');
        }

        if (!empty($meeting['zoom_meeting_id'])) {
            return $this->actionRedirect(error: 'Zoom meeting sudah dibuat untuk meeting ini');
        }

        $ruangan = $this->ruanganModel->find($meeting['ruangan_id']);
        if (!$ruangan || !in_array($ruangan['tipe'], ['Online', 'Hybrid'])) {
            return $this->actionRedirect(error: 'Ruangan bukan tipe Online/Hybrid');
        }

        if (!$this->zoomLibrary->isEnabled()) {
            return $this->actionRedirect(error: 'Integrasi Zoom belum dikonfigurasi');
        }

        try {
            $actor = (int) session('pegawai_id');
            $notice = $this->meetingModel->withZoomWrite($meeting, null, function () use ($id, $meeting, $actor): ?string {
                $authorize = fn (): bool => $this->authorizeBookingWrite($actor, $meeting);
                $fields = $this->managedZoom->create($meeting, $authorize, function (array $fields) use ($id): bool {
                    $this->meetingModel->setValidationRules([]);

                    return $this->meetingModel->update($id, array_replace($fields, ['start_token' => $this->generateStartToken()]));
                });
                if ($fields === null) {
                    return null;
                }

                $current = $this->meetingModel->find($id);
                $notice = $this->zoomNoticeResult($current, 'zoom_created');
                try {
                    $this->notifyGroupZoomLink($meeting, $current);
                } catch (\Throwable $e) {
                    log_message('error', 'Could not queue group Zoom link notice for meeting {id}.', ['id' => $id]);

                    $notice .= ' Notifikasi grup gagal masuk antrean.';
                }

                return $notice;
            });
            if ($notice === null) {
                return $this->actionRedirect(error: 'Zoom belum terhubung. Periksa zoom:reconcile list sebelum mencoba lagi.');
            }

            $conflicts = $this->meetingModel->getConflictingZoomMeetings(
                $meeting['waktu_mulai'],
                $meeting['waktu_selesai'],
                (int) $id
            );

            $successMsg = 'Zoom meeting berhasil dibuat.' . $notice;
            if (!empty($conflicts)) {
                $conflictNames = array_map(fn($c) => $c['nama_keg'], $conflicts);
                $successMsg .= '. ⚠️ PERHATIAN: Ada Zoom lain di waktu yang sama: ' . implode(', ', $conflictNames);
            }

            return $this->actionRedirect(success: $successMsg, title: 'Sesi Zoom dibuat');
        } catch (\Exception $e) {
            log_message('error', 'Exception during sendZoom: ' . $e->getMessage());
            return $this->actionRedirect(error: 'Gagal membuat Zoom meeting. Muat ulang halaman dan coba lagi.');
        }
    }

    public function updateManualZoomJoin($id = null)
    {
        if (!$this->isAdmin()) {
            return $this->actionRedirect(error: 'Hanya admin yang dapat menginput link Zoom manual');
        }

        $meeting = $this->meetingModel->find($id);
        if (!$meeting) {
            return $this->actionRedirect(error: 'Meeting tidak ditemukan');
        }
        if (!$this->matchesBookingVersion($meeting)) {
            return $this->actionRedirect(error: 'Meeting sudah berubah. Muat ulang sebelum menyimpan link Zoom.');
        }

        if ($meeting['status'] !== 'approved') {
            return $this->actionRedirect(error: 'Link Zoom manual hanya bisa diinput untuk meeting approved');
        }
        if (empty($meeting['pegawai_id']) || !$this->ownerIsEligible((int) $meeting['pegawai_id'])) {
            return $this->actionRedirect(error: 'Pemilik meeting tidak lagi memenuhi syarat akses. Alihkan meeting terlebih dahulu.');
        }

        $ruangan = $this->ruanganModel->find($meeting['ruangan_id']);
        if (!$ruangan || !in_array($ruangan['tipe'], ['Online', 'Hybrid'])) {
            return $this->actionRedirect(error: 'Link Zoom manual hanya untuk ruangan Online/Hybrid');
        }

        if (strtotime($meeting['waktu_selesai']) <= time()) {
            return $this->actionRedirect(error: 'Meeting sudah selesai, link Zoom tidak dapat diubah');
        }

        $zoomJoinUrl = trim((string) $this->request->getPost('zoom_join_url'));
        if ($zoomJoinUrl === '') {
            return $this->actionRedirect(error: 'Link Zoom wajib diisi');
        }

        if (!filter_var($zoomJoinUrl, FILTER_VALIDATE_URL)) {
            return $this->actionRedirect(error: 'Format URL tidak valid');
        }

        $parts = parse_url($zoomJoinUrl);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || !preg_match('/(^|\.)zoom\.us$/', $host)) {
            return $this->actionRedirect(error: 'URL harus menggunakan domain Zoom (zoom.us)');
        }

        $this->meetingModel->setValidationRules([]);
        $zoomMeetingId = $this->extractZoomMeetingIdFromUrl($zoomJoinUrl);
        $sameSession = $zoomMeetingId === ($meeting['zoom_meeting_id'] ?? null);
        try {
            $actor = (int) session('pegawai_id');
            $message = $this->meetingModel->withZoomWrite($meeting, $zoomMeetingId, function () use ($id, $meeting, $zoomJoinUrl, $zoomMeetingId, $sameSession, $actor): string|false {
                $current = $this->meetingModel->writeBooking(function () use ($id, $meeting, $zoomJoinUrl, $zoomMeetingId, $sameSession, $actor): array|false {
                    if (!$this->authorizeBookingWrite($actor, $meeting)) {
                        return false;
                    }
                    $sourceMeeting = $sameSession && empty($meeting['zoom_source_meeting_id'])
                        ? null : $this->findSharedZoomSource($zoomMeetingId, (int) $id);
                    $data = $this->buildManualZoomUpdateData($zoomJoinUrl, $zoomMeetingId, $meeting, $sourceMeeting);
                    $updated = $sameSession
                        ? $this->meetingModel->update($id, $data)
                        : $this->meetingModel->detachZoomBooking($meeting, $data);
                    if (!$updated) {
                        return false;
                    }
                    if (!$sameSession) {
                        $this->managedZoom->stageRemove($meeting);
                    }

                    $saved = $this->meetingModel->find($id);
                    $this->notifyGroupZoomLink($meeting, $saved);

                    return $saved;
                });
                if ($current === false) {
                    return false;
                }
                $message = 'Link Zoom manual berhasil disimpan.';
                $previous = (string) ($meeting['zoom_join_url'] ?? '');
                if ($previous !== $current['zoom_join_url']) {
                    $message .= $this->zoomNoticeResult($current, $previous === '' ? 'zoom_manual_created' : 'zoom_manual_updated');
                }
                if (!$sameSession && !$this->finishZoomRemoval($meeting)) {
                    $message .= ' Penghapusan sesi Zoom lama belum tuntas.';
                }

                return $message;
            });
        } catch (\Exception $e) {
            log_message('error', 'Manual Zoom update failed: ' . $e->getMessage());
            return $this->actionRedirect(error: 'Gagal menyimpan link Zoom manual. Muat ulang halaman dan coba lagi.');
        }
        if ($message === false) {
            return $this->actionRedirect(error: 'Gagal menyimpan link Zoom manual.');
        }

        return $this->actionRedirect(success: $message, title: 'Tautan tersimpan');
    }

    public function refreshZoom($id = null)
    {
        if (!session()->get('logged_in')) {
            return redirect()->to('auth/login');
        }

        $meeting = $this->meetingModel->find($id);
        if (!$meeting || empty($meeting['zoom_meeting_id'])) {
            return redirect()->back()->with('error', 'Meeting tidak memiliki Zoom');
        }
        if (empty($meeting['pegawai_id']) || !$this->ownerIsEligible((int) $meeting['pegawai_id'])) {
            return redirect()->back()->with('error', 'Pemilik meeting tidak lagi memenuhi syarat akses. Alihkan meeting terlebih dahulu.');
        }

        $currentPegawaiId = (int) session()->get('pegawai_id');
        if (!$this->isAdmin() && (int) $meeting['pegawai_id'] !== $currentPegawaiId) {
            return redirect()->back()->with('error', 'Anda tidak memiliki akses');
        }
        if ($meeting['status'] !== 'approved') {
            return redirect()->back()->with('error', 'Meeting tidak dalam status disetujui.');
        }

        $meetingEnd = strtotime($meeting['waktu_selesai']);
        if (time() >= $meetingEnd) {
            return redirect()->back()->with('error', 'Meeting sudah selesai, link Host tidak tersedia');
        }

        $meetingStart = strtotime($meeting['waktu_mulai']);
        if (time() < ($meetingStart - 3600)) {
            return redirect()->back()->with('error', 'Link Host hanya tersedia 1 jam sebelum meeting dimulai');
        }

        $source = $this->zoomHostSource($meeting);
        if ($source === null) {
            return redirect()->back()->with('error', 'Meeting tidak memiliki link khusus host.');
        }

        try {
            $zoomData = $this->zoomLibrary->getMeeting($source['zoom_meeting_id']);
            if (!$zoomData || empty($zoomData['start_url'])) {
                return redirect()->back()->with('error', 'Gagal mengambil data Zoom meeting');
            }

            return $this->redirectToZoom($zoomData['start_url']);
        } catch (\Exception $e) {
            log_message('error', 'Exception during refreshZoom: ' . $e->getMessage());
            return redirect()->back()
                ->with('error', 'Gagal mengambil data Zoom meeting.');
        }
    }

    public function startHost($token = null)
    {
        if (empty($token)) {
            return redirect()->to('/')->with('error', 'Token tidak valid');
        }

        $meeting = $this->meetingModel->where('start_token', $token)->first();
        if (!$meeting || empty($meeting['zoom_meeting_id'])) {
            return $this->renderHostError('Link host tidak valid atau sudah kadaluarsa.');
        }

        if ($meeting['status'] !== 'approved') {
            return $this->renderHostError('Meeting tidak dalam status disetujui.');
        }
        if (empty($meeting['pegawai_id']) || !$this->ownerIsEligible((int) $meeting['pegawai_id'])) {
            return $this->renderHostError('Pemilik meeting tidak lagi memenuhi syarat akses.');
        }

        $now = time();
        $meetingEnd = strtotime($meeting['waktu_selesai']);
        if ($now >= $meetingEnd) {
            return $this->renderHostError('Meeting sudah selesai, link host tidak tersedia.');
        }

        $meetingStart = strtotime($meeting['waktu_mulai']);
        if ($now < ($meetingStart - 3600)) {
            $availableTime = date('d M Y, H:i', $meetingStart - 3600);
            $meetingTime   = date('d M Y, H:i', $meetingStart);
            return $this->renderHostError(
                "Link host hanya tersedia 1 jam sebelum meeting dimulai.<br>" .
                "Meeting: <strong>" . esc($meeting['nama_keg']) . "</strong><br>" .
                "Waktu meeting: {$meetingTime}<br>" .
                "Link aktif pada: {$availableTime}"
            );
        }

        $zoomMeeting = $this->zoomHostSource($meeting);
        if ($zoomMeeting === null) {
            return $this->redirectToZoom($meeting['zoom_join_url']);
        }

        try {
            $zoomData = $this->zoomLibrary->getMeeting($zoomMeeting['zoom_meeting_id']);
            if (!$zoomData || empty($zoomData['start_url'])) {
                return $this->redirectToZoom($meeting['zoom_join_url']);
            }

            return $this->redirectToZoom($zoomData['start_url']);
        } catch (\Exception $e) {
            log_message('error', 'Exception during startHost: ' . $e->getMessage());
            return $this->renderHostError('Terjadi kesalahan saat menghubungkan ke Zoom. Silakan coba lagi.');
        }
    }

    private function redirectToZoom(string $url)
    {
        return redirect()->to($url)
            ->setHeader('Cache-Control', 'private, no-store')
            ->setHeader('Referrer-Policy', 'no-referrer');
    }

    protected function renderHostError(string $message)
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $this->response->setHeader('Referrer-Policy', 'no-referrer');
        return view('meeting/host_error', ['message' => $message]);
    }

    private function zoomNoticeResult(array $meeting, string $type): string
    {
        try {
            return $this->sendWhatsAppToPegawai($meeting, $type)
                ? ' Notifikasi WhatsApp masuk antrean.'
                : ' Tidak ada notifikasi WhatsApp yang diantrekan.';
        } catch (\Throwable $e) {
            log_message('error', 'Could not queue Zoom notification for meeting {id}.', ['id' => $meeting['id']]);

            return ' Notifikasi WhatsApp gagal masuk antrean.';
        }
    }

    private function sendWhatsAppToPegawai(array $meeting, string $type): bool
    {
        if (!env('whatsapp.enabled', true) || empty($meeting['pegawai_id'])) {
            return false;
        }
        $pegawai = $this->accountAccess->recipient((int) $meeting['pegawai_id']);
        if (empty($pegawai['no_hp'])) {
            return false;
        }
        $namaKegiatan = $meeting['nama_keg'];
        if ($type === 'meeting_handover') {
            $message = MeetingNotice::handoverMessage($meeting);
        } elseif ($type === 'cancelled') {
            $waktu = $this->formatWaktuRange($meeting['waktu_mulai'], $meeting['waktu_selesai']);
            $message = "*[Meetingku]*\n❌ Meeting telah dibatalkan\n\n*Nama Kegiatan*: {$namaKegiatan}\n*Waktu*: {$waktu}\n\nLink Zoom untuk booking ini tidak berlaku.";
        } else {
            $ruangan = $this->ruanganModel->find($meeting['ruangan_id']);
            $tempat = ($ruangan['nama_ruangan'] ?? '') . ' - ' . ($ruangan['tipe'] ?? '');
            $waktu = $this->formatWaktuRange($meeting['waktu_mulai'], $meeting['waktu_selesai']);
            $title = match ($type) {
                'meeting_approved' => '✅ Meeting Anda disetujui',
                'zoom_created' => '✅ Link Zoom untuk meeting yang disetujui telah tersedia',
                'zoom_manual_created' => '✅ Link Zoom meeting telah tersedia',
                'zoom_manual_updated' => '📝 Link Zoom meeting telah diubah',
                'zoom_updated' => '📝 Jadwal Zoom meeting telah diubah',
                default => throw new RuntimeException('Unknown meeting notification type.'),
            };
            $message = "*[Meetingku]*\n{$title}\n\n*Nama Kegiatan*: {$namaKegiatan}\n*Tempat*: {$tempat}\n*Waktu*: {$waktu}";
            if (!empty($meeting['zoom_join_url'])) {
                $message .= "\n\n🔗 *Link Join (Peserta)*:\n" . $meeting['zoom_join_url'];
                if (!empty($meeting['start_token'])) {
                    $message .= "\n\n🖥️ *Link Host (H-1 jam)*:\n" . base_url('zoom/start/' . $meeting['start_token']);
                }
            }
        }
        $queued = $this->sendWhatsAppMessage($pegawai['no_hp'], $message, [
            'meta_kind' => $type,
            'meta_meeting_id' => $meeting['id'],
            'meta_pegawai_id' => $pegawai['id'],
            'meta_revision' => MeetingNotice::revision($meeting, $type),
        ]);
        if (!$queued) {
            throw new RuntimeException('Could not queue the applicant notice.');
        }

        return true;
    }

    protected function sendWhatsAppMessage(
        string $to,
        string $message,
        array $meta = [],
        ?string $scheduledAt = null
    ): bool {
        $queueId = (new WaMessageQueueModel())->insert([
            'to_number'        => $to,
            'message'          => $message,
            'meta_kind'        => $meta['meta_kind'] ?? null,
            'meta_meeting_id'  => isset($meta['meta_meeting_id']) ? (int) $meta['meta_meeting_id'] : null,
            'meta_pegawai_id'  => $meta['meta_pegawai_id'] ?? null,
            'meta_revision'    => $meta['meta_revision'] ?? null,
            'status'           => 'pending',
            'attempts'         => 0,
            'max_attempts'     => 3,
            'scheduled_at'     => $scheduledAt ?? date('Y-m-d H:i:s'),
        ], true);

        if ($queueId === false) {
            log_message('error', 'WhatsApp queue insert failed.');
            return false;
        }

        return true;
    }
}
