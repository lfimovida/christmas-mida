# WhatsApp — getting access to the client's Meta account

How the L&F WhatsApp channel is wired to Meta: which two assets in the client's Meta account we need,
how each one is actually granted, and the traps that cost hours or burn a phone number.

Everything here was verified on screen between 08/09 and 25/09/2026. Where it was not, it says so.

For what the app does with the channel once access exists — notification types, templates, opt-in — see
[email-notification.md](./email-notification.md) and the `whatsapp` block in `config/services.php`.

---

## Who runs on what (since 25/09/2026)

One Meta app, one System User and one WhatsApp account **per environment**. Nothing is shared
between dev and production except the verify token.

| | Meta app | WhatsApp account (WABA) | Number | Portfolio |
|---|---|---|---|---|
| **Local** | LF Seguros Mensagens Teste (`1380947743671920`) | Test WhatsApp Business Account (`1712162779860834`) | Meta test number | **Zaplyze** |
| **Dev** (`lf.outsmartis.dev`) | Grupo Liberdade Financeira Dev (`4126857264281118`) | Test WhatsApp Business Account (`1739764823995739`) | +1 555-168-1829, id `1300556846482243` | L&F |
| **Production** (`lfimovida.pt`) | Grupo Liberdade Financeira | Equipa Grupo LF - Crédito (`1084225177676601`) | +351 914 818 238, id `1372156942647302` | L&F |

Why it is split this way:

- **A Meta app has one Callback URL.** With one app, pointing it at production cuts dev off from
  replies and delivery states. One app per environment removes the choice.
- **A token reaches every WABA its System User holds.** `lf-dev` holds only the dev app and the test
  WABA, `lf-prod` only the production app and the production WABA — so the environment people
  experiment in cannot send from the number that talks to clients.
- **Webhook events go to every app subscribed to the WABA.** Each WABA is subscribed only to its
  own environment's app; see the check under *Receiving replies*.
- **The verify token can be the same everywhere.** It is only used by "Verify and save". What
  authenticates each inbound event is the App Secret, which differs per app.

> **Two accounts are called "Test WhatsApp Business Account"** — Zaplyze's (local) and L&F's (dev).
> Meta's default name. Always go by the ID; a check run against the wrong one looks perfectly
> plausible (it cost a wrong finding on 25/09).

---

## The two assets, and what each buys

Sending WhatsApp from this app needs **two** things from the client's Meta account. They are granted by
different mechanisms, and the obvious menu grants neither.

| Asset | What it gives us | Without it |
|---|---|---|
| **WhatsApp Business Account (WABA)** | Create and submit message templates; the phone number and its Phone Number ID; permission to send | No templates, no sending — nothing works |
| **Meta app** | The access token is issued *in the name of an app*; the App Secret validates inbound webhook signatures; the Callback URL is configured on the app | Can still send using an app of ours, but the integration is not the client's and replies cannot come back to them |

Which environment variable each one feeds:

| From | Variable |
|---|---|
| WABA → the phone number | `WHATSAPP_PHONE_NUMBER_ID` |
| App → System User token | `WHATSAPP_TOKEN` |
| App → App settings › Basic | `WHATSAPP_APP_SECRET` |
| Ours, invented, same on both sides | `WHATSAPP_VERIFY_TOKEN` |

`config/services.php` documents what each gate does; the eight `WHATSAPP_TEMPLATE_*` variables are
optional, because the defaults equal the notification type keys.

---

## How each asset is actually granted

| Mechanism | Where | Grants |
|---|---|---|
| **Assign partner on the asset** | `Settings → Accounts → WhatsApp accounts → [the account] → Assign partner` | **The WABA.** Paste our Business Portfolio ID, toggle *Manage phone numbers and message templates* + *Messages* |
| **Request access to an app ID** | `Settings → Accounts → Apps → Add → Request access to an app ID` | **The app.** Needs only the App ID; the owner is notified and approves with one click |
| **Users → Partners → Add** | Either direction | **Neither.** Its permissions step offers only Facebook Pages, Ad accounts, Pixels, Catalogs and Instagram accounts |

Two consequences worth stating plainly:

- **The WABA cannot be requested by us.** `WhatsApp accounts → Add` offers only *Create a new WhatsApp
  Business account* and *Link a WhatsApp Business account*. The client has to share it, or we need a seat
  in their portfolio.
- **The partner wizard is a dead end**, in both directions — and it is the menu a client will reach for,
  because it is the one called *Partners*.

### Sharing the WABA — the exact dialog

*"Share this WhatsApp account with a partner"* asks for the partner business ID and offers:

- *Message templates (view only)*, *Message templates (view and manage)*, *Phone numbers (view only)*,
  *Phone numbers (view and manage)*, **Manage phone numbers and message templates**, **Messages**
- and, separately, *Full access: Everything*

Turn on the last two of the partial set. The first four grey out by themselves — *Manage phone numbers
and message templates* already covers them. Do not use *Everything*: it adds settings, user assignment
and payment visibility we do not need.

---

## Two access models

| | **Asset sharing** | **Portfolio seat** |
|---|---|---|
| What the client grants | The WABA and the app, scoped | A user seat, Full control |
| Who clicks through Meta | The client, from a written guide | Us |
| Good when | The client has someone who knows Business Manager | The client has no technical team |
| Exit | They revoke the asset | They remove the seat |

**What happened on this project.** The plan was asset sharing: the client had "two screens left — three
clicks and pasting an ID". In those two screens they opened the wizard that registers and burns a real
phone number, sent a partner request in the opposite direction for the wrong asset types, granted partial
access without noticing, and could not find the control to change it. It took hours.

The estimate was not wrong about the clicks. It was wrong about what surrounds them. **Count the screens
the client has never seen, not the clicks.** On 23/09 the client granted a portfolio seat with Full
control instead, and the setup moved to our side.

Ask for the narrowest access that works, escalate **with Meta's exact error message** as the reason, and
say up front that the access is revocable — then write the removal into the client guide.

---

## The WABA is created by the app, not by hand

The WhatsApp Business Account appears when the app's guided setup is completed:

`developers.facebook.com` → the app → `Use cases → Customize → Basic setup → "Step 1. Try it out"` →
**Claim a WhatsApp test number**

When that reads *Completed*, the WABA exists and shows up under `Settings → Accounts → WhatsApp accounts`.
That screen also displays the **Phone Number ID** and the **WhatsApp Business Account ID**.

> **Do not** create it from `WhatsApp accounts → Add → Create a new WhatsApp Business account`. That
> wizard asks for a real phone number and verifies it, and produces an account not tied to the app.

### Registering a real number is close to irreversible

Once a number is verified on the WhatsApp Business Platform, **it can no longer be used in the ordinary
WhatsApp or WhatsApp Business app.** If the client enters the number their team uses on a handset today,
they lose it there.

Do the whole test cycle on the free **test number** — no verification, no cost, talks only to manually
authorised recipients — and register the real one only at the production switch.

### Adding and registering the real number, as it went on 25/09

- **Use a fresh line.** The first number L&F chose belonged to a former coordinator and nobody had the
  SIM; their general number was ruled out because it may carry WhatsApp on a handset, and any message
  from someone with no credit process would go unseen. A new SIM costs little and risks nothing.
- **The code comes by ordinary SMS** (or a voice call), not inside WhatsApp. Ask for it only with the
  SIM in a powered-on phone and its holder on the line: each resend spends one of a few attempts
  before Meta locks the number for hours. A landline can only take the voice call.
- **Adding a number can create a WhatsApp account.** The add-number flow created a WABA named after
  the display name; abandoning one number and adding another left two accounts with the same name.
  Check `Settings → Accounts → WhatsApp accounts` afterwards and delete the stray one (remove its
  number first).
- **Added is not registered.** The number then shows *Pending* (Business Settings) / *Not registered*
  (the app's *Production setup*). Its **Register** button asked only for a **6-digit PIN** — the code
  had already been verified when the number was added. Keep the PIN: Meta asks for it to re-register
  the number. After that it reads *Connected*. The API equivalent is
  `POST /{PHONE_NUMBER_ID}/register` with `{"messaging_product":"whatsapp","pin":"……"}`.
- **Display name.** The form rejects `&` ("don't add unnecessary punctuation, emojis or symbols");
  a hyphen passed. Generic words alone ("Equipa", "Crédito") risk the manual review, which compares
  the name with the website and the portfolio. Put the full brand, `&` included, in the profile
  description and the logo. Category: *Finance and Banking*.

---

## Receiving replies: two links, and one of them is easy to miss

Inbound messages need **two** connections, and the Meta panel only exposes one
of them. Getting the visible half right and stopping there produces the most
misleading failure in this whole integration: the verification handshake
succeeds, the panel says the webhook is configured, and not a single message
ever arrives.

**1. The app → our server.** `developers.facebook.com` → the app → `Use cases`
→ `Customize` → `Basic setup` → **Step 2. Production setup** → *Configure
Webhooks*. Set the Callback URL (`https://<env>/webhooks/whatsapp`) and the
verify token, save, and subscribe the **`messages`** field. Leave *Attach a
client certificate* OFF — we do not terminate mutual TLS, and authenticity is
already proved by the `X-Hub-Signature-256` HMAC, which the controller verifies
and which fails closed without `WHATSAPP_APP_SECRET`.

> Do not touch *Register your WhatsApp phone number* on that same screen. It is
> what burns a real number.

**2. The WhatsApp account → the app.** This one has no screen in Business Settings. The app's
*Production setup › Register your WhatsApp phone number* card has a **Subscribe webhooks** toggle per
WABA, which does the same as the `POST` below (used for production on 25/09) — the API remains the
only way to **read** the list. A WABA
delivers its events to the app it is subscribed to, and a WABA reached through
partner access or a portfolio seat is typically subscribed to Meta's own
tooling app (`WA DevX Webhook Events 1P App`) — so the events go there and our
Callback URL is never called. Only the Embedded Signup flow wires this
automatically, and that is not the path we take.

Check what it is subscribed to, and fix it:

```bash
# who receives this account's events today
curl -s "https://graph.facebook.com/v21.0/$WABA/subscribed_apps?access_token=$TOKEN"

# subscribe OUR app — the app the token belongs to
curl -s -X POST "https://graph.facebook.com/v21.0/$WABA/subscribed_apps" \
  -H "Authorization: Bearer $TOKEN"

# and the way back
curl -s -X DELETE "https://graph.facebook.com/v21.0/$WABA/subscribed_apps?access_token=$TOKEN"
```

**It is per WhatsApp account and app.** With one WABA per environment, each
one is subscribed once, to its own environment's app. Read the list back after
subscribing: the other environment's app must **not** be in it, or that
environment receives this one's replies. Meta's `WA DevX Webhook Events 1P App`
also shows up there and is harmless.

**How to tell the two failures apart.** Look for the request on the host:
`docker logs --since 20m <app container> | grep webhooks/whatsapp`. A `GET`
with `hub.challenge` and a `200` means the address and the verify token are
right. No `POST` after that means Meta is not delivering — and the subscription
above is the first thing to check. (An unpublished app does receive real inbound
webhooks — settled on 24/09, despite Meta's on-screen warning.)

Before any of that, from anywhere and without credentials:

```bash
curl -s -o /dev/null -w "%{http_code}\n" \
  "https://<env>/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1"
```

`403` means the route exists and refused the token — as it should. `404` means the deployed build
does not have the webhook at all, and "Verify and save" can never pass (production on 25/09).

---

## Files in the conversation (LF-100371)

**Received.** An image, document, voice note or video from a titular the webhook recognises is stored
as the conversation row with `media_status = pending`, and `DownloadWhatsAppMedia` runs after the
webhook has answered Meta (the queue is `sync` on dev and prod, so it is `dispatchAfterResponse`).
The download is Meta's two-step path: `GET /{media-id}` with the token returns a URL that lives a few
minutes, and that URL is fetched **with the same token** — the code only sends it to `*.fbsbx.com`,
`*.facebook.com`, `*.whatsapp.net` and `*.fbcdn.net`. The bytes land on the private disk at
`whatsapp/{proposal_id}/{uuid}.{ext}`; the client's filename is only a display column.

Checks, in order: type and declared size against Meta's limits (image 5 MB, document 100 MB, audio and
video 16 MB), extension against type, size again while streaming, Meta's `sha256`, then the file's own
signature (`%PDF-`, JPEG/PNG magic, `OggS`, `ftyp`…), executables and scripts (`MZ`, ELF, Mach-O, `#!`,
markup in a `.txt`) and Office macros (`vbaProject.bin`, `_VBA_PROJECT`). A filename with no extension
is judged by type and signature alone. A refusal is final; a network error, 5xx, 429 or checksum mismatch is
retried by `whatsapp:retry-media` (every minute, 10 rows per run, backoff 1 → 5 → 30 → 120 minutes,
5 attempts; a row whose last attempt died mid-way is closed as failed). A 401/403 (token expired or
rotated) does not use up attempts: it is retried hourly for 7 days, as long as Meta keeps the file. A
download that never succeeds leaves the old placeholder text. Unmatched senders are held as before and
never downloaded. With the switch off or no credentials, new files keep the old placeholder and rows
already waiting stay «a guardar…» until the channel is back. HEIC photos are not in Meta's list and are
refused.

The app runs under mod_php, where PHP flushes a response but does not close the connection: the
webhook's 200 carries `Content-Length` and `Connection: close` so Meta's request ends before the
after-response download starts. The scheduler container runs as **root** while Apache serves as
www-data and the private disk is 0600/0700, so a file (or folder) written by a retry is handed to the
owner of the private disk right away (`WhatsAppMediaService::giveToDiskOwner`); otherwise the app could
not read it and the RGPD purge could not delete it until the next deploy's `chown -R`.

**Sent.** A note to the Cliente with the WhatsApp channel can carry one PDF (≤ 100 MB) or JPG/PNG
(≤ 5 MB): `POST /{phone-number-id}/media` (multipart) returns an id, then a `document`/`image` message.
It goes after the note's text, inside the same 24 h window, and is logged like a text reply.

**Who sees.** The rule of the process documents (`canViewProposalDocuments`), on the page and on the
file route. «Guardar como documento» files a PDF/JPG/PNG (≤ 16 MB) into one of the process's
categories as a staff upload — outside the validation cycle and implicitly validated, the same rule
as a document the client e-mails to the credit manager (client decision of 19/08) — and the
documents panel shows it as «Recebido por WhatsApp / guardado por …». The Cartão de Cidadão is
excluded (it is stored per side).

**Deploy (production).** Nothing extra: production, like dev, runs the app's Coolify scheduler
container (`schedule:work`, proc_open enabled — checked 29/09/2026), which picks up
`whatsapp:retry-media` from `routes/console.php` with the deploy. Do not add a host cron entry: it
would run the retries twice. If the scheduler container were ever down, a file whose first download
fails would stay «a guardar o ficheiro…» and be lost when Meta drops it (~30 days).

**RGPD.** The consent withdrawal deletes `whatsapp/{proposal_id}/` and clears `media_path`,
`media_original_name`, `media_sha256` and `media_id` (the id plus our token would fetch the file from
Meta for 30 days). Removing an added titular deletes his files one by one (the folder also holds the
other titular's), and deleting a process (from the process page or from «Revisão de propostas»)
deletes its folder and its conversation rows.

---

## Traps, with their exact symptoms

| Symptom | Cause | Fix |
|---|---|---|
| `You need access to the business <name> to be able to view this page` | Access to the app as a business asset does not extend to the client's business; creating a WABA is a business-level operation | The client claims the test number, or grants a portfolio seat |
| `You have partial access to the business portfolio and can only work on assigned Apps` | The seat is *Partial access: Basic* | `Users → People → [person] → Business portfolio access → Manage → Full control` |
| A person's assets show **Full access** but operations still fail | Asset-level "Full access" is not portfolio control. The line that matters is *Business portfolio access* at the top of the panel | Same as above |
| The client cannot find **Manage** to change the level | Their own seat may also be partial — a member cannot grant more than they hold, and Meta hides the control rather than disabling it | Check their own row; otherwise remove and re-invite, choosing **Full control** in the invitation |
| The app does not appear in `developers.facebook.com/apps` | That list is driven by **app roles**, not by business asset access | `Settings → Accounts → Apps → [the app] → Assign people → yourself → Full control` (verified 23/09) |
| Sends stop overnight, silently | The token came from the app's test console, which expires in 24 hours | Only ever use a System User token with expiry **Never** |
| Sends stop with no change on our side | Each *Generate token* invalidates the previous one for that user and app | Regenerate once, update the env, do not generate again |
| `(#100) Missing Permission` / `(#200) Requires business_management permission` | A token with only the two `whatsapp_*` scopes cannot enumerate accounts | Read the WABA ID off the *API Setup* screen, or add `business_management` to the token |
| Inbound replies arrive in the wrong environment | A Meta app has **one** Callback URL, or a WABA is subscribed to the other environment's app | One app per environment (see *Who runs on what*), and read `subscribed_apps` back on each WABA |
| `The Admin System User must be at least 7 days old before creating other Admin System Users.` | A portfolio's System Users are new | Create it as **Employee**. With the app and the WABA assigned at *Full control* it generates tokens and sends normally (verified 25/09) |
| `The callback URL or verify token couldn't be validated` on "Verify and save" | The deployed build has no `/webhooks/whatsapp` (404), or the verify token differs from the server's | The `curl` probe under *Receiving replies* tells which: 404 → deploy; 403 → token mismatch |
| A new WABA has **no templates** | Templates belong to the WhatsApp account, not to the app or the portfolio | Copy them from the account where they are approved (below) |
| Display name rejected: *don't add unnecessary punctuation, emojis or symbols* | `&` in the name | Drop it from the name; keep it in the description |
| A template submitted as Utility comes back **Marketing** | Meta's classifier overrides the category after submission | No appeal while the template is *In review* (verified 08/09); wait for Approved/Rejected, then open a case in Business Support Home. Happened to `rgpd_consent_request` on both test WABAs; it was resubmitted as Utility on production |

---

## Templates are per WhatsApp account

A new WABA starts empty. The eight templates were copied to production on 25/09 with
[`scripts/whatsapp/clone-templates.sh`](../../scripts/whatsapp/clone-templates.sh): `export` with the
dev token reads them **as approved on the dev WABA** — the wording the code was tested against — into
`scripts/whatsapp/templates.json`, and `import` with the production token submits them to the
production WABA, rewriting sample URLs to `lfimovida.pt`. Each token reaches only its own account,
hence two steps. `templates.json` is committed, so a rejected template can be resubmitted without
exporting again.

---

## Insurance: the «proposta recebida» template and sender (LF-1773)

On submit, the insurance policyholder gets one message, by email and — when the consultant recorded
«Sim» to WhatsApp — by this template. L&F creates it on **their** WABA (one per environment) and
gets it approved before the type's channel on `/admin/definicoes-email` is switched from «Email» to
«Email + WhatsApp»; until then only the email goes out.

| Field | Value |
|---|---|
| Name | `insurance_proposal_received_client` (env `WHATSAPP_TEMPLATE_INSURANCE_PROPOSAL_RECEIVED` if approved under another name) |
| Category | Utility |
| Language | Portuguese (Portugal), `pt_PT` |
| Body | `Olá {{1}}, a tua proposta de {{2}} ({{3}}) foi submetida pelo teu consultor {{4}}. Para avançar, confirma os teus dados e diz-nos como preferes ser contactado.` |
| Body samples | {{1}} `Ana`, {{2}} `Seguro de Vida`, {{3}} `Nº 1234`, {{4}} `Rui Consultor` |
| Button | Call to action → *Visit website*, text `Confirmar e escolher`, **dynamic** URL `https://<env host>/publico/{{1}}` |
| Button sample | `rgpd-seguro/exemplo` |

The app fills {{1}} first name, {{2}} product, {{3}} «Nº {proposal id}», {{4}} consultant, and the
button suffix with the rest of the link (`rgpd-seguro/<token>`, or `contacto/<token>` for a company
holder or while the insurance RGPD flag is off). The URL's fixed start is per WABA: lfimovida.pt on
production, the DEV host on the DEV WABA.

### Its policy variant: `insurance_policy_issued_client` (LF-101106)

«Reenviar pedido» on the holder's RGPD row after the policy was issued sends this one instead (same
link, same button). It has its **own** row on `/admin/definicoes-email` («Seguros — Apólice Emitida:
Falta um Passo (Cliente)»: on, to the client, channel «Email»), so it is switched to «Email +
WhatsApp» on its own once approved. Until then (or with no template mapped) nothing goes to Meta for
it and the email still goes out; the «proposta recebida» template is never sent in its place.

| Field | Value |
|---|---|
| Name | `insurance_policy_issued_client` (env `WHATSAPP_TEMPLATE_INSURANCE_POLICY_ISSUED` if approved under another name) |
| Category | Utility |
| Language | Portuguese (Portugal), `pt_PT` |
| Body | `Olá {{1}}, a tua apólice de {{2}} ({{3}}) já está emitida. Para a gerirmos junto da seguradora, confirma os teus dados e diz-nos como preferes ser contactado.` |
| Body samples | {{1}} `Ana`, {{2}} `Seguro de Vida`, {{3}} `Nº RV04/123456` |
| Button | Call to action → *Visit website*, text `Confirmar e escolher`, **dynamic** URL `https://<env host>/publico/{{1}}` |
| Button sample | `rgpd-seguro/exemplo` |

The app fills {{1}} first name, {{2}} product, {{3}} «Nº {policy number}» (`policies.number`), and
the button suffix `rgpd-seguro/<token>`.

**The insurance sender.** Insurance messages leave from their own number on the same WABA:
`WHATSAPP_INSURANCE_PHONE_NUMBER_ID` (its Phone Number ID, set per environment in Coolify, never in
code). Empty, they leave from `WHATSAPP_PHONE_NUMBER_ID`. The production number is added once L&F
recover the account. Test environments apply `WHATSAPP_DEV_ALLOWED_RECIPIENTS` exactly as for credit
(`WhatsAppService::resolveRecipient`): a number outside the list is recorded «não enviado (ambiente
de testes)». While the WhatsApp Business number is in test mode, every number in
`WHATSAPP_DEV_ALLOWED_RECIPIENTS` must also be added in Meta as a test recipient of the **insurance
test number** — otherwise Meta refuses the send even though the app allows it.

---

## The token, and the test that settles everything

Generate it from **our** business, not the client's:

`Settings → Users → System users → [ours] → Add assets` (the client's app and WABA, full control) →
**Generate new token**, app = **the client's app**, expiry = **Never**, scopes =
`whatsapp_business_messaging` + `whatsapp_business_management`.

Before building anything on top of it:

```bash
TOKEN=...   # the System User token
WABA=...    # the client's WhatsApp Business Account ID

curl -s "https://graph.facebook.com/v21.0/debug_token?input_token=$TOKEN&access_token=$TOKEN" | python3 -m json.tool
curl -s "https://graph.facebook.com/v21.0/$WABA/message_templates?access_token=$TOKEN" | python3 -m json.tool
curl -s "https://graph.facebook.com/v21.0/$WABA/phone_numbers?access_token=$TOKEN" | python3 -m json.tool
```

`expires_at: 0` means the token is permanent (verified 09/09). In `granular_scopes`, a scope limited to
specific assets carries a `target_ids` list — **the client's WABA has to be in it**. That is the most
direct answer to "does this token reach their account", and it costs one call.

If calls 2 and 3 return 200, the access model works. If they return a permissions error, ask for the
portfolio seat rather than asking the client for a token of their own.

---

## Steps only the client can take, whatever access we hold

1. **Create the Meta app** and attach it to their Business Portfolio. (Meta rejects app names containing
   "WhatsApp".)
2. **Hold the SIM of the real number** — the verification code arrives *at that number*. With a
   portfolio seat we add and register the number ourselves; the client only reads the code out.
3. **Business verification** — company documents, 2 to 10 working days. Gates the number count (2 → 20)
   and the messaging volume, so start it early.
4. **Add a payment method** — on the **production WABA**, billing is per WhatsApp account. Every
   message this app sends is *business-initiated*, and Meta will not deliver those without billing
   on the client's account. This is the failure mode where everything on our side is correct and
   nothing sends. What the flow asks, as seen on 25/09:
   - a notice that Meta may place a **temporary pre-authorisation hold** on the card, reversed
     within about 24 hours — worth telling the client before they see it on the statement;
   - **business name**: the legal name of the company behind the VAT number (it goes on Meta's
     invoices), not a person's name nor the brand;
   - the registered address and the **EU VAT number** (`PT…`); with a valid one Meta, invoicing from
     Ireland, applies the reverse charge;
   - the currency, when asked: **EUR** — Meta does not let it be changed afterwards.

## When the setup is done

Offer to hand back the **portfolio seat** and any **app roles** assigned to individuals for the initial
setup. What must stay, for as long as we operate the channel: the WABA sharing (*Manage phone numbers and
message templates* + *Messages*) and the app access.
