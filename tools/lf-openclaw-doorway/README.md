# lf-openclaw-doorway (LF-1843)

An OpenClaw plugin that makes the gateway a pure doorway to Mida. The `before_dispatch` hook claims every
inbound message, POSTs it (signed) to `POST /mida/channel/inbound` on the platform and returns Mida's signed
answer as the reply (`{ handled: true, text }`). OpenClaw runs no model: configure no provider. On timeout (60 s),
HTTP error or a bad answer signature the user gets «A Mida está ocupada, tente daqui a pouco.» and the message
never falls through to a model. Only messages OpenClaw marks as direct (`isGroup === false`) are forwarded; group/server messages and messages of unknown kind get no reply (fail closed), and the platform also refuses a body without the signed `direct: true`. The target app is only `MIDA_DOORWAY_URL`: point it at a sanitized staging instead of DEV without any code change.

## Environment (gateway container)

| Var | Meaning |
| --- | --- |
| `MIDA_DOORWAY_URL` | e.g. `https://lf.outsmartis.dev/mida/channel/inbound` |
| `MIDA_DOORWAY_KEY` | HMAC key; same value as `MIDA_CHANNEL_DOORWAY_KEY` on the platform (vault `lf-openclaw-mida-key`) |

Platform side: `MIDA_CHANNEL_DOORWAY_ENABLED=true` (DEV only) and `MIDA_CHANNEL_DOORWAY_KEY`. Link a test account:
`php artisan mida:channel-link designer+x@invalid.example discord <discord user id>` (`--revoke` to undo).

## Install

```bash
openclaw plugins install --link ./tools/lf-openclaw-doorway --force
openclaw plugins enable lf-openclaw-doorway
openclaw plugins inspect lf-openclaw-doorway --runtime --json
```

## Config snippet (`openclaw.json`: discord only, DM allowlist, no provider)

```json
{
  "plugins": { "entries": { "lf-openclaw-doorway": { "enabled": true, "hooks": { "allowConversationAccess": true } } } },
  "channels": {
    "discord": { "enabled": true, "dmPolicy": "allowlist", "allowFrom": ["<discord user id>"] }
  }
}
```

Use the `channels.discord` keys of the pinned OpenClaw version (2026.11.4) for the bot token (secret, never in the
repo); keep `a2a`, browser, exec and cron off. Hook field names (`event.channel`, `ctx.senderId`, `event.messageId`,
`event.content`, `event.isGroup`) are from the 2026.11.4 docs; re-run the tests and a smoke message after upgrading.

## Test

`node --test` in this directory (no network, no dependencies).
