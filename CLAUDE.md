# lf-seguros-web (Laravel + Inertia/React, Grupo L&F)

Task cards: ProjectsTasks `lf-seguros/` (ids `LF-<n>`; technical cards >= LF-100000, claim with `/data/projectstasks/_agents/claim-task-id lf-seguros [--technical]`).
Working a card (branch, validation block, `## Decisions`, handoff, model routing): use the `software-factory` skill.
Longer lessons live in project memory (`~/.claude/projects/-root-Projects-lf-seguros-web/memory/`); this file only holds what you need before the first command.

## Git and PRs
- Branch `claude/<LF-ID>-slug` off a freshly fetched `origin/main`; work from `origin/...`, never a stale local ref.
- Never merge a PR unless André authorised it for that run. Never touch Ivo's or Ricardo's PRs. (Run of 29-30/09: agents merged only with 2 READY reviews on the exact head; confirm the rule for the current run.)
- Force-push is blocked by the safety hook: push a new branch name, or a merge commit that fast-forwards.
- After any merge check `git merge-base --is-ancestor <tip> origin/main` and the PR's `baseRefName` (a stacked PR can "merge" into another branch).
- `git stash` is shared across worktrees: never stash; revert a file with `git checkout -- <path>` or use a second worktree. Never `pkill -f` by pattern.
- Spawn implementers with `isolation: "worktree"`. Do not remove a worktree before its PR is merged and its agent is idle.

## Tests (PHP, MySQL/MariaDB only, no SQLite)
- Export before any `php artisan test`: `DB_HOST=127.0.0.1 DB_PORT=33306 DB_USERNAME=mida DB_PASSWORD=<test-db password, see memory lf-suite-collapse-is-db-env> DB_DATABASE=<your own db>`. Without them every DB Feature test fails with `[2002] Connection refused` while Unit stays green (looks like a state leak; it is not). One database per process.
- `--stop-on-error`, not `--stop-on-failure`. The full suite takes ~50-80 min: run it detached (`setsid nohup ... &`) to a log and poll in the foreground in calls of at most 10 min.
- A fresh worktree needs: `vendor/` as a real copy (`cp -a`, never a symlink: it silently tests main), `npm ci`, and `public/build/` built with `npm run build` (never `npx vite build`). ~198 failures saying `Vite manifest not found` mean a missing build, not a regression.
- Quote the chronic baseline as failures by name, not as pass counts.

## Environments
- Prod = Hetzner box (lfimovida.pt). Prod access only via Tailscale SSH with André's approval; hand prod commands to him as `!` commands. Never use the tag:server -> tag:prod path.
- DEV (lf.outsmartis.dev) is a prod dump: no real logins, never test a role as a real employee, stop and ask for a credential. DEV logs email, it does not send.
- Stagings (`lf-staging-*`) are per-PR Coolify apps: build one at a time, health-check on `/iniciar-sessao` (not `/login`); they have no Real Vida credentials.
- Coolify env vars reach the container without being in docker-compose.yml: measure with `printenv`. A dead Coolify token returns HTTP 200 `Unauthenticated`.

## Code rules
- All outgoing email goes through Admin -> Email Settings (`EmailNotificationSetting`); never a bare `Mail::send`/`Mail::raw`.
- Env defaults use the `EnvDefault::get` idiom; `APP_TIMEZONE=""` means Lisbon.
- Disks never throw on a failed delete: check the return value.
- dev has MyISAM tables (incl. `mida_*`): `cascadeOnDelete` is a no-op there.
- Mida follows what the platform offers a role, not route middleware.

## Working style (André)
- Bring only real problems (live leak, data loss, prod incident, a genuine decision). Ask once; if unanswered keep the default.
- Subagent reports <= 20 lines. One Chrome = one validator at a time.
