#!/bin/bash
set -euo pipefail

cd /var/www/html

# Wait for the DB sidecar to be reachable. mariadb:11 finishes its first-boot
# init in ~15s on a fresh volume; the app fails artisan migrate without this.
echo "[entrypoint] waiting for database at ${DB_HOST:-db}:${DB_PORT:-3306}..."
for i in $(seq 1 60); do
    if mysqladmin ping -h "${DB_HOST:-db}" -P "${DB_PORT:-3306}" \
            -u "${DB_USERNAME}" -p"${DB_PASSWORD}" --silent 2>/dev/null; then
        echo "[entrypoint] database reachable"
        break
    fi
    sleep 2
done

# Ensure runtime dirs exist on the named volume (Laravel auto-creates some,
# but framework/{sessions,views,cache} sometimes drift on volume re-init).
mkdir -p \
    storage/framework/{sessions,views,cache,testing} \
    storage/logs \
    storage/app/{public,private,temp} \
    bootstrap/cache
# Ownership is (re)applied AFTER the artisan block below, not here — see the
# comment above that chown. This one only fixes up what a previous deploy left
# behind, so artisan starts from a sane tree.
chown -R www-data:www-data storage bootstrap/cache

# storage symlink (idempotent — Laravel handles already-exists gracefully).
php artisan storage:link 2>/dev/null || true

# ---------------------------------------------------------------------------
# LF-100121 — EXACTLY ONE container may migrate.
#
# The `app` and `scheduler` services share this ENTRYPOINT and start at the same
# time, so both used to run `php artisan migrate` against the same database.
# Production paid for it: nine migrations ended up recorded TWICE in the
# `migrations` table (batches 76/76 and 78/79), including
# move_documents_to_private_disk, which actually executed twice. No files were
# lost (that migration checks existence + byte size before deleting), but the
# ledger is inconsistent and `migrate:rollback` is unreliable for those rows.
#
# Why not `php artisan migrate --isolated`? Its atomic lock lives in the cache
# store, and config/cache.php defaults CACHE_STORE to `database` — so the lock
# needs the `cache_locks` table, which is itself created by a migration.
# Chicken-and-egg on a fresh database. Hence this explicit env guard.
#
# RUN_MIGRATIONS defaults to TRUE when unset OR empty, so no environment can
# silently end up un-migrated; only a container that explicitly opts out skips.
# The empty case matters: Coolify passes a compose var that has no value through
# as an EMPTY STRING, never as "unset", so "" must mean "default", not "false".
# ---------------------------------------------------------------------------
# 300s, not 120s: on an EXISTING database there is nothing pending and the wait
# below exits on the first poll (~0s), but on a FRESH one the app has to run the
# whole history. Measured on this stack (304 migrations, mariadb:11 sidecar) the
# cold run takes ~105s — 120s left almost no headroom and did time out in
# testing. 300s covers it comfortably and is still bounded.
MIGRATION_WAIT_SECONDS="${MIGRATION_WAIT_SECONDS:-300}"
MIGRATION_WAIT_INTERVAL="${MIGRATION_WAIT_INTERVAL:-5}"

case "$(printf '%s' "${RUN_MIGRATIONS:-}" | tr '[:upper:]' '[:lower:]')" in
    false|0|no|off) SHOULD_MIGRATE=false ;;
    *)              SHOULD_MIGRATE=true ;;
esac

if [ "$SHOULD_MIGRATE" = true ]; then
    # Run migrations on every boot. The team's deploy.sh runs them too; this keeps
    # Coolify rebuild parity with Bluehost's deploy.sh.
    echo "[entrypoint] RUN_MIGRATIONS=${RUN_MIGRATIONS:-<vazio>} — este contentor é o que migra."
    echo "[entrypoint] running migrations..."
    php artisan migrate --force --no-interaction

    # Run the idempotent seeders deploy.sh runs (updateOrCreate / firstOrCreate
    # inside each, safe on every deploy — they only add NEW rows).
    echo "[entrypoint] running seeders..."
    php artisan seed:commission-settings --no-interaction || true
    php artisan seed:role-history --no-interaction || true
    php artisan db:seed --class=EmailNotificationTypesSeeder --force --no-interaction || true
    php artisan db:seed --class=ProposalStatusSeeder --force --no-interaction || true
    # User manual: create the per-feature stubs (firstOrCreate, keeps existing edits)
    # then fill in the authored bodies + screenshots and publish them.
    php artisan db:seed --class=ManualArticlesSeeder --force --no-interaction || true
    php artisan db:seed --class=ManualArticlesContentSeeder --force --no-interaction || true
    # Re-index the published manual into Mida's knowledge base (no-op if Mida off).
    php artisan mida:ingest-manual --no-interaction || true
else
    echo "[entrypoint] RUN_MIGRATIONS=false — a migrar é o contentor da app; este arranca sem migrar."
    # Don't start work against a half-migrated schema: wait (bounded) until the
    # app container has finished. "Ran" must be present AND "Pending" absent — a
    # missing migrations table produces neither, so we keep waiting instead of
    # mistaking "table not found" for "nothing pending".
    #
    # The match uses bash's own [[ == ]] on purpose. `printf ... | grep -q` looks
    # equivalent but is NOT safe here: `grep -q` exits as soon as it matches,
    # printf then dies of SIGPIPE (141), and `set -o pipefail` (line 2) makes the
    # whole pipeline report 141 — so the condition would be FALSE exactly when it
    # matched. `migrate:status` prints one line per migration (300+ here), far
    # more than a pipe buffer holds, so this fired every time.
    echo "[entrypoint] à espera que as migrações terminem (máx. ${MIGRATION_WAIT_SECONDS}s)..."
    waited=0
    while [ "$waited" -lt "$MIGRATION_WAIT_SECONDS" ]; do
        status_output="$(php artisan migrate:status --no-interaction 2>&1 || true)"
        if [[ "$status_output" == *Ran* && "$status_output" != *Pending* ]]; then
            break
        fi
        sleep "$MIGRATION_WAIT_INTERVAL"
        waited=$((waited + MIGRATION_WAIT_INTERVAL))
    done
    if [ "$waited" -ge "$MIGRATION_WAIT_SECONDS" ]; then
        echo "[entrypoint] AVISO: as migrações continuam pendentes ao fim de ${MIGRATION_WAIT_SECONDS}s — a arrancar mesmo assim."
    else
        echo "[entrypoint] migrações concluídas (esperámos ${waited}s) — a arrancar."
    fi
fi

# Clear all caches so the live env from Coolify takes effect.
# Match the team's deploy.sh: clear only, never cache. route:cache in particular
# fails because two routes share the name admin.general-settings.update
# (Portuguese + English paths). Route resolution still works fine uncached.
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan cache:clear

# Re-apply ownership LAST, because everything above runs as root while apache
# serves as www-data. Any file artisan created on the way here is root-owned,
# and the private disk is visibility=private (0600 files / 0700 dirs), so
# www-data cannot even read it back. That silently breaks migrations that MOVE
# files rather than just touching the schema — documents:move-to-private
# (LF-100089) and fines:move-to-private (LF-100074) both relocate client
# documents onto the private disk, and a root-owned result means every one of
# them 404s after the deploy while the migration itself reports success.
chown -R www-data:www-data storage bootstrap/cache

# Hand control to apache.
exec "$@"
