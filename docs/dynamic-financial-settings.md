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
decisions lock credit settings, then VH, then the proposal inside an InnoDB
transaction, before eager-loading the observation or any other consistent read.
This order avoids old snapshots and MariaDB 11.8 snapshot-isolation error 1020
when a manual writer commits during the VH lock wait. A remaining database
conflict (1020/1213) rolls back and returns HTTP 409 asking the human to reload;
it is not automatically retried or recorded as a completed decision. Other
database failures propagate. The proposal remains pending after a rolled-back conflict.

Approval checks the baseline value/version and subsequent source observations.
A stale proposal is recorded as stale without writing settings. A second decision
returns HTTP 409; a decided proposal is never reset to pending. Repeated fetches
reuse the existing proposal and notification. A changed baseline can create a new
proposal without reviving the old one. Manual credit and housing forms also check
their submitted version under the settings lock.

Housing uses a persisted `general_settings.vh_euribor_revision`, incremented under
the row lock only when its stored value changes. Proposals capture that number in
`current_revision`; both revision and opaque form token are checked while locked.
An A→B→A sequence is stale even with a frozen clock. The token includes the row ID
revision and stored value. Including value also rejects a form opened before a
legacy writer changed only the value during a code rollback. This does not detect
legacy A→B→A writes without a revision bump and does not replace the operational
ban on old writers. The manual form and human approval use
the same transactional writer. No-op saves and rejection do not increment it.
Approval compares value, revision and token from the locked VH row; a plain
read after waiting for the lock could still see an earlier REPEATABLE READ snapshot.
Legacy proposals without a provable revision fail closed as stale on approval;
their history remains available, and they can still be rejected with an audit.

Euribor 6m/12m versions also include the latest persisted credit audit ID whose
`changed_keys` contains that rate. The existing credit writer creates this
monotonic ID in the same transaction as every effective change, so A→B→A by the
same actor in the same second invalidates the original proposal without a new
migration. Changes to other keys do not invalidate it. Preserve these audit rows
and their IDs; truncating/reseeding history or writing outside the audited writer
breaks this guarantee. Both token formats change on this release: pending rate
proposals from the previous format become stale and need a new detection/recheck.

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

The detector exits `0` when all enabled sources were processed, including valid
observations that match current values, previously recorded observations and a
valid DRE collection without relevant fiscal news. It reports `Sem novas propostas.`
when that successful run creates no proposals; disabled sources are not failures.
BPstat requests the latest observations, so an empty/malformed dataset or an
unusable latest value is an incomplete collection, not evidence of no change.
Incomplete collections exit `1`: the console identifies failed sources and
distinguishes partial collection from no source being processed in full. A source
counts as processed only after its observations and consumers finish successfully.
The summary counts fully processed sources and newly created proposals. Other
sources still run and committed proposals remain available for human review;
neither success nor failure applies financial values.

Apply `2026_09_28_120000_create_dynamic_financial_settings_tables.php` in the target
local validation environment before using the feature. Its two new tables use
InnoDB and logical references, with no foreign keys. The service fails closed
when any table required for its transaction is missing or not InnoDB. No MIDA
table, process tool, process link, customer document or process data is introduced.
Both tables are classified as configuration in the RGPD retention inventory.

The additive `2026_10_23_120000_add_vh_euribor_revision.php` adds the two numeric
revision columns without rewriting financial values or decision history. Existing
settings start at revision zero; this is an installation boundary, not an inferred
history. Old forms are invalidated. Apply the migration before the new code in a
coordinated window without old writers: mixed code versions cannot safely maintain
the counter. Inspect table size/engine and DDL locking requirements before any
production migration. No production migration is performed by local validation.
Schema rollback refuses to erase used or captured revisions, including revision
zero, to prevent token reuse. Retain the columns for a code rollback; never use the
old vulnerable approval writer as a security rollback.

## Validation

Focused PHP coverage includes BPstat fixtures/errors, all three Euribor settings,
housing rounding and independence, stale/manual writes, decisions, notification
ownership, DRE review-only behavior and scheduler locks/failure isolation.
Concurrency coverage uses a second process on the isolated test database.
Readiness tests consume cumulative process output: Symfony's `waitUntil()` can
miss a READY event already drained by `isRunning()`, particularly on Windows.
The test-only helper handles consumed/split markers and reports premature exits;
it does not retry the operation or extend the existing process deadline.

Destructive tests require `APP_ENV=testing`, `DB_CONNECTION=mysql`,
an explicitly configured database exclusive to this run, and confirmation of
`SELECT DATABASE()` before the run. Never point them at the development database
`lf_seguros` or another session's test database. Concurrency children inherit the
effective connection and verify its configuration and server/database identity;
no fixed name or port is required, and cached configuration cannot silently
redirect them. A server's internal `@@port` need not equal its mapped client port.
Before concurrency tests, export `LF_CONCURRENCY_DATABASE` with that exclusive
database's name as an explicit ownership confirmation. Without a matching value,
the class skips before rebuilding schema; it never falls back to a shared default.

JS coverage checks settings state/version rearming and actual notification clicks.
Build and formatting checks are compared with the exact current main baseline.
Real BPstat requests, real DRE PDF extraction, server cron and deployment are not
validated by fake HTTP/local tests. They remain separate manual validation steps.
