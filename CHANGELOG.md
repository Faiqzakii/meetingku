# Changelog

All notable changes to MeetingKu will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- Optional Accounts sign-in with a local emergency administrator. In **Manajemen Pengguna → Tambah dari Menara**, administrators can search by name or NIP, then confirm one new SSO-only employee or link an existing account. Sign-in never adds users. Name/NIP updates for linked accounts are optional and can be previewed. MeetingKu never imports roles.
- [Unit 6500 automation](README.md#otomatisasi-unit-6500) lets administrators preview and independently enable linking eligible local employees and adding SSO-only employees. Both options default to off. Confirmation processes the current directory immediately, then successful syncs repeat the process. Bulk `menara:link --apply` is blocked while either option is on. Administrators require individual confirmation, emergency accounts cannot be linked and manual unlinks are excluded from automatic linking.
- Only accounts linked or created by this policy lose access when their unit changes or becomes unknown, even after automation stops. Sessions end and pending personal messages are cancelled. Returning employees retain manual blocks and need fresh approval for admin rights. Existing and manual links have no unit restriction. Meeting ownership and history remain unchanged.
- Revoke sessions and cancel pending personal WhatsApp messages when employees leave. Scheduled snapshots check for departures followed by a return. Manual recovery can skip that history and requires an access review. Returning administrators need local reconfirmation.
- Transfer upcoming meetings while preserving the creator, transfer history and pending group edits. Existing host tokens rotate on transfer. Personal handover alerts direct the new owner to the current schedule and links in MeetingKu.
- **Upgrade:** stop all writers, workers and schedulers, take a full backup and run `php spark migrate` before restarting with new images only. After `AddAccountsSso`, `AutomateMenara` and `AddMeetingOwnershipHistory`, `DisableMenaraAutoCreation` clears legacy provisioning settings without changing existing users or identity sync. Rollback does not restore those settings, but an old backup might. Check them before restarting older versions. Reversing earlier migrations loses access safeguards and ownership history without undoing account changes or transfers. Resolve suspended administrator grants before rollback or `AutomateMenara` will refuse to downgrade. See [setup and recovery](README.md#accounts-sso-dan-menara).
- **Unit policy migration:** `2027-01-02-000001_AddMenaraUnitPolicy.php` follows `DisableMenaraAutoCreation` and does not enroll existing links. Downgrade is blocked while either option is enabled or unit-managed accounts remain. Older code cannot enforce the unit restriction. Restore a matching pre-migration backup using the [recovery procedure](README.md#pemulihan-database) rather than clearing account markers.

### Fixed
- Create writable runtime directories in the app image so `meetingku-menara` can start without the web volume. [Rebuild the image and recreate the container](README.md#menara-restart-sebelum-sinkronisasi) if it restarts with only `""` in the logs.
- Return failed meeting edits to the original meeting and failed creations to the original calendar or schedule. Other tabs no longer inherit the form values. If the meeting changed, the editor shows the latest data instead.
- Keep meeting actions on the original calendar or filtered list across tabs. Approving an Online or Hybrid meeting still shows the Zoom options after it leaves the pending list. Failed transfers return to the same meeting.
- Keep already-open forms usable after a meeting action in another tab of the same login on browsers that support BroadcastChannel.
- Stop Menara sync at the last saved page when `data` is an object, including `{}`. Empty change lists (`[]`) remain valid.
- Reject invalid facility selections before saving or queuing WhatsApp messages. Meeting lists and forms skip non-text entries in older bookings. Older facility formats no longer cancel queued notices for unchanged meetings.
- Require a valid Menara cursor, a complete snapshot within 36 hours and a successful latest sync within 30 minutes for SSO activation, additions, links and ID replacements. Requests pending for more than 10 minutes also block these actions. Emergency sign-in and disabling SSO remain available. Review the local account and role in SSO settings before confirming. `menara:link` stays read-only unless given a single bare `--apply`.
- Reject invalid `menara:sync` arguments, including `--snapshot false` and `--snapshot 0`. Use no options, `--snapshot` or `--snapshot --skip-history` without values.
- Restore **Kirim Zoom** for eligible bookings with a manual link but no Zoom meeting ID. Administrators can confirm replacement or cancel to keep the link.
- **Database recovery:** before reopening access, rotate restored host tokens with `php spark zoom:rotate-host-tokens --apply` (omit `--apply` to preview), verify ownership and reconcile quarantined WhatsApp messages. Revoking sessions alone does not invalidate restored links. See [recovery steps](README.md#pemulihan-database).
- Require a working emergency administrator and an exact, unique 18-digit NIP for manual linking. Administrators can verify and replace a retired Menara ID without losing the account or meeting history. Replacement revokes sessions, cancels pending personal messages and suspends admin access pending separate approval.
- Reconcile missing status, NIP, name and unit even for absent or deleted employees without restoring access. Apply changes crossing the snapshot boundary together before updating linked accounts. Recovery with `--snapshot --skip-history` requires complete rows and disabled identity updates. See [snapshot recovery](README.md#jadwal-dan-pemulihan-data).
- Match Menara status exactly when listing meetings for handover.
- Recheck the caller's session and permissions inside meeting and room transactions. If access changes during Zoom creation, review the operation with `zoom:reconcile` before retrying.
- Use the meeting owner as the original creator when a legacy dump omits `created_by` and the target has that column. Preserve explicit values, including `NULL`. Protect emergency access and active SSO or automation settings during employee imports. See [import prerequisites](README.md#import-data-mysql-ke-postgresql).
- Show Zoom host links only to the booking owner and administrators in MeetingKu, rotate unexpired host tokens, and prevent shared Zoom sessions from being changed or deleted by one booking. The link itself works without signing in.
- Remove legacy session archives, dumps, and logs from the release. Upgrade CodeIgniter, PhpSpreadsheet, and PHPUnit and require PHP 8.2.
- Commit one WhatsApp claim before sending, quarantine uncertain outcomes for reconciliation, and make daily summary catch-up atomic and idempotent.
- Reject replayed meeting form tokens. Bound calendar and list queries and keep CSV/print exports independent of pagination.
- Bound employee XLSX imports; scope calendar assets, verify pinned CDN assets with SRI, and remove retired views and styles.
- Show full room names in a responsive table instead of truncating them in cards. Keep room search, type filters, and actions available.
- Open the read-only room agenda to employees and guests. Guests see approved meetings without requester names; room administration remains admin-only.
- Restore compact buttons with neutral hover shades and keep the Zoom link input and save action side by side in meeting dialogs.
- Share neutral button styles across the app, login, and print preview, with consistent filter states and touch targets.
- Use the shared table styles for the WhatsApp queue, enable keyboard scrolling in wide data tables, and show a no-results message when employee search matches nothing.
- Cancel unsent WhatsApp notifications when a meeting is deleted and refresh each queued agenda immediately before sending. Run the notification migration before restarting the worker.
- Refresh H-2 notifications after booking edits, reject obsolete or misdirected messages, and hold unresolved deliveries after restore.
- Reject stale edits and expired employee sessions. Check room availability and include overnight bookings in daily agendas.
- Track incomplete Zoom operations for reconciliation, and distinguish queued notifications from confirmed sends.
- Send approval confirmations to applicants instead of posting status-only edits to the WhatsApp group. Keep group notices for changes that affect participants.

### Changed — GOWA provider (2026-11-06)
- Replaced the WAHA adapter with external GOWA at `https://gowa.kaltarastats.id`, using case-sensitive device ID `Meetingku` through `X-Device-Id` on status and send requests. Device management/pairing remains in the external dashboard.
- App and worker now require backend-only `GOWA_USERNAME`/`GOWA_PASSWORD` for HTTP Basic Auth; `GOWA_BASE_URL` and `GOWA_DEVICE_ID` have the defaults above. `WAHA_*` settings are no longer read. Rebuild/recreate app and worker with the new environment.
- Read connection/login flags from `/app/status`, send `phone`/`message` to `/send/message`, and map `results.message_id` to queue history. Preserve group JIDs and convert legacy personal `@c.us` recipients to `@s.whatsapp.net`.
- Queue/history/retry/scheduler behavior is retained. This provider change needs no database migration; the separate inbound API/key removal below still requires its migration if not yet applied. Added deterministic adapter tests without network sends.

### Breaking removal — inbound API and MeetingKu keys (2026-10-23)
- Removed inbound meeting/rooms and WhatsApp message/queue APIs, API-key creation/revocation/management, and their dedicated authentication/throttling code. Removed routes are not replaced by unauthenticated endpoints. `API.md` is now a retirement notice; external callers must stop using the old API.
- Retained authenticated meeting/room CRUD UI, Zoom, internal notifications, WhatsApp status/dashboard UI, queue/history/retry, worker, scheduler, and the `/healthz` secure-cookie fix. Retained backend outbound `WAHA_API_KEY`; it is unrelated to the removed MeetingKu keys.
- Added forward migration `2026-10-23-000001_RemoveWhatsappApiKeys.php`: drop the queue `api_key_id` foreign key and column before dropping `wa_api_keys`. Existing queue/history rows and `wa_settings` remain. Internal producers and the MySQL dump importer no longer use/import API keys or queue key associations.
- **Upgrade:** take and validate a full database backup before deployment; quiesce writes, worker, and scheduler, then run `php spark migrate` with the new code and recreate services. Key credentials and queue-key associations are destroyed and unrecoverable without the pre-upgrade backup.
- **Rollback:** migration `down()` restores empty key schema and a nullable queue key FK/column only, not credentials/associations or removed API code. Full recovery requires matching old code and the pre-upgrade database backup. Reconcile already-sent messages before restarting a restored queue to avoid duplicate sends. See README for the full procedure.
- All four Compose services remain necessary; this removal requires no further container/volume deletion. The only previously retired service is the old `wa-sender` orphan; preserve old auth/session volumes and never use `down -v` or volume pruning for cutover.

The entries below record earlier changes in this development cycle. Their statements that API/key behavior or schema was unchanged and no database migration was needed describe the earlier WAHA provider/UI cutover only; they are superseded by the breaking removal above. Historical API hardening notes remain for reference, not current setup instructions.

### Changed
- Replaced the bundled Node/Baileys WhatsApp gateway with the existing external WAHA service at `https://waha.kaltarastats.id`. MeetingKu reads session status and sends text only; all session lifecycle/pairing actions now belong to the WAHA dashboard.
- App and worker use `WAHA_BASE_URL` (default above), required `WAHA_API_KEY` (plain token, not SHA-512 hash), and `WAHA_SESSION` (default `default`). Provider credentials stay server-side; public MeetingKu API authentication, message queue, retry/backoff, and database schema are unchanged. No database migration is required.
- Removed the bundled gateway source/service and Compose auth-volume declaration, while retaining existing app/proxy healthchecks and network topology. `/healthz` does not test WAHA connectivity.
- Normalize both string message IDs and WEBJS `id._serialized` responses before storing the provider ID, so successful WEBJS sends are not incorrectly retried.
- Removed the API Keys section and new-key flash display from the WhatsApp admin page; WAHA connection status now spans the page above the queue log. Backend API/key capabilities are unchanged.
- Refined the WAHA session card with a single semantic connection summary, responsive session details, and a keyboard-visible dashboard action. Working, starting, QR, stopped, failed, unknown, and status-fetch error states are distinct; queue and backend behavior are unchanged.
- Exclude the read-only `/healthz` route from CSRF cookie generation so internal HTTP probes work with production secure cookies enabled; form CSRF protection remains unchanged.

### Deployment migration
- Configure WAHA secrets in the deployment platform, ensure the named session already exists and is `WORKING` via the WAHA dashboard, then rebuild/recreate app and worker. The long-running worker must restart to load code/config; changed Compose environment requires recreation.
- Old Baileys auth/session data does not migrate; pair the account in WAHA. Stop/remove the old `wa-sender` orphan (`docker compose up -d --remove-orphans` for the same project), without deleting its auth volume/directories. Do not use `down -v` or volume pruning during cutover.
- Permit backend HTTPS access to WAHA with valid TLS, restrict API/dashboard access to trusted networks or source allowlists, and never expose the WAHA token to browser clients. See README for the full cutover procedure.


### Added
- **Client-side form validation with center alerts** (2026-06-15)
  - Global `showCenterAlert()` helper rendering modal alerts in viewport center
    (replaces server-only validation that produced opaque 303 redirects).
  - Auto form-guard on `<form class="js-validated">` enforcing `data-rule-*`
    attributes before submit; errors aggregated into a single dialog and
    focus jumps to the first invalid field.
  - Mirrors server rules on every form input so users get immediate feedback:
    - Meeting: `nama_keg` (3–100 char), `jumlah_peserta` (1–9999),
      `fasilitas_lainnya` (≤200 char) on both create and edit.
    - Pegawai: `nama` (3–100), `nip` (exactly 18 digits via regex),
      `username` (3–50), `password` (3–100), `no_hp` (digits/`+`/space, 8–20).
    - Ruangan: `nama_ruangan` (3–100).
    - Login: `username` (3–50), `password` (≥3).
  - Login page ships its own inline center-alert (it does not extend layout).

### Security
- **API Hardening** (2026-06-01)
  - Removed `plain_key` from database storage (only hash stored now)
  - API key authentication now header-only (`X-API-KEY`), removed query parameter fallback
  - Added rate limiting (60 requests/minute) to all API endpoints via Throttler filter
  - Sanitized error messages to prevent information leakage
  - Added failed authentication logging with IP address
  - Added `WaApiKeyService::generateMeetingKey()` for `mku_` prefixed keys

### Documentation
- Added comprehensive API documentation (`API.md`)
- Updated README.md with Public API section and security notes
- Updated AGENTS.md with API security guidelines
- Added CHANGELOG.md for version tracking

### Added
- CSRF exclusion for API routes (proper for API key authentication)
- Route group with throttle filter for all API endpoints

## [1.0.0] - Initial Release

### Features
- Meeting management (CRUD, calendar, upcoming/all views)
- Employee (pegawai) management with spreadsheet import
- Room (ruangan) management
- Zoom integration (automatic & manual link management)
- WhatsApp gateway integration via Node.js service
- WhatsApp API key management
- Message queue with retry mechanism
- Daily agenda scheduler (15:00 WITA)
- Docker Compose deployment (PHP-FPM, Nginx, worker, scheduler, wa-sender)
- PostgreSQL support (with MySQL import tool for migration)

### Technical
- CodeIgniter 4 framework (PHP 8.1+)
- PHPUnit 10 for testing
- Tailwind CSS + Bootstrap for UI
- FullCalendar for calendar views
- Baileys library for WhatsApp connection
