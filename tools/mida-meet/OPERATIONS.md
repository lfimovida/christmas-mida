# MIDA Meetings operational qualification

This is a local preparation runbook for LF-100505/LF-100512/LF-100519. It does not activate providers, IMAP, email delivery, deploys, or migrations.

## Current operational hold (LF-100505)

**NO-GO for real meetings.** The current Recall payload requests recording, Recall transcription and mixed audio streams at bot creation. Its greeting is a notice, not authorization; mute stops Mida's answers, not recording or STT. The local contract provides no proven way to join without provider capture and atomically enable capture after authorization. No provider documentation or account was contacted in this preparation.

Real creation and processing are therefore held in code, including standalone/invite creation and recovered meetings. No environment variable or HTTP `valid` claim unlocks capture. Synthetic dependency injection is only test infrastructure, not participant authorization. Do not remove this hold until both an approved authorization procedure and a verified provider mechanism exist. A late-join callback can arrive after provider capture: stopping local STT or leaving after that event cannot undo audio already captured by Recall. A one-human pilot does not remove this gate.

Authorization states are technical facts, not a chosen legal basis: pending, valid with evidence for the same generation, refused, revoked. Recording a technical check does not prove a person's identity or consent. No UI, role, checkbox, bot join, meeting owner or transcript phrase is designated as the authority in this release. Missing/corrupt state, stale generation, restart or an uncovered participant must fail closed. Refusal/revocation must not be overwritten by retries.

## Before an approved installation

1. Confirm the target Coolify/Docker host, Node image, Laravel release and rollback image. The worker requires Node 20+ (the current image uses Node 24).
2. Create two persistent mounts owned by worker UID/GID 1000: `DATA_DIR=/data` for meeting state, callback replay/outbox, retention state, knowledge snapshots and IMAP guard state; `ASSETS_DIR=/assets` read-only for approved avatar assets. Back up/restore these with the Laravel database, Laravel private `storage`, release pair and recoverable secret versions (including APP_KEY) before cutover. Restoring only worker data is insufficient.
3. Provide secrets through the platform secret store only: Laravel worker URL/token, worker webhook secret, Recall/Azure credentials and approved callback origins/media hosts. Never put them in this repository or an image.
4. Run `node tools/mida-meet/scripts/qualification-check.mjs` from the repository. This is a static contract check; PASS is evidence of source compatibility, not provider or infrastructure readiness.

## Runtime contract

Run one worker replica until shared-volume locking and durability have been proven. Laravel must reach the worker API with its configured bearer token. Worker callbacks use the per-meeting callback token and must be HTTPS with an approved origin. Keep the Laravel scheduler running for `mida-meetings:purge` and sync work; supervise a queue consumer if an asynchronous driver has been approved.

The checked-in Laravel stack currently uses `QUEUE_CONNECTION=sync` and has no queue consumer service (LF-100160). Do not switch the whole application to database/Redis based on the synthetic database-queue rehearsal: unrelated queued mail would stop without a supervised consumer. Confirm the chosen driver, consumer topology and the create job's 600-second timeout; for asynchronous queues the reservation/retry timeout must exceed the job timeout, and the supervisor stop grace must allow safe shutdown. A dedicated MIDA connection/queue would be a separate scoped implementation. The scheduler needs the same `MIDA_MEET_WORKER_URL` and token as app; both are now declared in compose. Do not log their values.

### Configuration checks on the approved host (not executed here)

Record PASS/FAIL and variable names only, never `docker inspect ...Config.Env`, `printenv`, full `config:show services` or secret values in evidence.

| Process | Required contract |
|---|---|
| Laravel app and scheduler/consumer | Same release, APP_KEY, APP_URL HTTPS, DB/storage/cache configuration; MIDA_MEET_WORKER_URL/TOKEN; approved meeting roles; MIDA remains at the explicitly approved enabled state |
| Worker | Node 24 image, lockfile install; MIDA_MEET_WORKER_TOKEN, WEBHOOK_SECRET (`whsec_` workspace verification secret), RECALL_API_KEY/approved EU RECALL_BASE, MIDA_AZURE_ENDPOINT/API_KEY/DEPLOYMENT, MIDA_SPEECH_KEY/REGION; pt-PT STT/approved voice |
| Networking | PUBLIC_URL HTTPS/WSS reachable by the approved provider/browser, callback origins HTTPS allowlist, approved media download hosts, internal Laravel-to-worker route; no public bearer/API logs |
| Persistent storage | DATA_DIR writable by UID1000, ASSETS_DIR mounted read-only, private Laravel storage and database persistent; free space, permissions and backup/restore proof |
| Disabled paths | MIDA_MEET_INVITES=0, MIDA_MEET_LEGACY_ADMIN=0, MIDA_MEET_ALLOW_UNSIGNED_RECALL=0, MIDA_MEET_ALLOW_HTTP=0; alert/email delivery held |

`assertConfig()` checks missing variable names without starting a server; execute it only inside the intended approved worker image with its secret store, not by copying an env file into an image. Example read-only command inside that container: `node --input-type=module -e "import {assertConfig} from './lib/config.js'; assertConfig(); console.log('Required names present; authorization still held')"`. Presence is not validity of credentials, region, prices or authorization. Healthz is liveness, never a GO signal. The Docker build context excludes `.env*`, local validation data and logs; do not build from another context or enable build-time secrets as ARGs.

Verify `php artisan schedule:list` contains all four MIDA commands (purge, creates, copies, reconcile). Inspect process health and timestamps of synthetic scheduled work in an isolated approved environment before real activation; do not run sync/purge against DEV as a configuration probe. Current callbacks require bearer, generation and delivery identity; test wrong token, stale generation, retry and token rotation with synthetic payloads. Verify the deployed reverse proxy preserves signature headers and exact raw bodies for Recall HTTP and WebSocket upgrades.

Retain the existing policy: recordings 30 days, transcript/events/participants/link 90 days, and the business minutes remain with the meeting until its normal deletion. Do not change these values during qualification.

## Recovery and rollback

On a worker restart, restore the same data volume and start the worker before replaying queued jobs; the durable callback outbox and replay cache must remain available. If callbacks fail, inspect the bounded retry/drop state and Laravel reconciliation before retrying. Do not create a replacement meeting automatically.

Before installation approval, specify an RPO/RTO and demonstrate a restore in a separate network/volume/database with intake and external egress disabled. Verify hashes/manifests, generation fences, callback replay without duplicate bots/events, copied artifacts/PDF access, knowledge approval and revocation, and the authorization hold after restart. Backups containing tokens/media require restricted encrypted storage and the existing retention/expurgo policy. Do not delete or shorten retention as part of this exercise.

MIDA tables may be MyISAM: a database dump relying only on `--single-transaction` is not a consistency guarantee. Quiesce writers and use a backup/locking/snapshot procedure that covers those tables and the corresponding private files together. Demonstrate recovery of encrypted fields with the correct APP_KEY, not merely that an archive opens.

Rollback is a paired release operation: stop intake, drain or preserve the callback outbox, stop the new worker, and restore the previous Laravel/worker image pair whose generation/schema contract matches the volume backup. Take and verify a backup of `DATA_DIR` and `ASSETS_DIR` before cutover; an old pre-generation worker must not be pointed at current state. Do not run rollback migrations or delete/reinitialize the data volume. Verify health, callback authentication, stale-generation rejection and a synthetic meeting fixture before considering a real meeting.

Keep real intake/provider egress blocked during rollback: the validated UX baseline predates the capture hold and must not be treated as authorization-safe merely because its UI passed. No automatic failover to the standalone prototype. Preserve evidence of any uncertain/unauthorized provider recording for the approved incident procedure; a local stop is not confirmation that provider recording stopped.

The old standalone prototype must remain disabled after the platform-driven worker is accepted. Remove its route/process only in a separately approved change after rollback is no longer required.

For the future approved cutover, record both Laravel and worker image digests, volumes and secret versions. Quiesce standalone intake first, account for existing/scheduled bots without creating replacements, transfer only approved knowledge/assets with hashes, then configure the integrated pair with legacy admin and invites off. Verify synthetically while real intake is held; make exactly one authorized intake live only after GO. Do not run the legacy `deploy.sh` as the integrated installation or point two workers at the same state. Its mount examples are source-contract evidence, not a qualified Coolify worker service.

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
