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
- Caller ID can be spoofed, so the caller must say the PIN (`CALLS_PIN`) before any platform turn;
  2 wrong tries end the call.
- One call at a time (a second caller gets busy). Daily cap `CALLS_DAILY_MINUTES` (default 30) is kept
  on disk; each call is capped at `CALLS_MAX_CALL_SECONDS` (default 300) and ends after
  `CALLS_SILENCE_HANGUP_SECONDS` (45) of silence. The Azure budget (50 €/month) only sends alerts; these caps stop calls.
- First words: «Olá, sou a Mida, assistente virtual da L&F.» No recording. `data/metrics.jsonl`
  holds timings and outcomes only: no number, no transcript. Logs show the last 3 digits.
- Event Grid webhook: `CALLS_WEBHOOK_TOKEN` in the URL. Each answered call gets its own random
  token for its callback and media URLs.

## Settings
`ACS_ENDPOINT`, `ACS_KEY` (ACS access key), `CALLS_PUBLIC_URL` (https, reachable by ACS),
`CALLS_WEBHOOK_TOKEN` (≥ 24 chars), `CALLS_ALLOWED_NUMBERS`, `CALLS_PIN` (4-8 digits),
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
Say the PIN with pauses («quatro, oito, dois, um»): Azure writes it as 4821.
