# mida-meet worker (LF-100512 P3)

Local Recall validation and selective `.env` loading: [current handoff](../../docs/lf-100512-100513-recall-local-validation-2026-10-20.md). `npm run check:recall` and `npm run check:local` print states only, without starting a worker or making provider calls. `start:local` is prepared for the future approved pilot; `npm start` still uses only the process environment. The real verifier/423 hold remains unchanged.

Current V1 preparation: [audio-only pilot, notices, role scope and remaining gates](../../docs/lf-100512-100513-v1-2026-10-20.md). Real services remain NO-GO.

See the [controlled pre-capture handoff](../../docs/lf-100512-100513-pre-capture-2026-10-20.md). It documents the platform state machine and remaining legal/provider gates; it does not authorize a real pilot.

**Operational hold (LF-100505): real capture/processing is blocked.** The integrated create path now requests controlled, no-recording admission (`recording_config: null`), but no approved legal verifier, upstream admission fence, roster source or qualified real provider mechanism exists. A greeting, mute command or HTTP `authorization.status=valid` does not authorize recording. `POST /api/meetings` remains held with `423` / `provider_pre_capture_unverified`; there is no environment switch to unlock it.

Controlled sessions use `requested → joining → awaiting_authorization → authorized → starting → capturing → stopping → stopped → closed`, failing to `blocked`. Legacy `pending`, `valid`, `refused`, `revoked` checks remain for synthetic compatibility only. The controlled runtime accepts authority solely from an explicitly injected server adapter, which is absent from the real defaults. It persists audit references, requires fresh verification, blocks after restart and holds private outbox items. No UI/HTTP approval authority has been invented. A local block does not prove that Recall has stopped an already running recording.

Use [OPERATIONS.md](OPERATIONS.md) for the installation gates and [REAL-REHEARSAL.md](REAL-REHEARSAL.md) for the first authorized Zoom protocol. Static qualification now prints `Operational GO: NO` separately from source-contract PASS. The previously validated UX branch remains available unchanged; no provider, IMAP, deployment or real credential was activated by this preparation.

Phase 1 protocol: every meeting has a durable generation UUID. State, events, minutes, manifests and
ACKs carry it. Deletion requires a terminal meeting and current-generation checksummed artifact ACKs.
Ambiguous bot creation is marked `creation_unknown` and requires `/reconcile` with Recall metadata
verification. Release receipts are stored under `DATA_DIR/releases` so DELETE can be retried safely.
Retention leaves unacknowledged artifacts in place and reports blocked cleanup.

The real-time half of «Mida nas reuniões». The platform (lf-seguros-web) owns meetings, permissions, pages,
events, minutes, email, costs and retention; this Node service owns only what needs a long-lived process:

Recall.ai bot (EU region) → raw meeting audio over a websocket → Azure STT pt-PT → wake word («Mida, …») →
answer (Azure OpenAI + read-only knowledge base of public documents) → Azure TTS → avatar page in the bot's
camera. At the end: Recall recording + Recall's diarised pt transcript → minutes written in 15-minute blocks
and merged.

Turn-taking (LF-100584): Mida answers only when called by name (or in the follow-up/confirmation windows), and
starts speaking only in a real pause (no `speech_on` open, no fresh STT partial for `MIDA_MEET_TURN_PAUSE_MS`).
She speaks sentence by sentence. When someone else speaks over her for `MIDA_MEET_BARGE_IN_MIN_SPEECH_MS`, the
TTS stops (synthesis aborted, `stop` flushes the page's audio) and the sentence is kept: «não, não, continua»,
«podes continuar», «diz, diz»… resume there with «Como dizia, …»; a new question drops the old answer. An
interruption is never the «sim» of a pending action: a confirmation question cut short is asked again, and a
«sim» that started before the question finished playing is never its answer. A barge-in stops only her current
speech (queued requests are still answered). Platform replies are never written to the meeting chat.

It started as the LF-100505 prototype (mida-meet.outsmartis.dev). The prototype's own admin panel and the
IMAP auto-join are still in the code, off by default (see env).

## API (platform → worker)

Every `/api/*` request needs `Authorization: Bearer $MIDA_MEET_WORKER_TOKEN`, otherwise `401`.
A meeting is keyed by the platform's `uuid` (on disk it is the same hex without dashes).

| Method and path | Body | Answer |
|---|---|---|
| `POST /api/meetings` | `{uuid, title, platform, join_url (https), variant: web_gpu\|web_4_core, language: "pt-PT", callback_url (https), callback_token, options: {proactive_chat, mute}, join_at?}` | `201 {bot_id, avatar_url}` (see «Creating» below); `202 {status: "joining", bot_id: null}` while Recall is still creating that uuid's bot; `409` uuid already used for another join_url; `422` invalid; `502` Recall refused; `503` worker full (`MIDA_MEET_MAX_MEETINGS`, `Retry-After: 60`) |
| `POST /api/meetings/{uuid}/actions` | `{action: mute\|unmute\|suggestions_on\|suggestions_off\|leave\|say\|simulate, text?, speaker?}` (`text` required for say/simulate) | `200 {ok, state}`; `404` unknown uuid; `422` bad action; `502` Recall error (leave) |
| `GET /api/meetings/{uuid}` | | state: `{uuid, status, recall_status, bot_id, started_at, ended_at, muted, suggestions, participants, avatars, stt, last_event_at, minutes_status, error, usage}` |
| `GET /api/meetings/{uuid}/artifacts/{recording\|transcript\|minutes}` | | streamed body (`video/mp4`, `text/plain`, `text/markdown`) of the current session, or `404` until it exists |
| `DELETE /api/meetings/{uuid}` | | `204`: every file of the meeting is deleted (call it once the platform copied the artifacts); `409` while joining/live |
| `POST /api/kb/reload` | | `{ok, kb_chunks}` after re-reading `DATA_DIR/kb.json`; `500` if the file is broken (the previous base stays) |
| `GET /healthz` (no auth) | | `{ok, kb_chunks, kb_empty, meetings: {live, joining, total}, recall_purge: {queued, failed}}` |

`status` is the platform's vocabulary: `joining` (created, scheduled, joining, waiting room), `live` (in the
call), `ended` (call ended, done, cancelled), `failed` (Recall fatal, or the bot could not be created).
The worker never sends `scheduled`: a bot with a future `join_at` is `joining` here, and the platform
derives «agendadas» from its own `join_at`.
`simulate` feeds a sentence through exactly the same path as live speech (testing without a call).

Creating, retries and failures:
- The create waits for Recall. If Recall has no capacity (507) that can take up to
  `RECALL_CAPACITY_RETRIES × RECALL_CAPACITY_RETRY_MS` (5 min by default). A platform that gives up earlier can
  POST the same body again: `202 {status: "joining", bot_id: null}` while the first create is still running,
  then `201 {bot_id, avatar_url, existing: true}` once the bot exists. A repeat never creates a second bot.
- Every repeat also replaces the stored `callback_url` and `callback_token`, so a rotated token takes effect at
  once, even for callbacks already queued.
- After `failed`, the same generation is refused (`409`). A fresh generation can use the same UUID only
  after the old generation's complete artifact manifest has been acknowledged. Released UUIDs and
  archived generations cannot be reused. The old session's files move to
  `DATA_DIR/meetings/<sid>/sessions/<n>/`. Artifacts and minutes only ever come from the current session.

Retention: `DELETE` and the daily sweep require a terminal meeting and checksummed artifact ACKs for
the current generation. Missing/pending/failed artifacts block deletion, including after the TTL;
the platform must copy and verify them first. Meeting folders are `0700` and their files `0600`
(they hold the callback token).

Recall entry points:
- `POST /webhook/recall?sid=…&generation=…` and `/ws/recall?sid=…&generation=…` verify Recall's
  `webhook-id`, `webhook-timestamp` and `webhook-signature` against the workspace verification secret
  (`WEBHOOK_SECRET`, `whsec_…`). HTTP signs the exact raw body; websocket upgrades sign an empty body.
  Timestamps must be within five minutes. A durable replay cache suppresses duplicate HTTP deliveries
  and refuses repeated websocket upgrades. Dispatch failures remain retryable; payloads must match
  the bot, sid and generation. See [Recall authentication](https://docs.recall.ai/docs/authenticating-requests-from-recallai).
  Unsigned query-token authentication requires `MIDA_MEET_ALLOW_UNSIGNED_RECALL=1` and a localhost
  `PUBLIC_URL`; it is only for synthetic local tests. Do not enable it on a shared service.
- `/avatar?s=…&t=…` and `/ws/avatar` use a per-meeting avatar token. The page gets mp3 and visemes, never a
  key. The token stops working once the meeting is `ended` or `failed`: open sockets are closed and both the
  page and a reconnect are refused.

## Callbacks (worker → platform)

`POST <callback_url>/events|state|minutes`, `Authorization: Bearer <callback_token>` (the one sent at
creation), JSON, header `X-Mida-Meet-Delivery: <uuid>:<n>` (same value on every retry of one request).

- `events`: `{uuid, events: [{seq, at, kind, text, speaker?, confidence?, rel?, …}]}`, batched (up to
  `MIDA_MEET_CALLBACK_MAX_BATCH` per request, flushed after `MIDA_MEET_CALLBACK_BATCH_MS`). `seq` is per
  meeting and gap-free. Kinds:
  - `transcript`: a final live line from Azure STT (`speaker` from Recall's speech events, `rel` seconds).
  - `mida_said`: what Mida said, `channel: voice|chat` (chat = no avatar page, or a proactive hint with `confidence`).
  - `decision`: the wake-word/answer log (`decision`: addressed, bare, mention, weak-confirmed, muted, answer,
    proactive-chat, proactive-skip, chat-fallback, greet, leave, turn-wait, turn-held, held-delivered, barge-in,
    interruption, resume-speech, dropped, chat-withheld, vad-missing…); utterances without a wake word are not sent.
  - `chat`: a participant's chat message in the meeting.
  - `state`: `text` = new status (`joining|live|ended|failed`) or `muted|unmuted|suggestions_on|suggestions_off`.
  - `error`: STT, LLM, TTS, Recall or download errors (the meeting goes on).
- `state`: `{uuid, status, recall_status, bot_id, started_at, ended_at, muted, suggestions, usage, error}`
  on every Recall status change, and on mute / suggestions changes.
  `usage = {recall_seconds, variant, stt_seconds, tts_chars, llm_tokens, estimated: ["recall_seconds"]}`:
  - `stt_seconds`: locally measured audio pushed to Azure STT (16 kHz mono).
  - `tts_chars`: locally submitted text characters sent to Azure TTS (the SSML wrapper is not counted).
  - `llm_tokens`: Azure OpenAI's observed `usage.total_tokens` summed over answers, wake checks, proactive
    judge, minutes and query embeddings.
  - `recall_seconds`: estimated, from the first in-call status to the end (Recall bills bot time; we only see
    status timestamps).
- `minutes`: `{uuid, transcript_ready, source, title, minutes_text (markdown, pt-PT), summary, participants,
  decisions[], tasks[{text, owner, due}], open_questions[], blocks, generated_at}`, sent once, when Recall's
  pt transcript has been downloaded and the 15-minute-block notes are merged. If that transcript does not
  arrive within `MIDA_MEET_TRANSCRIPT_WAIT_MS` (or Recall reports it failed), the minutes are written from the
  live Azure transcript and `transcript_ready` is `false`.

After the minutes, one last `state` goes out with the full `usage` (the minutes also cost LLM tokens), and
`minutes` carries `usage` too. Recording recovery remains pending across restarts and retries at most
96 times, 15 minutes apart, within 24 hours of the end (all three bounds are configurable). Missing URLs
and HTTP 404 remain pending, 408/429/5xx/network failures are temporary, other HTTP failures are final.
Exhaustion means failed recovery, never proof that no recording was produced. Pending/failed artifacts
continue to prevent release; copies, hashes and current-generation ACKs are still required.

Usage also carries `session` (the generation), monotonic `revision`, `schema_version`, `operations`,
`incomplete` and `unknown`. `usage.json` atomically checkpoints request intents before provider calls,
observed results, and STT at one-second intervals and clean closure. Restart with an unresolved request
or open audio stream preserves the measured lower bound and flags gaps. Corrupt/foreign ledgers are
preserved. Accounting errors do not stop voice; missing quantities remain unknown. Operation dimensions
include provider, deployment/model and token splits when available. These are local measurements and
estimates, not provider invoices. Laravel merges cumulative snapshots by generation/revision across all
ingestion paths; a decreasing counter never creates another financial session.

`retry_minutes` requires the current `generation` and an optional `request_id`; repeating the same ID
reuses its durable result, including after restart. Only failed minutes of terminal meetings can retry,
at most three manual attempts per generation. Laravel exposes this through the existing control policy
and retains pending receipts across HTTP timeouts. A receipt completes only after minutes are stored.

The isolated Laravel `MidaMeet/Finance` engine accepts explicit measurements and versioned tariff
snapshots (provider, service/model, unit, currency, exact decimal price, validity, provenance and
configured monetary precision). Calculations retain each snapshot for historical replay, keep
currencies separate, and expose usage quality separately from estimated cost. Missing units, prices,
time segmentation or meeting allocation produce unknown/partial results. Periods use start-inclusive,
end-exclusive bounds; an interval crossing a tariff/period boundary must be segmented from real
measurements, never proportionally invented. Invoice comparison reports differences or unallocated
amounts. Laravel now persists immutable tariff versions and cumulative calculation snapshots without
foreign keys to/from MIDA tables. Validity boundaries are canonical UTC strings; prices remain exact
decimals. Calculation identity includes the meeting/generation, persisted usage and tariff catalogue.
Replayed callbacks do not add another charge. New catalogue entries can price formerly unknown usage
in a new snapshot while previously priced components retain their frozen tariffs, including across
generations. Unsegmented changes retain the known lower bound and explicitly flag the remainder.
Token input/output have separate units (`input_token` / `output_token`, or their `million_*` variants).
Observed operation intervals support month allocation; legacy missing intervals stay unknown.

State/minutes ingestion attempts financial capture after usage is durable; failure does not reject the
callback. `php artisan mida-meetings:estimate-costs` retries from local persisted usage without provider
calls. Do not run this command or migrations in an unapproved environment. The initial existing-meeting
pages include component estimates and UTC monthly queries using only the latest cumulative snapshot.
The separate financial guard provisionally allows CEO and SuperAdmin read-only access, pending André's
validation. `/mida/financeiro` and `/mida/financeiro/estado` expose monthly aggregates by provider/service,
without meeting identities, timestamps, private metadata or tariff provenance. Financial access never
grants operational meeting access; details and artifacts still require the directly invoked meeting policy,
including for SuperAdmin. CEO keeps the existing global meeting scope. No Gate bypass grants meeting data.
There are no financial write/export routes, real prices/seeds, invoice imports, automatic
billing, limits or external alerts. No result is labelled reconciled by this persistence path.

Delivery uses a per-meeting outbox in `DATA_DIR/meetings/<sid>/outbox.json`. Each item is written to the file
before any attempt, items are sent in order (one request in flight per meeting), and a restart resumes from
the file. Event `text` is capped at 2000 characters.

| Platform answer | What happens to the item |
|---|---|
| `2xx` | Delivered and removed. |
| `409` | Counts as delivered (duplicate). |
| `410` | Dropped: the platform no longer knows the meeting. |
| Any other `4xx` (not `408`/`429`) | The platform rejects the payload. Dropped after `MIDA_MEET_CALLBACK_CLIENT_ERROR_ATTEMPTS` (3) attempts, so one bad item never blocks the meeting's later callbacks. |
| `5xx`, `408`, `429`, timeout, network error | Exponential backoff (`MIDA_MEET_CALLBACK_RETRY_MS` doubling up to `MIDA_MEET_CALLBACK_RETRY_MAX_MS`). Dropped once the item is older than `MIDA_MEET_CALLBACK_GIVE_UP_MS` (6 h). |

Every drop is logged and becomes an `error` event. If that event itself cannot be delivered, it is only
logged, so drop notices never loop.

## Environment

Secrets only ever come from the environment (in development-central, an env file outside the repo). None has a default.
A blank numeric variable counts as unset and uses the default. So do non-numeric and negative values.

| Variable | Default | Purpose |
|---|---|---|
| `MIDA_MEET_WORKER_TOKEN` | (required) | Bearer the platform sends on `/api/*` |
| `WEBHOOK_SECRET` | (required) | Token in the Recall webhook / websocket URLs |
| `RECALL_API_KEY` | (required) | Recall.ai API key |
| `RECALL_BASE` | `https://eu-central-1.recall.ai/api/v1` | Recall region (EU) |
| `RECALL_CAPACITY_RETRIES` | `10` | Attempts when Recall answers 507 (no bot capacity) |
| `RECALL_CAPACITY_RETRY_MS` | `30000` | Wait between those attempts (Recall's advice); the create request waits meanwhile |
| `MIDA_AZURE_ENDPOINT` | (required) | Azure OpenAI endpoint |
| `MIDA_AZURE_API_KEY` | (required) | Azure OpenAI key |
| `MIDA_AZURE_DEPLOYMENT` | (required) | Chat deployment |
| `MIDA_AZURE_API_VERSION` | `2024-10-21` | Azure OpenAI API version |
| `MIDA_AZURE_EMBEDDING_DEPLOYMENT` | (empty = no KB search) | Embeddings deployment for the knowledge base |
| `MIDA_AZURE_CHAT_TIMEOUT_MS` | `30000` | How long one Azure chat call may take before it counts as a failure |
| `MIDA_CHAT_FALLBACK_BASE_URL` | (empty = no second provider) | LF-101133: OpenAI-compatible base URL tried after an Azure chat failure (timeout/no connection, 401/403 — a rotated or revoked key —, 408, 429, 5xx), e.g. `https://api.mistral.ai/v1`. Never after another 4xx (400, 404) or a bad answer |
| `MIDA_CHAT_FALLBACK_API_KEY` | (empty = off) | Bearer key for that host |
| `MIDA_CHAT_FALLBACK_MODEL` | (empty = off) | Model name on that host, e.g. `mistral-medium-latest` |
| `MIDA_CHAT_FALLBACK_PROVIDER` | `mistral` | Provider name written to the usage ledger |
| `MIDA_CHAT_FALLBACK_TIMEOUT_MS` | `30000` | Timeout of the fallback call |
| `MIDA_SPEECH_KEY` | (required) | Azure Speech key (STT + TTS) |
| `MIDA_SPEECH_REGION` | `swedencentral` | Azure Speech region |
| `MIDA_SPEECH_VOICE` | `pt-PT-RaquelNeural` | TTS voice |
| `MIDA_TTS_TIMEOUT_MS` | `15000` | Positive synthesis deadline; timeout/abort closes the SDK and discards late audio |
| `MIDA_STT_LANGUAGE` | `pt-PT` | Default STT language (a meeting's `language` overrides it) |
| `BOT_NAME` | `Mida (LF)` | Bot name shown in the meeting (its own lines are ignored by name) |
| `PUBLIC_URL` | `http://localhost:3000` | Public base URL of this worker (avatar page, Recall webhooks) |
| `PORT` | `3000` | HTTP port |
| `DATA_DIR` | `./data` (`/data` in Docker) | Per-meeting files, outboxes, authorized knowledge snapshots |
| `ASSETS_DIR` | `./assets` (`/assets` in Docker) | Avatar model and fallback portrait |
| `MIDA_MEET_POLL_MS` | `20000` | Recall status polling per meeting (`0` = off) |
| `MIDA_MEET_TRANSCRIPT_WAIT_MS` | `1200000` | How long the minutes wait for Recall's pt transcript after the call |
| `MIDA_MEET_RECORDING_MAX_ATTEMPTS` | `96` | Maximum bounded attempts to recover a late Recall recording |
| `MIDA_MEET_RECORDING_RECOVERY_MS` | `86400000` | Recovery window after the call; exhaustion is `failed`, never `not_produced` |
| `MIDA_MEET_RECORDING_RETRY_MS` | `900000` | Minimum delay between recording recovery attempts |
| `MIDA_MEET_CALLBACK_BATCH_MS` | `2000` | Event batching window |
| `MIDA_MEET_CALLBACK_MAX_BATCH` | `50` | Events per request |
| `MIDA_MEET_CALLBACK_RETRY_MS` | `1000` | First retry delay |
| `MIDA_MEET_CALLBACK_RETRY_MAX_MS` | `300000` | Retry delay cap |
| `MIDA_MEET_CALLBACK_TIMEOUT_MS` | `15000` | Timeout per callback request |
| `MIDA_MEET_CALLBACK_GIVE_UP_MS` | `21600000` (6 h) | A callback still failing (5xx/408/429/network) after this long is dropped |
| `MIDA_MEET_CALLBACK_CLIENT_ERROR_ATTEMPTS` | `3` | Attempts before a callback the platform rejects (4xx) is dropped |
| `MIDA_MEET_RETENTION_DAYS` | `30` | The daily sweep deletes `ended`/`failed` meetings older than this |
| `MIDA_MEET_RECALL_DELETE_MEDIA` | off | `1` = once the platform ACKs a meeting's artifacts, ask Recall to delete that bot's media (`POST /bot/{id}/delete_media/`); retried with backoff from `DATA_DIR/recall-purge.json`, never blocks the minutes (LF-1845). Only 2xx/404 count as done; 409 and other errors are retried; 400/401/403 give up after 3 attempts, anything else after 20 (~3 days). A give-up is kept in that file under `failed` (bot id, sid, last status, attempts, first/last attempt) until a later success or until removed by hand; `/healthz` counts it in `recall_purge.failed`. **Limit:** the deletion is triggered only by the worker's own ACK of the artifacts and its later DELETE of an ACKed meeting. Erasing the meeting on the platform (`MidaMeeting::deleting`, `PurgeMidaMeetings`) does not call the worker, so a meeting erased before its ACK, or never ACKed (e.g. a failed recording), gets no Recall deletion: its media stays at Recall until the 720 h retention ends |
| `MIDA_MEET_MAX_MEETINGS` | `5` | Meetings joining or live at once; one more create gets `503` |
| `MIDA_MEET_TURN_PAUSE_MS` | `700` | Mida starts speaking only after nobody has been heard (VAD or STT partial) for this long |
| `MIDA_MEET_TURN_MAX_WAIT_MS` | `8000` | Longest she waits for that pause; then the answer is kept and only «Tenho uma resposta, digam «Mida» quando quiserem.» is said at the next pause (never the chat) |
| `MIDA_MEET_HELD_ANSWER_MS` | `120000` | How long a kept answer waits for «Mida» before it is dropped (logged as `dropped`) |
| `MIDA_MEET_PARALLEL_KB` | `1` | LF-101021: the knowledge-base answer starts together with the platform request; the platform's handled reply wins and the KB text is dropped (never for a «sim»/«não» follow-up). `0` = the old order (KB only after the platform fails) |
| `MIDA_MEET_HOLDING_AFTER_MS` | `2000` | LF-101022: the answer's text not ready this long after the question → she says the holding phrase once (only by voice, only at a pause, not in the minutes; logged as `holding`). `0` = off |
| `MIDA_MEET_HOLDING_PHRASE` | `Um momento…` | The holding phrase (wording is Francisco's call). Synthesised once per worker and voice, then reused |
| `MIDA_MEET_TURN_PARTIAL_HOLD_MS` | `800` | An STT partial counts as "someone is speaking" for this long |
| `MIDA_MEET_VAD_STALE_MS` | `30000` | A `speech_on` without `speech_off` after this long is treated as a lost event |
| `MIDA_MEET_BARGE_IN_MIN_SPEECH_MS` | `250` | Someone else's speech must last this long before her TTS stops (shorter = blip/noise) |
| `MIDA_MEET_INTERRUPTION_WINDOW_MS` | `15000` | The first phrase heard within this long after a barge-in is the interruption («continua» / new question) |
| `MIDA_MEET_ALLOW_HTTP` | off | `1` = accept `http://` callback URLs for 127.0.0.1/localhost only (local dev, tests) |
| `MIDA_MEET_LEGACY_ADMIN` | off | `1` = serve the prototype's admin panel on `/` (basic auth) |
| `ADMIN_USER` / `ADMIN_PASSWORD` | `andre` / (required with the flag) | Basic auth of that panel |
| `MIDA_MEET_INVITES` | off | `1` = IMAP auto-join by invitation (prototype feature) |
| `MIDA_IMAP_HOST` / `MIDA_IMAP_PORT` / `MIDA_IMAP_USER` / `MIDA_IMAP_PASSWORD` | – / `993` / – / – | Mailbox polled by the invites feature |
| `MIDA_INVITE_ALLOWLIST` | `*@lfimovida.pt,global@outsmartis.com` | Who may invite Mida |

## IMAP safety (LF-100519)

Keep `MIDA_MEET_INVITES=0`. The image defaults to off and the legacy deployment script explicitly
forces it off, even if its env file says otherwise. Neither the code nor these docs establish which
mailbox is installed: only the installed `MIDA_IMAP_HOST` and `MIDA_IMAP_USER` do. There is no default
host/user/password and no hardcoded `mida@lfimovida.pt` or `testes.site` mailbox selection.

The poller pins one IMAP `LOGIN` command over TLS, with protocol logging disabled. The first refusal,
including `[UNAVAILABLE]`, permanently suspends that password. Unknown outcomes and connection loss
or timeout during authentication are also suspended. Only a different password permits a new attempt;
changing host, port, user, flags, restarting or clicking an old resume URL cannot reset it. Passwords
previously refused remain blocked if selected again. No passwords or unkeyed password hashes are stored.

`DATA_DIR/imap-login-guard.json` stores HMAC fingerprints and retry state; the random 32-byte HMAC key is
in `DATA_DIR/imap-login-guard.key`. Both files are private (`0600` on Linux). Keep the key and state together
on the **same persistent volume across restarts/redeployments**. Missing, corrupt or mismatched storage
fails closed. An existing legacy `invites.json` with errors/refusals migrates to a conservative block.
Before any connection, the guard durably records an unknown outcome, so a crash cannot grant a fresh login.

Only known connection failures before AUTH, or after a confirmed successful login, retry at 5, 15, 30,
60 minutes and then every hour. A successful poll resets the backoff and still enforces a shared minute
interval. Logs contain host, a fixed reason and the next attempt (null for indefinite suspension), never
raw errors, authentication commands, credential fingerprints or secrets.

`DATA_DIR/imap-login-guard.lock` is an exclusive directory held for the whole poll. All concurrent
pollers must share this storage. Do not deploy replicas with separate volumes; run one replica until
the shared filesystem's exclusive-directory and durability semantics have been verified. Locks are
never stolen on a timer. An abrupt process exit or storage failure leaves a lock and suspends polling.
Recover an orphan lock only with IMAP off, **all pollers stopped**, and the volume healthy: preserve/verify
the key and JSON together before removing only the empty lock directory. Never delete/reinitialize the
guard files to clear a refusal. Removing a lock still leaves refused/uncertain credentials blocked.

Future enablement requires confirming the installed mailbox/host, reviewing the credential and the mail
provider's IP block status, validating durable storage/ownership and single-replica operation, and an
explicit operational decision. This change performs no installation or activation and cannot coordinate
other applications sharing the egress IP. Review the pinned ImapFlow dispatch interception when upgrading
that dependency. See [the isolated implementation report](../../docs/lf-100519-imap-safety.md).

Offline focused validation (the preload also guards subprocesses):

```sh
NODE_OPTIONS='--import ./test-support/offline-guard.mjs' node --test test/imap-login-guard.test.mjs test/invites.test.mjs
```

The tests use fake IMAP clients and subprocesses, synthetic credentials, and temporary local storage.
They never connect to an email server, Recall or Azure.

## Knowledge base

Provision only explicitly approved general documents/manuals. Existing platform product-document and
general-manual chunks are the intended sources; preparation consumes a selected offline record file,
never queries customer/process tables or calls an embedding provider. No real corpus has been selected
or exported by this development phase. Existing ingest/reindex commands may call real embeddings and
must not be used as an offline preparation shortcut.

The trusted, separately managed `DATA_DIR/AUTH.json` has `schema: "mida-kb-authorization"`,
`version: "1.0"` and a nonempty `documents` list. Each authorization contains `id`, `kind`
(`manual` or `document`), `source`, `sha256`, `chunks` (expected count) and
`embedding_dimensions`. The digest is `documentDigest(chunks)` from `lib/snapshot.js`: SHA-256 of
canonical sorted-key JSON for `{src,h,c,e}`, in chunk order, with an absent heading normalized to an
empty string. Approve this exact content and provenance externally; the CLI never creates authorization.
All documents must use the same embedding dimension. The source ID of each chunk equals its document ID.

From the worker directory, run:

```bash
node scripts/prepare-kb.mjs records.json DATA_DIR approved-document-id...
```

Records contain `id, source, sha256, chunks`; every selected ID must match current
external authorization. Unknown record metadata is excluded. The snapshot stores only the approved
document fields and `{src,h,c,e}` chunks. Unsupported schema versions, empty/incomplete sets, duplicate
documents/chunks, tampered content, zero/nonfinite vectors and mismatched dimensions are rejected.
Snapshots are immutable `snapshot-<full SHA-256>.json` files; `CURRENT` atomically commits the current
and immediately previous filenames. Recovery follows those names only, verifies complete file hashes,
and rechecks current authorization. Invalid updates retain an authorized cached/previous version.
Revoked or missing authorization clears the cache even when reload fails; it never restores revoked
content. `POST /api/kb/reload` and SIGHUP reuse this path. An optional `MIDA_KB_ALLOWED_DOCS` comma list
can further restrict, never expand, the externally approved set.

**Upgrade requires authorized reprovisioning:** bare legacy `kb.json` arrays are deliberately not loaded.
The old README's 643-chunk count was a historical prototype observation, not a current authorization or
integrity check. A fresh/unprovisioned volume exposes zero chunks in `/healthz`. Do not copy that real
snapshot or publish real content without approval.

## Approved avatar assets

Keep the approved `mida.glb` and `mida-fallback.png` unchanged in `ASSETS_DIR`. After approval and local
provisioning, `node scripts/inventory-assets.mjs APPROVED_ASSETS_DIR` emits a candidate `manifest.json`
without copying assets or downloading dependencies. It requires both files, checks formats, records
SHA-256 hashes and pins the installed Three version plus all five imported module hashes.
The versioned `mida-assets` `1.0` manifest belongs beside the assets.

Serving revalidates files, paths, hashes and dependencies. GLB must be glTF 2.0 with valid aligned chunks
and embedded resources; PNG has checked header/chunks/CRC/end; JPEG has checked frame/scan markers.
Invalid/unavailable 3D or Three modules use the existing 2D path; the portrait is served only when
independently valid. Unknown asset paths and the manifest are not public assets. Missing manifests fail
closed. These changes do not redesign the avatar or authorize replacements.

An optional local browser check is `node scripts/test-avatar-browser.mjs`, with
`MIDA_TEST_BROWSER_EXECUTABLE` pointing to an installed browser when needed. Preload the same offline
guard as the worker suite. A fresh browser profile, loopback-only page requests and synthetic GLB/PNG,
MP3 and visemes test playback, interruption, invalid audio, queue recovery and corrupt-3D fallback.
This does not test approved model framing or audio delivery to remote participants.

## Run

```bash
cd tools/mida-meet && npm ci
node scripts/dev-fake.mjs          # worker on :3000 with FAKE Recall + Azure and a fake platform that prints callbacks
node server.js                     # the real thing: needs the env above
docker build -t mida-meet-worker . # image (node:24-alpine, HEALTHCHECK on /healthz)
```

`scripts/dev-fake.mjs` prints ready-to-paste `curl` commands (create, then `simulate`); bots walk to
`in_call_recording` by themselves and `POST :3001/fake/end/<bot_id>` ends a call so the minutes go out.
`scripts/live-replay.mjs` is the prototype's manual end-to-end replay against real Azure (not a test).

## Tests

```bash
node tools/mida-meet/scripts/test-runner.mjs  # from the repo root, supported Node runtime (Docker: 24)
cd tools/mida-meet && npm test
```

No network: Recall and Azure are fakes (`test-support/harness.mjs`), the platform is a local HTTP server.
For guarded offline validation, preload `test-support/offline-guard.mjs` through Node's `--import`
(or `NODE_OPTIONS` so restarted child processes inherit it). It clears provider secrets, disables IMAP
and refuses non-loopback TCP/DNS. Reuse installed dependencies; no provider SDK authentication is needed.

Mute and terminal states cancel pending responses and TTS while preserving human transcription.
The avatar's existing `ended` message includes an optional `outcome` (`completed`, `refused`,
`interrupted`, `failed`). Only `completed` enters the voice transcript/callback. Legacy acknowledgements
without an outcome remain accepted but unconfirmed; update worker and avatar together for confirmation.
This confirms page playback, not delivery to every remote participant. Missing acknowledgement times
out and stops playback. Audio websocket loss emits an existing error event; provider reconnection restarts
STT on the same bot and emits an `audio-restored` decision. No replacement bot is created automatically.
Recall transcripts must cover live human speech intervals (30 s segmentation tolerance), in addition
to the existing word-count thresholds; otherwise minutes keep the live Azure source. Meeting dates
use the actual start, then the scheduled start, then creation for older metadata.

`test/api.test.mjs` (auth, create → state callbacks, actions routing, artifacts), `test/lifecycle.test.mjs`
(Recall secrets, 202/token rotation, clean session after failure, usage after minutes, recording retry,
deleted bot, DELETE + TTL sweep, URL rules, capacity, file modes, avatar token after the end, KB reload),
`test/config.test.mjs` (blank env), `test/outbox.test.mjs` (retry, order, restart, drop rules),
`test/replay.mjs` (two concurrent, fully synthetic signed streams), `test/invites.test.mjs`,
`test/phase1.test.mjs` (signature/replay/binding/ACK/reconciliation/corruption), `test/http.test.mjs`
(bounded providers and callback privacy), and `test/restart.test.mjs` (separate Node processes,
abrupt termination, replay/outbox recovery, ambiguous creation and automatic minutes finalization).

Phase 1 is a local checkpoint. It does not authorize shared infrastructure, provider calls, real meetings
or a deployment. The implementation report records remaining findings and the NOT READY decision.

## Phase 2: destinations and recovery

Real callbacks require `MIDA_MEET_CALLBACK_ORIGINS`: comma-separated exact HTTPS origins of the approved
platform (scheme and host, no path). Real downloads require `MIDA_MEET_MEDIA_HOSTS`: comma-separated exact
approved media hostnames, without wildcards. Missing lists fail closed. Neither list is automatically
learned from a callback or provider response. Approve the actual Recall EU storage hosts before activation.
The configured Recall and Azure HTTPS origins are also allowed for their API calls.

Application HTTP calls resolve DNS within the existing deadline, reject mixed public/private answers,
and pin the socket lookup to the checked addresses. TLS verifies the original hostname; redirects are
refused and bodies retain their existing limits. `MIDA_MEET_ALLOW_HTTP=1` permits only loopback HTTP
for local fakes. Injected test fetch implementations make no provider calls. Speech SDK traffic does
not use this HTTP transport: operational egress policy still needs to cover Speech, Recall-side meeting
downloads, proxy logs and approved DNS/network routes. This is not infrastructure validation.

Corrupt metadata, archived generation identities, release receipts, outbox and JSON artifacts must stay
preserved. A damaged archive blocks recreation of that meeting, not unrelated meetings. Damaged release
receipts block UUID reuse. Invalid minutes produce a failed manifest entry instead of a content-bearing
parse error; JSON writers refuse to replace an invalid existing JSON file. Failed atomic publication
keeps the old file and temporary evidence. Alerts contain identifiers and fixed messages, never content.

Recovery requires an operator-approved offline copy of the affected directory and metadata-only
inventory. Validate UUID, generation, bot metadata and artifact hashes against independent evidence;
repair into a separate directory, validate with fakes, then authorize replacement. Do not remove the
damaged file to clear a guard, generate a new bot blindly, or manufacture an ACK. Unknown historic
generations require a coordinated mapping/rollout; automatic generation assignment is unsafe.

Release removes the whole meeting directory, including archived generations, temporary files and
outbox, only after the existing ACK gate. The UUID release tombstone holds metadata, not meeting content;
its maximum lifetime and backup treatment remain to be approved. A missing ACK can still prevent TTL
deletion: unresolved copy/absence proofs must be monitored and reconciled, not bypassed. Platform purge
now covers recognized old recording/transcript copies and `.part` files even when current paths are null.
Backup snapshots, orphan directories without a DB row, unknown legacy filenames and provider copies
require a separate inventory and authorized cleanup. No remote deletion/compliance claim follows from
these local tests. Atas (including previous_minutes) retain the existing indefinite policy.

`test/egress.test.mjs` covers destination lists, private/mapped DNS, socket pinning, DNS abort and local
redirect/204/body limits. `test/store-phase2.test.mjs` covers corrupt receipts/reports/archives, isolated
API use, failed publication and complete directory release. See `docs/lf-100512-phase2-validation.md`
in the repository for results, remaining blockers and the historical rollout strategy.
