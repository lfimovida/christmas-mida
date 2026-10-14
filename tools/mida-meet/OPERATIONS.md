# MIDA Meetings operational qualification

This is a local preparation runbook for LF-100505/LF-100512/LF-100519. It does not activate providers, IMAP, email delivery, deploys, or migrations.

## Before an approved installation

1. Confirm the target Coolify/Docker host, Node image, Laravel release and rollback image. The worker requires Node 20+ (the current image uses Node 24).
2. Create two persistent mounts owned by the worker: `DATA_DIR=/data` for meeting state, callback replay/outbox, retention state and IMAP guard state; `ASSETS_DIR=/assets` read-only for approved avatar assets. Back up and restore both mounts together before any cutover.
3. Provide secrets through the platform secret store only: Laravel worker URL/token, worker webhook secret, Recall/Azure credentials and approved callback origins/media hosts. Never put them in this repository or an image.
4. Run `node tools/mida-meet/scripts/qualification-check.mjs` from the repository. This is a static contract check; PASS is evidence of source compatibility, not provider or infrastructure readiness.

## Runtime contract

Run one worker replica until shared-volume locking and durability have been proven. Laravel must reach the worker API with its configured bearer token. Worker callbacks use the per-meeting callback token and must be HTTPS with an approved origin. Keep queue workers and the Laravel scheduler running: the queue handles meeting jobs and the scheduler runs `mida-meetings:purge` and sync work.

Retain the existing policy: recordings 30 days, transcript/events/participants/link 90 days, and the business minutes remain with the meeting until its normal deletion. Do not change these values during qualification.

## Recovery and rollback

On a worker restart, restore the same data volume and start the worker before replaying queued jobs; the durable callback outbox and replay cache must remain available. If callbacks fail, inspect the bounded retry/drop state and Laravel reconciliation before retrying. Do not create a replacement meeting automatically.

Rollback is a paired release operation: stop intake, drain or preserve the callback outbox, stop the new worker, and restore the previous Laravel/worker image pair whose generation/schema contract matches the volume backup. Take and verify a backup of `DATA_DIR` and `ASSETS_DIR` before cutover; an old pre-generation worker must not be pointed at current state. Do not run rollback migrations or delete/reinitialize the data volume. Verify health, callback authentication, stale-generation rejection and a synthetic meeting fixture before considering a real meeting.

The old standalone prototype must remain disabled after the platform-driven worker is accepted. Remove its route/process only in a separately approved change after rollback is no longer required.

## IMAP and external activation gates

Keep `MIDA_MEET_INVITES=0`. Do not test credentials or contact an IMAP server. Enabling LF-100519 requires an identified mailbox, authorized credential validation, persistent guard state/key verification, single-replica control and explicit operational approval.

Recall, Azure, real knowledge documents, MP3/viseme/avatar assets, recordings, transcripts and minutes require separate approval and environment checks. Before activation, verify approved asset hashes and browser playback, provider callback signatures, storage ownership, retention acknowledgements/manifests and stale callback references after recovery. This runbook provides no evidence that those external prerequisites are complete.

## Qualification evidence

Attach the static check output, focused offline worker tests, Laravel/worker/frontend test results from the relevant release, image digest, mount/backup evidence, queue/scheduler health and rollback rehearsal. Keep customer data and real provider responses out of the qualification fixtures.

## Offline platform/browser rehearsal

`scripts/test-platform-integration.mjs` runs the actual Laravel HTTP kernel, database queue, worker API and installed Playwright-compatible browser against synthetic providers. Run it from the repository with `LF_MIDA_INTEGRATED_OFFLINE=1` and an installed test browser (`MIDA_TEST_BROWSER_EXECUTABLE`); it never downloads a browser. `MIDA_TEST_PHP` selects the PHP executable. The defaults match the Windows qualification workstation.

Use an isolated worktree without `.env`, `.env.testing` or cached application configuration. The harness refuses those files and verifies `APP_ENV=testing`, MySQL `test_lf_seguros` on loopback port 3416 and its actual data directory `.local-validation/mysql-data` before rebuilding the private schema. Never point it at an existing development database. It uses only synthetic credentials/accounts/tariffs, array mail and fake notifications. Installed PHP/Node/browser dependencies and the built frontend must already exist.

Ports 8431–8434 must be free. Separate UI and callback PHP processes reproduce a server worker pool on Windows; the CLI server cannot serve simultaneous requests. Each run uses a fresh worker directory, then restarts that same directory to check pending callback recovery. Results, screenshots, provider fixtures and private copied artifacts remain in ignored `.local-validation/integrated`. The recording is a transfer fixture, not a playable Zoom recording. Original copied bytes are checked against SHA-256 receipts; the downloaded minutes are checked against Laravel's normalized text.

The rehearsal checks concurrent creation/mute/transcription/minutes, signed synthetic audio streams, real 2D/3D MP3/viseme playback, restart without duplicate bots/events, copies/ACK/release, financial states/reconciliation/correction and role isolation. It does not prove real knowledge answers, provider billing/credits, participant consent or deployed volumes/backups. Keep those acceptance gates open. Confirm the intended production queue driver and supervise its workers separately; a local database queue is not evidence of a running production queue.
