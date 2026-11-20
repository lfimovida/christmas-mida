# mida-calls — Mida answers the phone (LF-100390 prototype)

Internal tests only (André, 18/11/2026). Azure Communication Services (ACS `lf-mida-calls-acs`,
data location Europe) receives the call; this worker answers it with bidirectional media
streaming and talks to the caller through one of two engines (`CALLS_ENGINE`):

| Engine | Path | State |
|---|---|---|
| `cascade` (default) | Azure STT pt-PT → Mida platform turn (channel doorway, read-only) → Azure TTS Raquel | tested with real Azure speech via `scripts/fake-call.mjs` |
| `voicelive` | Azure Voice Live realtime session; tools `verificar_codigo`, `perguntar_plataforma`, `terminar_chamada` | built, NOT verified: no Voice Live resource yet |

Both engines reach platform data only through `POST /mida/channel/inbound` (LF-1843), as channel
`phone` with the caller's E.164 number as the account. The platform answers as the user linked
to that number (`php artisan mida:channel-link <email> phone +351…`), read-only, and adds a note
that the answer will be spoken.

## Safety (fail closed)
- Numbers outside `CALLS_ALLOWED_NUMBERS` (≤ 5) are **rejected without answering**: none of their
  audio is processed. Any caller that isn't a phone number is rejected too.
- Caller ID can be spoofed, so the caller must say the PIN of THAT number (6-8 digits, one per number,
  never shared) before any platform turn; 2 wrong tries end the call, and 3 wrong PINs in a Lisbon day
  (counted on disk, across calls and restarts) refuse that number until the next day.
- One call at a time (a second caller gets busy). Daily cap `CALLS_DAILY_MINUTES` (default 30) is kept
  on disk; each call is capped at `CALLS_MAX_CALL_SECONDS` (default 300) and ends after
  `CALLS_SILENCE_HANGUP_SECONDS` (45) of silence. The Azure budget (50 €/month) only sends alerts; these caps stop calls.
- First words: «Olá, sou a Mida, assistente virtual da L&F.» No recording. `data/metrics.jsonl`
  holds timings and outcomes only: no number, no transcript. Logs show the last 3 digits.
- Event Grid webhook: `CALLS_WEBHOOK_TOKEN` in the URL. Each answered call gets its own random
  token for its callback and media URLs.

## Settings
`ACS_ENDPOINT`, `ACS_KEY` (ACS access key), `CALLS_PUBLIC_URL` (https, reachable by ACS),
`CALLS_WEBHOOK_TOKEN` (≥ 24 chars), `CALLS_ALLOWED_NUMBERS` (`+351…=PIN,+351…=PIN`, ≤ 5),
`MIDA_PLATFORM_URL`, `MIDA_CHANNEL_DOORWAY_KEY` (= the platform's `MIDA_CHANNEL_DOORWAY_KEY`, doorway enabled),
`AZURE_SPEECH_KEY`, `AZURE_SPEECH_REGION`, `AZURE_SPEECH_VOICE` (pt-PT-RaquelNeural);
for `voicelive`: `VOICELIVE_ENDPOINT`, `VOICELIVE_KEY`, `VOICELIVE_MODEL` (gpt-realtime).
The worker refuses to start if a setting is missing or unsafe.

ACS side: an Event Grid subscription on the ACS resource, event `IncomingCall`, endpoint
`https://<public>/acs/incoming?token=<CALLS_WEBHOOK_TOKEN>`, plus a Portuguese number (manual request, see the card).

## Test without a phone number
`npm test` runs everything with fakes (HTTP + WebSocket for real). `scripts/fake-call.mjs` plays ACS
and the caller (an Azure pt-PT voice saying the `--say` lines) against a real local worker and saves
Mida's audio as a WAV; `--stub-platform` answers without the platform. Usage at the top of the script.
Say the PIN with pauses («quatro, oito, dois, um, nove, três»): Azure writes it as digits.
On disk (`usage.json`): today's seconds, written every 30 s during a call, and today's wrong PINs per number.
Open (LOW-2 of the first review): the worker shares `MIDA_CHANNEL_DOORWAY_KEY` with the OpenClaw doorway; a key per door needs a platform config change (follow-up).

## Clients and several calls (LF-101089)
- `CALLS_MAX_CONCURRENT` (default 3, 1-10): calls answered at once; the next caller hears busy. The daily minute cap stays one shared counter.
- `CALLS_CLIENTS_ENABLED=1` (cascade engine only): a number outside `CALLS_ALLOWED_NUMBERS` is a possible client. Before answering, the worker asks the platform (`POST /mida/phone/lookup`); if the platform is off (`MIDA_PHONE_CLIENTS_ENABLED`) or unreachable, the call is not answered. Then: greeting, «últimos quatro algarismos do NIF» (checked by the platform, `/mida/phone/verify`), turns through `/mida/phone/turn`, `/mida/phone/end` on hang-up.
- Every client caller hears the same steps, known number or not. The worker never receives a name or a process.
- Platform side: `MIDA_PHONE_CLIENTS_ENABLED`, `MIDA_PHONE_CLIENT_NUMBERS` (test phase: empty = none, numbers = only those, `*` = all; a number off the list is not answered), `MIDA_PHONE_CLIENT_DAILY_TURNS` (60 per number per day), `MIDA_PHONE_OFFICE_CONTACT`, `MIDA_PHONE_CALL_RETENTION_DAYS` (90).
- After the NIF check a client can ask to be called back: Mida logs a fixed internal note on the process, once per call (André 19/11). No call-back step: the NIF check is the only second check (André 19/11).
