# Dynamic financial settings

Supersedes the implementation prepared for PR #430. Refreshed locally against
`origin/main` at `ec2240bf29856eb83c3dbb32bd82f9ff78e8f08e` (7 October 2026).

## Contract

External collection only records observations and creates proposals with in-app
notifications. Effective settings change only after an authorized human approval.
Rejection does not change settings. There is no automatic approval/rejection policy.
The configurable policy work described by LF-100459 is outside this change.

| Setting | Source | Precision | Writer after human approval |
| --- | --- | --- | --- |
| `rates.euribor_6m` | BPstat monthly average, series `13168438` | 4 decimal places | `CreditSimulatorSettings::put` |
| `rates.euribor_12m` | BPstat monthly average, series `13168437` | 4 decimal places | `CreditSimulatorSettings::put` |
| `vh_default_euribor` | BPstat monthly average, series `13168437` | 3 decimal places, half-up | `GeneralSetting::setValue` |

Values are percentages; there is no implicit conversion to fractions. The two 12M
consumers share one external fetch per run, but have independent current values,
observations, baseline versions, proposals and decisions. Credit and housing
approvals cannot decide or overwrite each other.

Housing is normalized before comparison and fingerprinting: `2.9537` becomes
`2.954`. When its effective value is already `2.954`, no proposal or notification
is created. The original BPstat value is retained as `metadata.source_value`.
The existing manual housing range, 0–5%, remains enforced.

## Sources and error handling

BPstat metadata endpoint:
`https://bpstat.bportugal.pt/data/v1/series/`

BPstat data endpoint:
`https://bpstat.bportugal.pt/data/v1/domains/22/datasets/2829cb9155cb4f6ba6906db6b204c4bc/`

The provider validates series, dataset, dimensions, unit, monthly frequency,
month-end dates, latest value and supported range. Connect/request timeouts are
5/20 seconds, redirects are disabled, and requests have no immediate retry.
Invalid, missing, malformed or future values cannot update a setting. A failed
source does not stop collection of the remaining BPstat series or DRE. The next
scheduled run can retry; a partial run returns a failure exit code.

IMT (`imt_hpp_continente`) and stamp duty (`selo`) reuse `MidaDreFeedClient` and
`MidaDrePdfExtractor`, including their URL/PDF safety checks. Relevant fiscal
mentions create review-only observations with `value=null`, bounded evidence,
diploma, publication reference and PDF hash. They do not establish legal values
or effective dates. Concluding a review requires a note and never writes numeric
tax settings; those remain subject to the existing manual, audited form.
The feed is a bounded discovery window, not a historical archive.

## Authorization and notification flow

`/admin/variaveis-dinamicas` is guarded by `canView`: CEO/SuperAdmin, plus optional
configured in-app recipients. Only CEO/SuperAdmin can decide proposals. The POST
route declares `authz:canDecide`; the controller and service enforce the actual
runtime guard. Receiving a notification does not grant decision rights.

A stable per-proposal/per-recipient UUID prevents duplicate database notifications.
No email or queued external notification is sent. Clicking a notification opens
its persisted proposal, including its current status after a decision. Decision
controls only appear for a pending proposal. Notifications remain historical
alerts; their read/unread flag describes whether the recipient opened them.

## Concurrency and audit

Observations have unique fingerprints. Proposals have a unique observation and
baseline-version pair. Fetches lock settings before reading a baseline, and
decisions lock the proposal and settings inside an InnoDB transaction.

Approval checks the baseline value/version and subsequent source observations.
A stale proposal is recorded as stale without writing settings. A second decision
returns HTTP 409; a decided proposal is never reset to pending. Repeated fetches
reuse the existing proposal and notification. A changed baseline can create a new
proposal without reviving the old one. Manual credit and housing forms also check
their submitted version under the settings lock.

Audit includes the original setting value, proposed/applied value, provider,
source URL/identifier, reference/publication dates, fetched timestamp, actor,
decision timestamp, status and note. Credit retains its existing setting audit;
housing uses the proposal and linked observation. Whole external responses are
not stored: only normalized metadata, hashes and bounded DRE evidence.
Source failure logs contain normalized context and exception class, not external
bodies, credentials or exception messages.

## Scheduler and persistence

`php artisan settings:detect-external` runs daily at 18:30 Europe/Lisbon, with
`onOneServer()` and `withoutOverlapping(180)`. Production requires a functioning
scheduler/cron and a shared lock-capable cache when multiple servers are used.
The current main also documents hosts where commands need direct cron entries;
this feature does not install or change server cron.

Apply `2026_09_28_120000_create_dynamic_financial_settings_tables.php` in the target
local validation environment before using the feature. Its two new tables use
InnoDB and logical references, with no foreign keys. The service fails closed
when any table required for its transaction is missing or not InnoDB. No MIDA
table, process tool, process link, customer document or process data is introduced.
Both tables are classified as configuration in the RGPD retention inventory.

## Validation

Focused PHP coverage includes BPstat fixtures/errors, all three Euribor settings,
housing rounding and independence, stale/manual writes, decisions, notification
ownership, DRE review-only behavior and scheduler locks/failure isolation.
Concurrency coverage uses a second process on the isolated test database.

Destructive tests require `APP_ENV=testing`, `DB_CONNECTION=mysql`,
`DB_DATABASE=test_lf_seguros`, and confirmation of `SELECT DATABASE()` before the
run. Never point them at the development database `lf_seguros`.

JS coverage checks settings state/version rearming and actual notification clicks.
Build and formatting checks are compared with the exact current main baseline.
Real BPstat requests, real DRE PDF extraction, server cron and deployment are not
validated by fake HTTP/local tests. They remain separate manual validation steps.
