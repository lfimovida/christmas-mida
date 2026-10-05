# LF-1437 — Production readiness audit

This is the historical audit of the pre-fix branch. See **Blocker resolution follow-up** and **MEDIUM findings follow-up** at the end for current validation; the original evidence below is preserved.

Audit date: 2026-09-29. Scope: current feature branch, without behavior changes, deployment, merge, commit or push. The final office GLB and Ingryd's workflow validation are not deployment gates.

## Executive summary

**C. NOT READY — BLOCKERS FOUND.**

Two database blockers prevent approval of the current implementation: five prohibited foreign keys involving `mida_*` tables, and an implicit storage engine despite bootstrap/activation depending on transactional row locking. Fault injection and simultaneous activation reproduce data loss/inconsistent state on MyISAM. The same operations behave correctly on InnoDB.

The normal paths passed 102 PHP tests / 1,270 assertions and 91 JS runner cases. Production build succeeded. No behavior correction was made. Storage is suitable with the persistent filesystem deployment described below; the actual PROD installation was not accessed.

## Git state

- Fetch: completed successfully after sandbox escalation; RTK unavailable in PATH.
- Branch: `codex/mida-visual-assets`.
- HEAD: `43caf09c3cc173b6a1c733c688d452bf3c7e5118`.
- `origin/main`: `ed7b4766e5003d99b0744b0843b8173801c71e6c`.
- Ahead/behind relative to main: **7 / 230**. No integration with the latest main was performed.
- Initial `git status --short`: empty.
- Existing PR: [#428](https://github.com/lfimovida/lf-seguros-web/pull/428), OPEN, base `main`. Its title says **LF-1428**, rather than LF-1437; confirm task metadata before release.

Exclusive commits:

```text
43caf09c3 Merge origin/main into codex/mida-visual-assets
f93806b26 docs(mida): document DEV bootstrap and 3d release deployment
d32f4b327 feat(mida): add 3d designer visual assets access
b7a5d5238 feat(mida): add versioned 3d visual assets management
13468784c Polish MIDA visual releases and add safe deletion
b798fdfc0 Fix oversized MIDA visual upload feedback
475927fa6 Add DEV MIDA visual release management
```

## Current architecture

Upload → controller authorization / request limits → `MidaGlb` container and avatar/environment validation → generated immutable private path + SHA-256/MIME/size/name → immutable release composition → private preview → revision-checked activation → singleton active release + activation history → Inertia props / current endpoint → Three.js runtime.

Inventory:

| Layer | Implementation |
|---|---|
| Migrations | Five `database/migrations/2026_09_25_*mida*.php` files: create releases/active/events, deleted_at, scene_config, environment, designer role |
| Models/services | No new Eloquent visual models or service layer; Query Builder plus `app/Support/MidaVisualAssets.php` and `MidaGlb.php` |
| Controller | `app/Http/Controllers/Admin/MidaVisualAssetsController.php` |
| Routes | `routes/web.php`: `/admin/mida-assets/*`, `/mida/visual-assets/current`, release/hash GLB delivery |
| Authorization | `web` + `auth`; controller `manage()` and `viewer()`; upload `throttle:10,1`; `MidaAccess` capability gates |
| Role | Migration + `RolesSeeder`; `3D Designer` has `manage mida visual assets`; dedicated homepage/card |
| Config/storage | `config/services.php`, `config/filesystems.php`; explicit `private` disk |
| Bootstrap | `app/Console/Commands/BootstrapMidaVisualRelease.php` |
| Frontend | Manager/preview pages; `MidaAvatar`, `MidaAvatarScene`, `MidaModel`, `MidaEnvironment`; widget/inline/live-page props |
| Existing tests | Visual assets/bootstrap/GLB, capability/visibility/homepage, JS wiring/live props/designer card |
| Existing deploy notes | `docs/mida-visual-assets.md`, README, Compose, Dockerfile/entrypoint, shared-host `deploy.sh` |

Reusing an asset copies metadata/path into the new composition; it does not re-upload bytes. Rollback reactivates an older non-deleted release. Deletion is soft, retains files/history, and refuses the active release.

## Production assumptions found

- No local/dev/debug check gates this feature. A read-only boot with `APP_ENV=production`, debug false and flag true resolved the routes/config normally.
- Runtime reads `config()`, not direct `env()`. A separate temporary config cache also preserved the enabled flag and designer avatar defaults in production mode. The normal application's config cache was not changed.
- `MIDA_VISUAL_ASSETS_ENABLED` defaults false. Docs/Compose comments say DEV-only and the manager displays `Ambiente DEV`; these are documentation/UI assumptions, not runtime restrictions.
- The feature explicitly uses the local filesystem-backed `private` disk. `assetPresent()` calls `hash_file(Storage::disk('private')->path(...))`; changing `FILESYSTEM_DISK` to S3 would not migrate this feature or make it S3-compatible.
- Bootstrap requires shipped, readable `public/mida/avatar/mida.glb` and `mida-full.glb`; both are tracked assets, not local fixtures.
- Legacy GLB/PNG URLs start at `/mida/...`. Domain-root hosting is assumed, consistent with the current deployment; a subdirectory deployment needs verification.
- No Windows path, localhost host, public storage symlink or manually created release is required by the feature.
- PROD role lists, PHP/proxy limits, DB engines and actual storage mounts were not available. They must be checked on the destination.

**Is there a blocker preventing safe direct PROD use? Yes: the database blockers below. There is no APP_ENV restriction preventing execution in PROD.**

## Database/migrations

The three visual tables have primary keys, appropriate nullable author/actor/initial-active references, revision default 0, timestamps, JSON composition fields, and nullable environment/scene additions. Lookup/history indexes are currently generated by the foreign keys. Retain explicit indexes when removing those keys, especially `activation_events.to_release_id` used by delivery authorization.

There are five FKs in the initial migration: release creator → users, active release → releases, event from/to → releases, event actor → users. User deletions apply SET NULL; release references apply RESTRICT. These still violate the mandatory no-FK rule for `mida_*`.

No engine is specified in the migrations or MySQL connection config. On this local MariaDB **11.4.12**, the default and inspected application/test tables were **InnoDB**. That observation does not establish the DEV/PROD engines described in project constraints.

Actual feature migration down/up passed in `test_lf_seguros`; a subsequent `migrate --force` returned `Nothing to migrate`. Under a MyISAM session default, those same migrations created all three tables as MyISAM, without effective FK guarantees. Role migration rollback deliberately retains the role/users/visibility. Initial migration rollback drops visual history/records and permission; it is not an application rollback procedure.

Nullable column additions do not require a backfill; default scene resolution handles old releases. Full migration coverage against a copy of real PROD data was not performed. Never run `migrate:fresh` or audit probes on PROD.

## Bootstrap audit

| Scenario | Expected | Result |
|---|---|---|
| A: empty releases + shipped legacy assets | One valid active release, defaults, revision 1, system event | PASS on InnoDB; copied SHA-256/size match sources |
| B: repeat | No duplicate files/releases/events/revision | PASS |
| C: valid active release exists | Preserve active state/revision | PASS, including revision 7 |
| D: missing bust or full | Explicit failure, no import/state | PASS |
| E: invalid bust or full | Explicit failure, no import/state | PASS |
| F: second asset write fails | Remove first copy; no DB/history/revision changes | PASS |
| History insert fails on InnoDB | Full rollback + file cleanup | PASS: 0 releases/events/files, null active, revision 0 |
| History insert fails on MyISAM | Same guarantee | **FAIL: 1 release, active/revision 1, 0 events, 0 files** |

Both GLBs are validated before import; generated targets are checked, copies are hash-verified, and recorded imported paths are cleaned on exceptions. Existing inconsistent releases cause explicit failure. A valid inactive release with an empty active pointer makes bootstrap return success without activation: it is an initial installer, not a recovery/repair command.

Clean-environment gate was simulated using fresh test migrations, no releases, real shipped legacy GLBs, fake private storage and bootstrap. Active URLs, default scene, preview and manager resolved correctly. Exact appearance/GPU rendering was not visually measured; the bytes and framing defaults match the legacy inputs. No office GLB is needed for this gate.

## Storage audit

- **Persistence:** drafts and active assets share `storage/app/private/mida-visual/`; activation does not move/delete files.
- **Privacy:** authenticated controller serving; preview requires management, runtime serving requires MIDA visibility + avatar capability and an activation event. Draft runtime requests are rejected. Formerly active bytes remain readable for mounted clients; this is deliberate.
- **Serving:** no temporary URLs or `storage:link` dependency. Paths are generated, client filenames are metadata only, slots/hashes are checked, and Content-Type is fixed to GLB with `nosniff`.
- **Cache:** preview/current use private/no-store; activated immutable bytes use private/max-age 31536000/immutable.
- **Deploy survival:** supplied Compose mounts named `storage` at `/var/www/html/storage`; the entrypoint creates/chowns private directories. Shared-host `deploy.sh` pulls code/copies public assets without deleting private storage. Actual PROD persistence/permissions and shared storage across replicas remain deployment gates.
- Back up database and private storage consistently. Do not remove/recreate the named volume, run `down -v`, or use an ephemeral application directory for private assets.

## Permissions

| Role/action | Result |
|---|---|
| 3D Designer / manager, upload, preview, activate, reactivate | PASS |
| 3D Designer / permission set | Only `manage mida visual assets`; no CEO/SuperAdmin inheritance |
| 3D Designer / general settings | Denied; dedicated homepage exposes only visual manager shortcut |
| 3D Designer / MIDA avatar | PASS with configured visibility/capability; voice absent by default |
| User without management permission / index, upload, preview, activate, reactivation, delete | 403 |
| Unauthorized environment preview/current/active delivery | 403 |
| MIDA viewer / draft bytes | 404; unavailable to runtime viewers |
| Feature disabled / management | 404 |

Migration extends `mida_visible_roles` only when it exactly equals the old default. Explicit custom lists, including an empty list, are preserved. An explicit `MIDA_AVATAR_ROLES` also takes precedence. Include `3D Designer` in both lists where appropriate; do not replace PROD audiences blindly. Assign the role to the intended user through existing user management.

## Upload/GLB validation

Avatar: `.glb` extension, per-file size, GLB magic/v2/total/chunk lengths, JSON glTF 2.0, BIN/buffer shape, no URI anywhere, required clips (`idle/speaking`, `stand/talk`) and a recognized mouth morph name. Environment adds MIME allowlist and reachable scene/node/mesh checks without avatar clip/morph requirements.

Representative mutations of magic, version, total length, truncation, JSON chunk/type, BIN chunk/type/length were rejected for both validators (16 checks). Existing tests also reject external URIs, bad animation data, oversized uploads and invalid scene nodes; rejected uploads create no usable release. Missing/hash-modified bytes are refused during reuse/activation/delivery.

This is a focused validator, not complete glTF semantic validation: accessor bounds, real animation channels/morph geometry and cyclic graph correctness are not fully checked. Preview/error boundaries mitigate malformed-but-accepted assets. Avatar MIME is recorded from bytes without the environment's allowlist; it is not trusted for authorization or serving.

| Layer | Required limit | Current app expectation | PROD action |
|---|---|---|---|
| Laravel file validation | Bust/full ≤32 MiB each; environment ≤64 MiB | 32768/65536 KiB | Keep app limits |
| PHP upload_max_filesize | ≥64 MiB for full environment capacity | Local CLI 32M; Dockerfile 2048M | Check actual web SAPI; at least 64M |
| PHP post_max_size | >128 MiB + multipart overhead for all three files | Local CLI 80M; Dockerfile 2100M | Recommend 160M or greater |
| Apache/web server | ≥full permitted request body | Dockerfile LimitRequestBody 2306867200 bytes | Verify actual host; ≥160 MiB recommended |
| Proxy/ingress | ≥full permitted request body | No effective PROD setting available | Confirm ≥160 MiB and 413 feedback |
| PHP memory | Enough for validation/metadata + framework | Local CLI 128M failed; tests passed at 512M; Dockerfile 512M | Verify web/CLI memory, baseline 512M; maximum-size processing not stress-tested |

PHP-rejected files and ValidatePostSize/Inertia overflow produce explicit app feedback. A proxy-generated 413 occurs before Laravel and its user-facing handling was not verified.

## Preview isolation

The selected release is passed directly to both preview avatars. No activation, message, voice or conversation action exists in the preview component/controller. A designer preview request left conversation/message/memory/process-link/activation counts unchanged and the active pointer unchanged.

The entire page is not a dedicated isolated application: `app.jsx` keeps the global `MidaMount` beside every Inertia page. On a cold page load its existing proactive digest may issue a read; existing widget/voice state can survive navigation. The preview does not initiate those actions itself, but the global widget remains available. Classify this as a non-blocking isolation/workflow caveat, not as a proven new data-access vulnerability.

## Activation / rollback / concurrency

A → B → A passed with actor/timestamp history, final revision 3 and A active. `expected_revision`, active singleton row lock, transaction and missing-file checks are implemented. Repeated current-release activation and stale revisions are controlled errors. Active deletion is refused; reused files/history survive soft deletion.

Two synchronized PHP workers invoked the real activation action with Laravel requests and the same expected revision 1, pausing while holding/read-attempting the singleton lock:

| Engine | Outcomes | Final revision | Events including bootstrap |
|---|---|---|---|
| InnoDB | One 302 success; one ValidationException/422 conflict | 2 | 2 |
| MyISAM | **Two 302 successes / silent overwrite** | **2** | **3** |

These probes tested the controller action with concurrent database connections, not a remote HTTP load test. HTTP auth/route behavior is separately covered by feature tests. Original empty InnoDB schema was restored afterward.

## Fallback behaviour

Backend tests verify missing environment and hash-modified avatar behavior. Unavailable environments leave bust/full URLs intact; invalid active avatar bytes return legacy fallback URLs through null active props. Delivery verifies SHA-256 before sending bytes.

The added React runtime test bundles the real `MidaAvatarScene` with controlled R3F/Three/loaders. Missing, inaccessible and corrupt environment failures preserve the avatar, contact shadows and alert; attempts are bounded, a new valid URL recovers, and three close/open cycles dispose the PMREM target. These are loader-error simulations, not GPU or real-network validation. Full avatar/WebGL failures use the existing static PNG error boundary.

## Frontend / Three.js

Active composition follows Inertia navigation and refreshes when opening the widget. Open-time requests have cleanup cancellation. Preview uses explicit selected-release URLs. Media/resize/orientation/keyboard listeners and stage timers have cleanup; there was no observed reload loop.

Shared useGLTF URL caching and avatar `dispose={null}` intentionally retain loaded resources. Distinct release URLs remain cached without explicit eviction, even for reused bytes; long browsing sessions can accumulate cached models. Compact canvas remains alive behind fullscreen, increasing rendering work. Both deserve a later memory/GPU measurement.

`StudioEnvironment` disposes PMREM/target but does not call `RoomEnvironment.dispose()`. The installed Three.js class exposes that cleanup; the omission is also present on `origin/main`, so it is a baseline cleanup finding, not introduced by LF-1437. Real GPU resource usage/context-loss behavior was not profiled.

## Performance observations

Local Windows/PHP 8.2.33 measurements only:

| Asset | Bytes | MiB | Mean SHA-256 time, 20 local runs |
|---|---:|---:|---:|
| Bust | 3563248 | 3.40 | 38.19 ms |
| Full body | 5305432 | 5.06 | 66.93 ms |

Hash verification adds synchronous IO/CPU to shared active props and file serving; these local timings do not predict PROD latency.

A temporary loopback PHP static server delivered tracked assets, without touching current assets or application data:

- Base: 2 requests, 8868680 bytes; three transfer samples 835.46 / 1001.01 / 600.40 ms.
- Base plus environment fixture (same full-body bytes under a different query URL): 3 requests, 14174112 bytes; samples 752.71 / 772.46 / 688.32 ms.
- Samples were sequential, noisy and affected by caching/client overhead; compare extra bytes/requests, not relative latency. They do not measure private-controller overhead, GLTF decoding, GPU or final office performance. Temporary server was stopped.
- Built scene chunk: 965.75 kB / 263.75 kB gzip. Build warned about chunks >500 kB. No definitive office/GPU benchmark was attempted.

## Tests

Database safety preflight resolved APP_ENV=testing, mysql/test_lf_seguros, host 127.0.0.1:3306 and confirmed `SELECT DATABASE()` before destructive tests. Runs were serialized. `lf_seguros` received only an information_schema engine inspection; no destructive test or write targeted it.

PowerShell preamble used for all destructive PHP runs/probes:

```powershell
$env:APP_ENV='testing'
$env:DB_CONNECTION='mysql'
$env:DB_DATABASE='test_lf_seguros'
```

Feature:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/MidaVisualAssetsTest.php tests/Feature/MidaVisualReleaseBootstrapTest.php tests/Unit/Mida/MidaGlbTest.php --display-warnings
# OK: 26 tests, 256 assertions; 01:47.146
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/MidaVisualProductionAuditTest.php
# OK: 8 tests, 56 assertions
```

Regressions:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/MidaProcessLinkTest.php tests/Feature/MidaCapabilityRolesTest.php tests/Feature/MidaVisibilityTest.php tests/Feature/HomepagePerRoleTest.php tests/Feature/Mida/MidaNavigationDeliveryTest.php tests/Feature/Mida/MidaReviewProposalsDestinationTest.php tests/Feature/Mida/MidaSpeechTokenTest.php --display-warnings
# OK: 68 tests, 958 assertions; 01:13.435
node --test tests/js/midaVisualAssetWiring.test.mjs tests/js/midaLivePageProps.test.mjs tests/js/midaDesignerHomepageCard.test.mjs tests/js/midaNavigation.test.mjs tests/js/midaWidgetNavigationWiring.test.mjs tests/js/midaSpeechFailure.test.mjs tests/js/midaSpeechQueue.test.mjs tests/js/midaOfficialLinks.test.mjs
# 90 runner cases passed; includes a script wrapper with 7 navigation assertions
node --test tests/js/midaEnvironmentFallbackAudit.test.mjs
# 1 runtime test passed; expected simulated loader errors logged
```

Other validation:

```powershell
npm run build
# exit 0; Vite built in 1m41s; Windows cp fallback used copy successfully
$paths=git diff --name-only origin/main...HEAD -- '*.php'; foreach($p in $paths) { php -l $p }
# 22 feature PHP files passed
php -l tests/Feature/MidaVisualProductionAuditTest.php
php -d memory_limit=512M vendor/bin/pint --test tests/Feature/MidaVisualProductionAuditTest.php
git diff --check
# all passed
php -d memory_limit=512M "$env:TEMP\lf1437-db-audit.php"
php -d memory_limit=512M "$env:TEMP\lf1437-concurrency-audit.php"
# temporary, guarded reproduction probes: migration round-trip, engine fault injection, concurrent activation
```

Baseline failures: no final selected-suite failures. Full general PHP/JS suites and latest-main integration were not run. Initial sandbox Node EPERM was resolved through escalation; initial 128M PHP execution exhausted memory and passed when repeated at 512M. An added test initially mocked the wrong storage method; the test was corrected and rerun successfully, with no application change. No product failure was attributed to an untested main baseline.

No new process-data tool or changes to MIDA tools/process-link tracking were introduced by the feature. `MidaProcessLinkTest` remains passing.

## Production blockers

### B1 — BLOCKER: prohibited foreign keys

- Evidence: `2026_09_25_080000_create_mida_visual_releases.php` lines 18, 24, 31–33; five effective keys observed under InnoDB.
- Impact: breaks mandatory `mida_*` compatibility constraints. References to non-InnoDB users/tables can prevent FK creation; MyISAM does not enforce these constraints.
- Reproduction: apply the initial migration and inspect information_schema.KEY_COLUMN_USAGE for `mida_visual_%`.
- Minimum proposal: plain unsigned IDs and explicit indexes, without FK/cascade behavior; preserve application-level references/history/cleanup.
- Files: initial migration; a follow-up normalization migration if an already-applied environment needs reconciliation; focused schema tests.
- Risk: low/moderate. Existing applied schema and user deletion/history semantics must be checked. Do not silently rewrite only an already-applied migration and assume it repairs DEV.

### B2 — BLOCKER: engine-dependent atomicity and concurrency

- Evidence: no explicit table engine; bootstrap transaction at `BootstrapMidaVisualRelease.php:31`, activation transaction/row lock at controller lines 260–292. Actual MyISAM failure and concurrent overwrite reproduced above.
- Impact: bootstrap can activate an assetless release; activation/history/revision can diverge; simultaneous activation silently overwrites.
- Reproduction: in the isolated test DB, create actual feature schema with session default MyISAM; inject history-write failure, then synchronize two activation actions at the same revision.
- Minimum proposal: explicitly ensure **InnoDB for these three new transactional tables**, without FKs, and verify/converge already-applied visual schemas. This does not require converting other `mida_*` tables. If these visual tables must remain MyISAM, locking/compensation needs a different reviewed implementation; merely removing FKs does not fix B2.
- Files: initial migration, possible follow-up visual-only engine migration, focused transaction/concurrency tests. If MyISAM is mandatory, controller/bootstrap locking and compensation also need changes.
- Risk: moderate for existing-table conversion (backup, DDL locking, target compatibility); low for empty new tables. Engine decision requires approval before changing behavior/schema.

## Non-blocking findings

| Severity | Finding |
|---|---|
| MEDIUM | Global widget/digest remains available on preview; whole-page isolation is incomplete |
| MEDIUM | Multiple active canvases and unbounded per-URL GLTF cache; GPU/memory ceiling unmeasured |
| MEDIUM | Synchronous hash checks on active props/file serving; full release/history listing unpaginated |
| MEDIUM | Basic GLB semantic validation can accept malformed geometry/channel metadata |
| LOW | Bootstrap is not recovery for a valid draft + empty active pointer |
| LOW | Existing RoomEnvironment cleanup omission also present in main |
| LOW | DEV labels/deploy docs and PR task-number mismatch need clarification |
| POST-PROD UX | Ingryd's workflow/composition feedback and final office placement/performance |

Persistence, role lists, proxy/PHP capacity and engine verification are deployment requirements, not invented current PROD failures.

## PROD deploy runbook

**Use only after B1/B2 have been resolved and revalidated. Commands below run in the actual PROD Laravel directory/container. No deployment commands were executed by this audit.**

1. Confirm the approved code includes the fixes; validate integration against current main through the normal release process. Take a consistent DB/private-storage backup using the existing operational procedure. Confirm persistent storage and destination DB/schema.
2. Deploy the approved code/build using the existing hosting process. In Compose/Coolify the app entrypoint runs migrations; do not run a competing migration process. Shared-host `deploy.sh` migrates but does not bootstrap visual releases.
3. Configure `MIDA_VISUAL_ASSETS_ENABLED=true` for the app and retain the intended existing `MIDA_ENABLED` setting. For normal designer MIDA/avatar access it must be true. In Coolify pass the environment into the app service and redeploy as required. Check roles/limits/mounts below.
4. In a maintenance/controlled rollout window, run the following after the new environment is effective (and automatic migrations finished, if applicable):

```bash
php artisan config:clear
php artisan migrate --force --no-interaction
php artisan migrate:status --no-ansi
php artisan mida:bootstrap-visual-release --no-interaction
```

5. Read-only checks, through the installed Tinker command:

```bash
php artisan tinker --execute='dump(["env"=>app()->environment(),"visual"=>config("services.mida.visual_assets_enabled"),"mida"=>config("services.mida.enabled"),"avatar_roles"=>config("services.mida.avatar_roles"),"visible_roles"=>App\Support\MidaAccess::visibleRoles(),"private_disk"=>config("filesystems.disks.private.driver")]);'
php artisan tinker --execute='dump(DB::select("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (\"mida_visual_releases\",\"mida_visual_active\",\"mida_visual_activation_events\")"));'
php artisan tinker --execute='dump(DB::select("SELECT TABLE_NAME,CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE \"mida_visual_%\" AND REFERENCED_TABLE_NAME IS NOT NULL"));'
php artisan tinker --execute='dump(Spatie\Permission\Models\Role::findByName("3D Designer","web")->permissions->pluck("name")->all());'
php artisan tinker --execute='dump(DB::table("mida_visual_active")->where("id",1)->first()); $release=App\Support\MidaVisualAssets::activeRelease(); dump($release ? App\Support\MidaVisualAssets::filesPresent($release) : false, App\Support\MidaVisualAssets::activeUrls());'
```

Expect approved transactional engines, zero visual FKs, the one designer permission, one valid active pointer, matching hashes and usable bust/full URLs. On the first empty install, revision 1, null actor and no environment are expected. Existing valid active installs must retain their prior revision/release.

6. Assign `3D Designer` through existing user administration. Add it to custom visibility/avatar lists without changing unrelated role audiences. Do not add CEO/SuperAdmin/General Settings/voice privileges.
7. If the deployment uses config caching, run `php artisan config:cache` **after** all config changes. Verify app/web SAPI limits, ownership and private-storage mount. `storage:link` is not a requirement of this feature.
8. Run the smoke checklist; end maintenance with `php artisan up` if maintenance was enabled. Test bootstrap a second time only to verify the expected no-op.
9. Rollback procedures:
   - **Visual release rollback:** manager → retained previous release → Activate, using the freshly displayed revision and recording a reason. Verify pointer/new event/files. Do not delete the release you may need to return to.
   - **Application rollback:** return to the previously approved code/image through the existing deployment mechanism; set visual flag false and clear/rebuild config as needed. Keep visual tables and private files. Legacy GLBs/PNGs remain shipped fallback. Do not use migration rollback to erase release/history or delete a volume as an application rollback.

For Compose commands use `docker compose exec -T --user www-data app` before each `php artisan ...` command. For shared hosting run in the Laravel application directory. The audit did not determine which deployment currently serves PROD.

## Required environment configuration

- Approved transactional engines for the three visual tables and no visual FKs.
- `MIDA_VISUAL_ASSETS_ENABLED=true`, effectively passed to app/config cache.
- `MIDA_ENABLED=true` for designer MIDA/avatar runtime; preserve existing provider configuration. Preview/manager themselves do not require AI calls.
- Custom `mida_visible_roles` and `MIDA_AVATAR_ROLES` include `3D Designer` where desired. Voice defaults remain unchanged.
- Persistent, writable local `private` disk at `storage/app/private`, shared across replicas if there is more than one app instance; consistent DB/storage backup.
- Shipped legacy GLB/PNG assets, correct root URLs and `APP_URL`/HTTPS/session configuration.
- Verified real PHP web/CLI, web-server and proxy limits from the table. Values on actual PROD are unknown.
- No office GLB, manually seeded visual release, DEV-data copy, promotion/approval workflow or new voice credentials required.

## Manual smoke test after deploy

- Designer opens manager/preview; no broader administrative shortcut/access.
- Initial active release has matching legacy bust/full hashes/default scene; repeated bootstrap changes nothing.
- Authorized current/file endpoints work; unauthorized management/preview is denied; draft runtime bytes unavailable.
- Create a controlled release reusing existing assets; preview leaves active revision/history unchanged.
- Activate a controlled change and reactivate previous release; actor/history/revisions coherent; stale activation refused.
- Open/close widget/fullscreen; selected active composition loads and missing/failed office preserves avatar.
- Verify private uploaded file still exists after the next app restart/redeploy against the same volume.

## Recommendation

Do not approve the current branch for enabled PROD use until B1/B2 are corrected by an approved, focused database change and the engine-sensitive tests pass. The remaining infrastructure is compatible with PROD subject to the stated deployment checks. Do not wait for Ingryd or a final office model to resolve these technical gates.

## Changes made during audit

Only tests/documentation:

- `tests/Feature/MidaVisualProductionAuditTest.php` — 8 focused bootstrap/storage/authorization/preview/rollback audit tests.
- `tests/js/midaEnvironmentFallbackAudit.test.mjs` — runtime reconciliation/error/cleanup test with controlled graphics loaders.
- This report/runbook.

No production behavior, migration, role definition, current asset or unrelated task was modified. No commit, push or merge.

## Final git state

- Branch: `codex/mida-visual-assets`.
- HEAD: `43caf09c3cc173b6a1c733c688d452bf3c7e5118`.
- Ahead/behind main: 7 / 230.
- Working tree: only the three new audit files above, untracked. No tracked application changes.

## Blocker resolution follow-up

Date: 2026-09-29. Scope: normal main merge, B1/B2 corrections and regression coverage, authorized after the historical audit above. No MEDIUM/LOW behavior changes.

### Main integration and compatibility

- Previous main integrated by the feature: `65233f1403669a25845e206d905f1aaf26cf5a94`.
- New main: `ed7b4766e5003d99b0744b0843b8173801c71e6c`.
- Normal merge commit: `279fb63efe6113004f7b59557e4a5207975a345f`; no conflicts.
- Three designer tests now assert the homepage redirect/error used by current main's General Settings role middleware. Access remains denied.
- Bootstrap HTTP assertions use `withoutVite()` to remove dependence on a generated manifest.
- Routes, permissions, role/navigation exposure, flags and process-link behavior remain compatible. No application compatibility fix was needed.

### Schema strategy

The initial migration now explicitly creates all three visual tables as InnoDB with plain unsigned bigint relationship IDs and explicit indexes. Five forbidden FKs were removed: `created_by`, `release_id`, `from_release_id`, `to_release_id`, `actor_id`.

The reconciliation migration `2026_09_29_100000_make_mida_visual_tables_transactional.php` handles previously installed schemas: it first removes outgoing FKs across all three tables, then ensures relationship indexes and converts only non-InnoDB visual tables. It preserves rows, IDs, revision, history and existing indexes. Repeating it is safe. Its `down()` intentionally does not restore forbidden FKs or MyISAM. MySQL DDL uses implicit commits, so reconciliation is rerunnable rather than relying on transactional DDL.

Observed through `information_schema` on isolated `test_lf_seguros` (MariaDB 11.4.12):

| Table | Engine | FK count | Index columns |
| --- | --- | --- | --- |
| mida_visual_releases | InnoDB | 0 | PRIMARY(id), created_by |
| mida_visual_active | InnoDB | 0 | PRIMARY(id), release_id |
| mida_visual_activation_events | InnoDB | 0 | PRIMARY(id), from_release_id, to_release_id, actor_id |

PRIMARY(id) serves the singleton active lookup and descending history ordering. Other `mida_*` engines are unchanged by reconciliation, verified by a before/after snapshot. No application or PROD database migration was executed during validation.

Schema tests cover initial visual migration down/up even with a MyISAM server default, reconciliation replay/down/up, five real existing InnoDB FKs removed, MyISAM conversion preserving nonempty data and indexes, and other MIDA engines untouched.

### Bootstrap and concurrency

| Bootstrap scenario on final InnoDB schema | Result |
| --- | --- |
| A: Empty releases | Valid active legacy release, revision 1 |
| B: Repeat | No duplicate release/assets/history or revision increment |
| C: Valid active release exists | Preserved |
| D: Missing asset | Explicit failure; no partial state |
| E: Invalid bust or full asset | Explicit failure; no partial state |
| F: Second storage write fails | Database unchanged and first file cleaned |
| G: History insert fails | Release/pointer/revision/history rolled back; files cleaned |

Two independent PHP processes synchronize before `SELECT ... FOR UPDATE` and hold the acquired lock briefly to ensure overlap. Both use expected revision 1; one returns success (302), one a controlled `expected_revision` conflict (422). Final revision is 2, with one active pointer and two total events (bootstrap plus exactly one change); actor, from/to release and timestamp are checked.

Deleting the creator/actor does not break manager/history/preview or delete the active release: nullable names from left joins remain safe, IDs/history are retained, and active release deletion is refused by the application.

### Retained findings and deployment gates

MEDIUM/LOW findings above remain deferred: cache eviction/multiple canvases, synchronous hashing/pagination, whole-page preview isolation, deeper GLB semantics, RoomEnvironment cleanup and existing DEV labels. No new blocker was identified by main compatibility review. Ingryd feedback/final office performance remain later work.

Actual PROD still requires persistent private storage, correct explicit role lists, upload/proxy limits and the runbook checks above. A final office GLB and Ingryd validation are not prerequisites. Apply migrations before bootstrap; verify all three engines/FK counts before enabling use.

### Final validation commands and results

All destructive database tests used exported `APP_ENV=testing`, `DB_CONNECTION=mysql`, `DB_DATABASE=test_lf_seguros`. Preflight verified the effective driver/configured database and actual `SELECT DATABASE()`; worker processes repeat that guard. No tests ran on `lf_seguros`.

```powershell
$env:APP_ENV='testing'
$env:DB_CONNECTION='mysql'
$env:DB_DATABASE='test_lf_seguros'
C:\php82\php.exe -d memory_limit=512M vendor/bin/phpunit --group migrations tests/Feature/MidaVisualSchemaTest.php tests/Feature/MidaVisualConcurrencyTest.php
# PASS: 6 tests, 95 assertions, 02:42.503
C:\php82\php.exe -d memory_limit=512M vendor/bin/phpunit tests/Feature/MidaVisualAssetsTest.php tests/Feature/MidaVisualReleaseBootstrapTest.php tests/Feature/MidaVisualProductionAuditTest.php tests/Unit/Mida/MidaGlbTest.php tests/Feature/MidaProcessLinkTest.php tests/Feature/MidaCapabilityRolesTest.php tests/Feature/MidaVisibilityTest.php tests/Feature/HomepagePerRoleTest.php tests/Feature/Mida/MidaNavigationDeliveryTest.php tests/Feature/Mida/MidaReviewProposalsDestinationTest.php tests/Feature/Mida/MidaSpeechTokenTest.php
# PASS: 104 tests, 1292 assertions, 01:42.982 (36 feature/audit/GLB + 68 regressions)
node --test tests/js/midaVisualAssetWiring.test.mjs tests/js/midaLivePageProps.test.mjs tests/js/midaDesignerHomepageCard.test.mjs tests/js/midaNavigation.test.mjs tests/js/midaWidgetNavigationWiring.test.mjs tests/js/midaSpeechQueue.test.mjs tests/js/midaSpeechFailure.test.mjs tests/js/midaOfficialLinks.test.mjs tests/js/midaEnvironmentFallbackAudit.test.mjs
# PASS: 91 tests
npm run build
# PASS: Vite build 1m30s; Windows copy fallback succeeded
C:\php82\php.exe vendor/bin/pint --test database/migrations/2026_09_25_080000_create_mida_visual_releases.php database/migrations/2026_09_29_100000_make_mida_visual_tables_transactional.php tests/Feature/MidaVisualAssetsTest.php tests/Feature/MidaVisualReleaseBootstrapTest.php tests/Feature/MidaVisualProductionAuditTest.php tests/Feature/MidaVisualSchemaTest.php tests/Feature/MidaVisualConcurrencyTest.php tests/Support/midaVisualActivationWorker.php tests/Feature/MidaVisibilityTest.php tests/Feature/HomepagePerRoleTest.php
# PASS: 10 files, after targeted Pint formatting
$auditPhpFiles = git diff --name-only origin/main | Where-Object { $_ -like '*.php' }
foreach ($file in $auditPhpFiles) { C:\php82\php.exe -l $file }
# PASS: 22 tracked PR PHP files; all 10 touched/new PHP files also individually linted
 git diff --check
# PASS
```

Initial failures were outdated feature-test expectations (General Settings 403 vs current main redirect, verified against origin/main source) and a test's missing Vite manifest while build was running. They were resolved with test changes; no authorization was relaxed. Earlier wrong GLB test paths aborted before any tests executed. No remaining failure in the requested suites. The full repository suite was not run. Build warnings about asset paths, chunk sizes and Browserslist remain outside this focused correction; controlled fallback test logs are expected.

**A. BLOCKERS RESOLVED — READY FOR MANUAL VALIDATION.** The audit tests and historical report are retained because they provide reproducible regression evidence and a deploy runbook. Only schema behavior was corrected; no current assets or MEDIUM/LOW behavior was changed.

## MEDIUM findings follow-up

Compared against `origin/main` `ed7b4766e5003d99b0744b0843b8173801c71e6c` before implementation. Starting feature HEAD: `3a102a4668555ca71dccea9796e7710fb0cac08b`, clean, 9 ahead / 0 behind. B1/B2, existing assets, permissions, schema and process-data tools are unchanged in this follow-up.

During the final fetch, main advanced by 17 commits to `b3fa30ea9ebe6a83d38b593e562d3e83bd340581`. This was reported before integration. Normal merge `3b8dfcee255949621320f8fa3a8465aa13728415` completed without conflicts and preserved the pending LF-1437 edits without stash/reset. The new main changes affect FINE processing/reporting and related RGPD cleanup; none change the relevant MIDA runtime, parser, support, controller, middleware or routes. Classification is unchanged. Those upstream changes are inherited through merge only and are excluded from the feature diff against current main.

| Finding | Origin | Action | Status | Evidence |
| --- | --- | --- | --- | --- |
| GLTF release URL cache | A. INTRODUCED BY LF-1437 | Track mounted/pending URL owners; evict only the last released URL and dispose loaded geometry/material/texture once. | FIXED | Four runtime tests: 20 URL switches, shared owners, asynchronous Canvas child swap, immediate remount. |
| Compact canvas behind fullscreen | C. BASELINE MAIN | Preserve main behavior; no rendering suspension added. | BASELINE MAIN | Main already keeps compact/fullscreen canvases mounted together; the feature did not add that behavior. |
| Synchronous SHA-256 | A. INTRODUCED BY LF-1437 | Resolve active asset props lazily and reuse verified hashes only within the same request, guarded by stat fingerprint. | MITIGATED | Same-size/mtime corruption is detected on a new request; sensitive operations always rehash. Local timings below. |
| Unbounded releases/history | A. INTRODUCED BY LF-1437 | Independent 25-row pagers; bounded 25-option reuse search by exact ID or note, including up to four selected old releases. | FIXED | Four PHP tests and two JS runtime tests cover ordering, page independence, old asset reuse, authorization and stale search responses. |
| Global widget on preview | B. EXPOSED/AMPLIFIED BY LF-1437 | Explicit preview-only `suppressMidaMount`; unmount widget, invalidate turns, abort streaming and release voice. | FIXED | Direct preview mounts no widget; normal navigation retains it; PHP verifies no conversation/history/process-link writes. |
| Partial GLB semantics | A. INTRODUCED BY LF-1437 | Validate references, byte bounds/stride, animation samplers/channels, node children/cycles and morph accessors in the existing parser. | FIXED | 11 GLB tests / 45 assertions include each negative check, malformed containers and valid padded matrix accessors. Legacy avatar and environment fixtures pass. |
| RoomEnvironment cleanup | C. BASELINE MAIN | Preserve main behavior; no disposal refactor. | BASELINE MAIN | Existing main cleanup disposes the PMREM target but not the RoomEnvironment object. |

### Cache and integrity boundaries

`MidaModel` loads the selected bust/full URL; `MidaEnvironment` loads the selected environment URL. URLs include release ID and asset hash; reusing bytes preserves storage path/hash but still has a distinct release URL. No URL normalization or global `useGLTF.clear()` was introduced. URL owners outside and inside the asynchronous Canvas protect files still loading or mounted elsewhere. Cleanup runs after the final owner leaves, with a deferred task cancelled by an immediate remount. Legacy fixed URLs/preloads are untouched.

Hashing remains mandatory on upload/import, reuse, activation and bootstrap (default forced verification). Active props and file delivery can reuse an existing verification in the current request only. Preview bust/full verification remains forced; environment URL generation can reuse that request's result. Binary/non-Inertia responses no longer eagerly compute unrelated active-release props. Every new relevant request still calculates full SHA-256: a cross-request path/size/mtime cache would miss equal-size/mtime corruption. This is a deliberate integrity boundary, not a claim that all runtime hashing was eliminated.

Local measurement used an isolated copy of the actual full-body GLB (5,305,432 bytes), 50 verification calls, with no DB writes:

| Measurement | Before | After |
| --- | ---: | ---: |
| 50 checks within one request | 2453.452 ms | 302.730 ms |
| 50 checks across fresh requests | 2904.915 ms | 2427.629 ms |

These are local observations, not PROD benchmarks. The fresh-request variation is not an optimization claim. Large final office assets still need the existing post-delivery performance check.

The GLB checks deliberately do not implement a complete glTF validator, geometric quality checks or full sparse accessor validation. Environment GLBs retain separate requirements and do not need avatar animations/mouth morphs. Matrix padding bounds follow [Khronos glTF 2.0 data alignment](https://registry.khronos.org/glTF/specs/2.0/glTF-2.0.html#data-alignment), including allowed omitted trailing padding.

### Validation commands

Database isolation was verified before execution: effective `APP_ENV=testing`, mysql connection and actual `SELECT DATABASE()` = `test_lf_seguros`. No destructive test used `lf_seguros`.

```powershell
$env:APP_ENV='testing'
$env:DB_CONNECTION='mysql'
$env:DB_DATABASE='test_lf_seguros'
C:\php82\php.exe -d memory_limit=512M vendor/bin/phpunit tests/Feature/MidaVisualAssetsTest.php tests/Feature/MidaVisualReleaseBootstrapTest.php tests/Feature/MidaVisualProductionAuditTest.php tests/Feature/MidaVisualPaginationTest.php tests/Unit/Mida/MidaGlbTest.php tests/Feature/MidaProcessLinkTest.php tests/Feature/MidaCapabilityRolesTest.php tests/Feature/MidaVisibilityTest.php tests/Feature/HomepagePerRoleTest.php tests/Feature/Mida/MidaNavigationDeliveryTest.php tests/Feature/Mida/MidaReviewProposalsDestinationTest.php tests/Feature/Mida/MidaSpeechTokenTest.php
# PASS after latest main merge: 114 tests, 1399 assertions, 02:13.803
C:\php82\php.exe -d memory_limit=512M vendor/bin/phpunit --group migrations tests/Feature/MidaVisualSchemaTest.php tests/Feature/MidaVisualConcurrencyTest.php
# PASS after latest main merge: 6 tests, 95 assertions, 02:55.803
node --test tests/js/midaVisualAssetWiring.test.mjs tests/js/midaLivePageProps.test.mjs tests/js/midaDesignerHomepageCard.test.mjs tests/js/midaNavigation.test.mjs tests/js/midaWidgetNavigationWiring.test.mjs tests/js/midaEnvironmentFallbackAudit.test.mjs tests/js/midaVisualAssetCache.test.mjs tests/js/midaVisualPagination.test.mjs tests/js/midaSpeechQueue.test.mjs tests/js/midaSpeechFailure.test.mjs tests/js/midaOfficialLinks.test.mjs
# PASS: 100 tests, zero failures/skips
C:\php82\php.exe vendor/bin/pint --test app/Http/Controllers/Admin/MidaVisualAssetsController.php app/Http/Middleware/HandleInertiaRequests.php app/Support/MidaGlb.php app/Support/MidaVisualAssets.php tests/Feature/MidaVisualProductionAuditTest.php tests/Feature/MidaVisualPaginationTest.php tests/Unit/Mida/MidaGlbTest.php
# PASS: 7 files
foreach ($file in @('app/Http/Controllers/Admin/MidaVisualAssetsController.php','app/Http/Middleware/HandleInertiaRequests.php','app/Support/MidaGlb.php','app/Support/MidaVisualAssets.php','routes/web.php','tests/Feature/MidaVisualProductionAuditTest.php','tests/Feature/MidaVisualPaginationTest.php','tests/Unit/Mida/MidaGlbTest.php')) { C:\php82\php.exe -l $file }
# PASS: 8 files
npm run build
# PASS after latest main merge: Vite 1m51s; Windows asset-copy fallback succeeded
git diff --check
# PASS
```

The separate `pint --test routes/web.php` reports formatting issues already present in the copy of `origin/main:routes/web.php`. Only one route line was added, matching the repository style; mass formatting was intentionally excluded. Initial failures in new tests were fixed (auto-increment fixture assumption and exact count of stale-turn guards); no current feature failure remains. The complete repository suite was not run. Existing build warnings remain.

Manual validation and stale-revision validation passed before this follow-up according to the user. This follow-up has automated validation; no new browser/manual PROD validation is claimed. No introduced MEDIUM finding remains at deployment-blocking severity. Hashing is mitigated while preserving integrity; baseline canvas/RoomEnvironment and final asset performance remain non-blocking follow-ups.

**B. READY WITH NON-BLOCKING FOLLOW-UPS.** This evidence supports moving PR #428 to PR Validated. The PR remains open and is not merged.

## Corrections after the merge-train review (29/09)

Reviews PR-428-A and PR-428-B (head 3aa8fcf87) were NOT READY. Changes since, which supersede the statements above where they differ:

- **3D Designer is deny-by-default** (André's decision). The earlier claim that the role has "no unrelated administrative permissions" did not hold: the Centro de Leads (pool and unowned leads, claim), the `'*'` MIDA lead tools and about 160 controller-guarded GET routes were open to it. Now `RestrictVisualDesigner` (web + api groups, before `SubstituteBindings`) answers 403 outside homepage, profile, manual, logout, MIDA and `/admin/mida-assets/*`; MIDA gives it only tools without business data and an empty digest; homepage `routeAccess` offers it no card. Covered by `VisualDesignerAccessTest` (every registered route).
- **Registo interno:** `3D Designer` is registrable (`REGISTRABLE_ROLE_NAMES`, rank 3, not supervisor-capable), labelled «Designer 3D» in Staff and Organograma, listed in Equipa («Designers 3D»); moving a leader to it dissolves the team.
- **Second round (reviews PR-428-fin-A/B):** legal pages allowed; bell and news hidden for the role; MIDA navigation refuses non-allowed destinations; the refusal carries `X-Refusal-Reason` so the matrix test tells it apart from a controller 403; a failed `hash_file` is not cached.
- **Hashing:** the per-request verification (line "Synchronous SHA-256" above) is replaced by a cross-request cache keyed by path, hash, size, mtime, ctime and inode. Forced verification (upload, reuse, activation, bootstrap) is unchanged. Same-size/mtime corruption is still detected once ctime moves to the next second; `MidaVisualAssetsTest::test_repeated_requests_reuse_the_hash_verdict_until_the_file_changes` proves repeated requests do not re-hash.
- **GLB parser:** the JSON chunk is capped at 4 MiB before `json_decode` (a crafted chunk exhausted 512 MB and killed the worker); mistyped `scene`, animation names and morph target names are validation errors, not 500s.
- **Migration 120000** recognises the old `mida_visible_roles` default in any order.
- `viewer()` answers 404 when the feature flag is off (as `manage()`); the release list no longer sends internal storage paths.

