# WhatsApp — getting access to the client's Meta account

How the L&F WhatsApp channel is wired to Meta: which two assets in the client's Meta account we need,
how each one is actually granted, and the traps that cost hours or burn a phone number.

Everything here was verified on screen between 08/09 and 23/09/2026. Where it was not, it says so.

For what the app does with the channel once access exists — notification types, templates, opt-in — see
[email-notification.md](./email-notification.md) and the `whatsapp` block in `config/services.php`.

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

---

## Receiving replies: two links, and only one has a screen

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

**2. The WhatsApp account → the app.** This one has **no screen**. A WABA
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

**This is once per WhatsApp account, not once per environment.** Production
reuses it: what changes at the cutover is the Phone Number ID (env var) and the
Callback URL (app screen). The exception is a real number that lands in a
*different* WABA — that account needs its own subscription.

**How to tell the two failures apart.** Look for the request on the host:
`docker logs --since 20m <app container> | grep webhooks/whatsapp`. A `GET`
with `hub.challenge` and a `200` means the address and the verify token are
right. No `POST` after that means Meta is not delivering — and the subscription
above is the first thing to check, before blaming the app being unpublished.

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
| Inbound replies arrive in the wrong environment | A Meta app has **one** Callback URL | Finish all conversation testing before the production switch |
| A template submitted as Utility comes back **Marketing** | Meta's classifier overrides the category after submission | No appeal while the template is *In review* (verified 08/09); wait for Approved/Rejected, then open a case in Business Support Home |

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
2. **Register and verify the real phone number** — the verification code arrives *at that number*.
3. **Business verification** — company documents, 2 to 10 working days. Gates the number count (2 → 20)
   and the messaging volume, so start it early.
4. **Add a payment method.** Every message this app sends is *business-initiated*, and Meta will not
   deliver those without billing on the client's account. This is the failure mode where everything on
   our side is correct and nothing sends.

## When the setup is done

Offer to hand back the **portfolio seat** and any **app roles** assigned to individuals for the initial
setup. What must stay, for as long as we operate the channel: the WABA sharing (*Manage phone numbers and
message templates* + *Messages*) and the app access.
