# mida-meet worker (LF-100512 P2)

The real-time half of «Mida nas reuniões». The platform (lf-seguros-web) owns meetings, permissions, pages,
events, minutes, email, costs and retention; this Node service owns only what needs a long-lived process:

Recall.ai bot (EU region) → raw meeting audio over a websocket → Azure STT pt-PT → wake word («Mida, …») →
answer (Azure OpenAI + read-only knowledge base of public documents) → Azure TTS → avatar page in the bot's
camera. At the end: Recall recording + Recall's diarised pt transcript → minutes written in 15-minute blocks
and merged.

It started as the LF-100505 prototype (mida-meet.outsmartis.dev). The prototype's own admin panel and the
IMAP auto-join are still in the code, off by default (see env).

## API (platform → worker)

Every `/api/*` request needs `Authorization: Bearer $MIDA_MEET_WORKER_TOKEN`, otherwise `401`.
A meeting is keyed by the platform's `uuid` (on disk it is the same hex without dashes).

| Method and path | Body | Answer |
|---|---|---|
| `POST /api/meetings` | `{uuid, title, platform, join_url (https), variant: web_gpu\|web_4_core, language: "pt-PT", callback_url, callback_token, options: {proactive_chat, mute}, join_at?}` | `201 {bot_id, avatar_url}`; same uuid again → `200` same bot (idempotent; `409` if the join_url differs); `422` invalid; `502` Recall refused (the meeting is `failed`, a later create with the same uuid retries) |
| `POST /api/meetings/{uuid}/actions` | `{action: mute\|unmute\|suggestions_on\|suggestions_off\|leave\|say\|simulate, text?, speaker?}` (`text` required for say/simulate) | `200 {ok, state}`; `404` unknown uuid; `422` bad action; `502` Recall error (leave) |
| `GET /api/meetings/{uuid}` | | state: `{uuid, status, recall_status, bot_id, started_at, ended_at, muted, suggestions, participants, avatars, stt, last_event_at, minutes_status, error, usage}` |
| `GET /api/meetings/{uuid}/artifacts/{recording\|transcript\|minutes}` | | streamed body (`video/mp4`, `text/plain`, `text/markdown`) or `404` until it exists |
| `GET /healthz` (no auth) | | `{ok, meetings: {live, joining, total}}` |

`status` is the platform's vocabulary: `joining` (created, scheduled, joining, waiting room), `live` (in the
call), `ended` (call ended, done, cancelled), `failed` (Recall fatal, or the bot could not be created).
`simulate` feeds a sentence through exactly the same path as live speech (testing without a call).

Unchanged from the prototype: `POST /webhook/recall?token=$WEBHOOK_SECRET&sid=…`, `/ws/recall` (same token),
`/avatar?s=…&t=…` and `/ws/avatar` (per-meeting avatar token; the page gets mp3 + visemes, never a key).

## Callbacks (worker → platform)

`POST <callback_url>/events|state|minutes`, `Authorization: Bearer <callback_token>` (the one sent at
creation), JSON, header `X-Mida-Meet-Delivery: <uuid>:<n>` (same value on every retry of one request).

- `events`: `{uuid, events: [{seq, at, kind, text, speaker?, confidence?, rel?, …}]}`, batched (up to
  `MIDA_MEET_CALLBACK_MAX_BATCH` per request, flushed after `MIDA_MEET_CALLBACK_BATCH_MS`). `seq` is per
  meeting and gap-free. Kinds:
  - `transcript`: a final live line from Azure STT (`speaker` from Recall's speech events, `rel` seconds).
  - `mida_said`: what Mida said, `channel: voice|chat` (chat = no avatar page, or a proactive hint with `confidence`).
  - `decision`: the wake-word/answer log (`decision`: addressed, bare, mention, weak-confirmed, muted, answer,
    proactive-chat, proactive-skip, chat-fallback, greet, leave…); utterances without a wake word are not sent.
  - `chat`: a participant's chat message in the meeting.
  - `state`: `text` = new status (`joining|live|ended|failed`) or `muted|unmuted|suggestions_on|suggestions_off`.
  - `error`: STT, LLM, TTS, Recall or download errors (the meeting goes on).
- `state`: `{uuid, status, recall_status, bot_id, started_at, ended_at, muted, suggestions, usage, error}`
  on every Recall status change, and on mute / suggestions changes.
  `usage = {recall_seconds, variant, stt_seconds, tts_chars, llm_tokens, estimated: ["recall_seconds"]}`:
  - `stt_seconds`: exact, the audio pushed to Azure STT (16 kHz mono).
  - `tts_chars`: exact text characters sent to Azure TTS (the SSML wrapper is not counted).
  - `llm_tokens`: exact, Azure OpenAI's `usage.total_tokens` summed over answers, wake checks, proactive
    judge, minutes and query embeddings.
  - `recall_seconds`: estimated, from the first in-call status to the end (Recall bills bot time; we only see
    status timestamps).
- `minutes`: `{uuid, transcript_ready, source, title, minutes_text (markdown, pt-PT), summary, participants,
  decisions[], tasks[{text, owner, due}], open_questions[], blocks, generated_at}`, sent once, when Recall's
  pt transcript has been downloaded and the 15-minute-block notes are merged. If that transcript does not
  arrive within `MIDA_MEET_TRANSCRIPT_WAIT_MS` (or Recall reports it failed), the minutes are written from the
  live Azure transcript and `transcript_ready` is `false`.

Delivery: a per-meeting outbox in `DATA_DIR/meetings/<sid>/outbox.json`, written before any attempt, sent in
order (one request in flight per meeting), removed only on `2xx`. `409` counts as delivered (duplicate),
`410` drops the item (the platform no longer knows the meeting), anything else (5xx, other 4xx, timeout,
network) retries with exponential backoff (`MIDA_MEET_CALLBACK_RETRY_MS` doubling up to
`MIDA_MEET_CALLBACK_RETRY_MAX_MS`), forever. A restart resumes from the file.

## Environment

Secrets only ever come from the environment (in development-central, an env file outside the repo). None has a default.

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
| `MIDA_SPEECH_KEY` | (required) | Azure Speech key (STT + TTS) |
| `MIDA_SPEECH_REGION` | `swedencentral` | Azure Speech region |
| `MIDA_SPEECH_VOICE` | `pt-PT-RaquelNeural` | TTS voice |
| `MIDA_STT_LANGUAGE` | `pt-PT` | Default STT language (a meeting's `language` overrides it) |
| `BOT_NAME` | `Mida (LF)` | Bot name shown in the meeting (its own lines are ignored by name) |
| `PUBLIC_URL` | `http://localhost:3000` | Public base URL of this worker (avatar page, Recall webhooks) |
| `PORT` | `3000` | HTTP port |
| `DATA_DIR` | `./data` (`/data` in Docker) | Per-meeting files, outboxes, `kb.json` |
| `ASSETS_DIR` | `./assets` (`/assets` in Docker) | Avatar model and fallback portrait |
| `MIDA_MEET_POLL_MS` | `20000` | Recall status polling per meeting (`0` = off) |
| `MIDA_MEET_TRANSCRIPT_WAIT_MS` | `1200000` | How long the minutes wait for Recall's pt transcript after the call |
| `MIDA_MEET_CALLBACK_BATCH_MS` | `2000` | Event batching window |
| `MIDA_MEET_CALLBACK_MAX_BATCH` | `50` | Events per request |
| `MIDA_MEET_CALLBACK_RETRY_MS` | `1000` | First retry delay |
| `MIDA_MEET_CALLBACK_RETRY_MAX_MS` | `300000` | Retry delay cap |
| `MIDA_MEET_CALLBACK_TIMEOUT_MS` | `15000` | Timeout per callback request |
| `MIDA_MEET_LEGACY_ADMIN` | off | `1` = serve the prototype's admin panel on `/` (basic auth) |
| `ADMIN_USER` / `ADMIN_PASSWORD` | `andre` / (required with the flag) | Basic auth of that panel |
| `MIDA_MEET_INVITES` | off | `1` = IMAP auto-join by invitation (prototype feature) |
| `MIDA_IMAP_HOST` / `MIDA_IMAP_PORT` / `MIDA_IMAP_USER` / `MIDA_IMAP_PASSWORD` | – / `993` / – / – | Mailbox polled by the invites feature |
| `MIDA_INVITE_ALLOWLIST` | `*@lfimovida.pt,global@outsmartis.com` | Who may invite Mida |

## Run

```bash
cd tools/mida-meet && npm ci
node scripts/dev-fake.mjs          # worker on :3000 with FAKE Recall + Azure and a fake platform that prints callbacks
node server.js                     # the real thing: needs the env above
docker build -t mida-meet-worker . # image (node:20-alpine, HEALTHCHECK on /healthz)
```

`scripts/dev-fake.mjs` prints ready-to-paste `curl` commands (create, then `simulate`); bots walk to
`in_call_recording` by themselves and `POST :3001/fake/end/<bot_id>` ends a call so the minutes go out.
`scripts/live-replay.mjs` is the prototype's manual end-to-end replay against real Azure (not a test).

## Tests

```bash
node --test tools/mida-meet/test/   # Node 20 (the Docker image's version), from the repo root
cd tools/mida-meet && npm test      # any Node >= 20 (Node >= 21 no longer accepts a directory argument)
```

No network: Recall and Azure are fakes (`test-support/harness.mjs`), the platform is a local HTTP server.
`test/api.test.mjs` (auth, create → state callbacks, actions routing, artifacts), `test/outbox.test.mjs`
(retry, order, restart), `test/replay.mjs` (two meetings at once from the recorded streams in
`test/fixtures/`, regenerated with `node scripts/make-replay-fixtures.mjs`), `test/invites.test.mjs`.
