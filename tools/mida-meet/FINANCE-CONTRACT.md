# Offline Recall finance contract (LF-100513)

`RecallBillingImportSource` implements the existing `BillingImportSource` and emits the existing version-1 synthetic import document. It consumes a **local normalization contract**, not a claimed Recall API response. It has no HTTP client, credentials, provider configuration or activation flag. `mida-finance:offline --file=... --from=... --until=...` recognizes `contract_version` and uses this source; ordinary synthetic imports remain compatible.

## Public evidence checked on 14 October 2026

- [Tracking and Calculating Usage](https://docs.recall.ai/docs/calculating-usage): usage is scoped to a workspace; active bot time includes waiting and non-recording time. Lifecycle observations do not prove the invoice amount, credits, tax or negotiated tariff.
- [Get Usage, current reference](https://docs.recall.ai/reference/billing_usage_retrieve): region/workspace-scoped usage with start/end query bounds. The current rendered reference does not expose a complete response schema.
- [Get Usage, version 1.10](https://docs.recall.ai/v1.10/reference/billing_usage_retrieve): documents aggregate `bot_total` in seconds. The guide describes bot hours; a future network implementation must pin the API version and verify units against the authorized workspace. This adapter does not guess a unit or consume either response automatically.
- [Retrieve Bot](https://docs.recall.ai/reference/bot_retrieve): bot identity/lifecycle and recording data can support later correlation. No invoice-detail endpoint or itemized invoice schema was verified or implemented.

No live workspace, invoice, balance, provider pricing or provider credentials were inspected.

## Input

```json
{
  "contract_version": 1,
  "synthetic": true,
  "source": "fixture://recall-finance",
  "workspace_id": "synthetic-workspace",
  "region": "eu-central-1",
  "account": "mida-meetings",
  "records": [{
    "kind": "usage",
    "scope": "aggregate",
    "origin": "workspace_usage",
    "reference": "fixture://usage-export",
    "service": "recall",
    "external_id": "synthetic-october-usage",
    "version": 1,
    "from": "2026-10-01T00:00:00Z",
    "until": "2026-11-01T00:00:00Z",
    "currency": null,
    "payload": {
      "quantity": "3600",
      "unit": "second",
      "complete": true,
      "observed": "3500",
      "estimated": "3700"
    }
  }]
}
```

`account` is an explicit local scope mapping, not a workspace identifier inferred by the adapter. Mapping an actual workspace to `mida-meetings` requires evidence that the imported account contains only the intended scope. Unknown/foreign accounts remain unmapped and cannot trigger local invoiced limits.

All quantities and monetary values are non-negative decimal **strings**; missing values stay null. Units and currencies are explicit and never converted through floating point or an assumed exchange rate. Period bounds are canonical UTC, inclusive start and exclusive end, including subsecond precision.

| Field | Meaning |
|---|---|
| `external_id`, `version` | Stable logical record identity and immutable correction version. Use distinct IDs for distinct sessions/documents; never synthesize a new ID on retry. |
| `source`, `reference`, workspace/region | Import and record provenance; retained locally, excluded from public finance responses. |
| `scope=aggregate` | No bot/session/recording attribution is allowed. |
| `scope=bot_session` | Requires explicit `bot_id` and `session_id`; optional `recording_id`. Several sessions may share one bot. These are correlation evidence, not a meeting allocation. |
| `origin` | `workspace_usage`, `bot_lifecycle`, `billing_document`, or `manual_correction`. Lifecycle data require a bot session; workspace usage must be aggregate usage. |
| `quantity` | Reported quantity in the explicit unit; never filled from an estimate automatically. |
| `observed` / `estimated` | Observed duration / local estimate; neither proves a charge. |
| `billable` / `billed` | Identified billable duration / duration supported by a billing document. Lifecycle/workspace observations cannot claim `billed`. |
| `complete` | Whether the specific report/document is complete; does not certify local measurements or account mapping. |

Invoice and credit payloads reuse `SyntheticBillingImport` validation. An invoice needs currency, amount and completeness. Credit balances remain explicitly synthetic or unavailable. Documents contain financial fields only; titles, participants, transcripts, arbitrary metadata and meeting URLs are discarded.

## Persistence and reconciliation

Import/file hashes plus `(kind, provider, account, external_id, version)` prevent duplicate charges, including restart. Changing an immutable version is rejected atomically; a higher version preserves the previous record and previous reconciliation snapshots. New periods and currencies stay separate. Overlapping usage reports, including session reports alongside workspace totals, remain ambiguous rather than being summed. No provider aggregate is prorated across months or meetings.

Only the latest record version contributes to a new reconciliation. Public financial views whitelist financial metrics and expose a bounded history (20 calculations and 20 alert events per selected period), without bot/session IDs, workspace IDs, record IDs, import provenance, recipients or private meeting data. Historical database snapshots remain preserved beyond this display limit.

## Email Settings preparation

The new `mida_finance_alert` type starts inactive, disabled and **without approved recipients**. CEO/SuperAdmin form an authorization whitelist, not an approved mailing list. Other roles and raw email addresses are excluded from preparations. The regular service, enabled checks, notification channels/queued dispatch, admin update/bulk/test/custom-test paths and UI keep the type disabled even if its database setting is forced enabled.

The offline command records one immutable preparation per event/request. Repeating the request, restarting or replaying a late billing correction does not create another preparation of that event. Distinct manual preparation requests have a 15-minute cooldown and a maximum of three per event, serialized by the alert row lock. These are local preparation bounds, **not approved production email retry/rearm rules**. Failures retain a content-free reason; no transport is invoked and no mail job is queued. `reached` and `exceeded` remain distinct existing events; no automatic rearm or meeting budget block is introduced.

Real delivery must separately define per-recipient success/unknown-send handling before retrying; blindly replaying a partially successful email batch would duplicate successful recipients. The current local adapter intentionally has no transport to retry.

## Decisions still required

André must approve financial administration roles, tariffs and their provenance, limits, calculation basis, recipients, trigger/rearm and actual delivery retry rules. Provider qualification must confirm API version/units, workspace mapping, authorized invoice export/detail availability, credit/free-hour conditions and bot/session correlation. No financial write routes or active provider imports are introduced here. The official card acceptance text was not available in this checkout; the supplied continuation checklist guides this round.
