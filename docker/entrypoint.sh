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
    storage/app/{public,private,temp,ocr-tmp} \
    bootstrap/cache
# OCR/FINE/CC page files (#691 F5): owner-only; the chown below gives it to www-data.
chmod 700 storage/app/ocr-tmp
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
    # LF-262: seed the "Formulário de Acompanhamento de 30 dias" question set.
    # NOTE: early-returns if ANY active PostTrainingQuestionSet already exists, so on
    # an env where the DA already created a form this is a no-op — it does NOT switch
    # the active set to the XD set. Replacing an existing set is a deliberate decision.
    php artisan db:seed --class=AcompanhamentoQuestionSetSeeder --force --no-interaction || true
    # Re-index the published manual into Mida's knowledge base (no-op if Mida off).
    php artisan mida:ingest-manual --no-interaction || true
    # LF-1469 — DEV only: link the shared test mailbox to every credit manager
    # (no-op unless PROCESS_EMAIL_DEV_AUTOLINK=true; refuses on production).
    php artisan process-email:dev-autolink --no-interaction || true
else
    echo "[entrypoint] RUN_MIGRATIONS=false — a migrar é o contentor da app; este arranca sem migrar."
    # Don't start work against a half-migrated schema: wait (bounded) until the
    # app container has finished.
    #
    # HOW WE READ `migrate:status` — parse the STATUS COLUMN, never the blob.
    # `migrate:status` prints one row per migration and the status word is the
    # LAST whitespace-separated field of the row ("... [7] Ran" / "... Pending").
    # So we COUNT ROWS whose final field is exactly `Ran` / exactly `Pending`.
    #
    # Substring matching on the whole output ([[ $out != *Pending* ]], or an
    # equivalent grep) is NOT safe, and this is not hypothetical: four live
    # migrations already carry the word in their NAME —
    #   2025_11_21_074522_add_pending_side_to_proposals_table
    #   2026_05_28_120000_rename_docs_submitted_stage_and_backfill_pending_validation
    #   2026_05_28_170000_backfill_pending_side_from_stage
    #   2026_06_15_130000_add_pending_side_manual_to_proposals
    # A blob test survives them ONLY because those names are lowercase and the
    # comparison is case-sensitive — a one-capital-letter margin that a future
    # migration name (or `shopt -s nocasematch`) silently removes, and the
    # scheduler would then wait out the whole window on every single boot. Same
    # trap on the other side: `insu-Ran-ce` / `Ranking` would fake the `Ran`
    # probe. A word-boundary regex (`\bPending\b`) narrows the hole but does not
    # close it — a migration named `..._Pending_...` still fools it. The column
    # is the only field that actually means "status", so read that.
    #
    # `--no-ansi` is required, not decorative: with colour on, the status word
    # arrives wrapped in escape codes and the last field is no longer `Ran`.
    # (migration_status_rows also strips escapes defensively, in case some future
    # caller forces ANSI back on.)
    #
    # No `cmd | grep -q` anywhere in here, on purpose: `grep -q` exits at the
    # first match, the writer dies of SIGPIPE (141), and `set -o pipefail`
    # (line 2) makes the pipeline report 141 — the condition would be FALSE
    # exactly when it matched. With 300+ migrations the output far exceeds the
    # pipe buffer, so that fired on every boot. awk in a command substitution
    # reads all of stdin and always exits 0; there is no pipeline to poison.
    migration_status_rows() {
        # $1 = status word to count. Reads $status_output from the caller.
        awk -v want="$1" -v esc="$(printf '\033')" '
            { line = $0; gsub(esc "\\[[0-9;]*[A-Za-z]", "", line); $0 = line }
            $NF == want { n++ }
            END { print n + 0 }
        ' <<<"$status_output"
    }

    echo "[entrypoint] à espera que as migrações terminem (máx. ${MIGRATION_WAIT_SECONDS}s)..."
    waited=0
    migrations_done=false
    while [ "$waited" -lt "$MIGRATION_WAIT_SECONDS" ]; do
        status_output="$(php artisan migrate:status --no-interaction --no-ansi 2>&1 || true)"
        ran_rows="$(migration_status_rows Ran)"
        pending_rows="$(migration_status_rows Pending)"
        # At least one Ran row AND zero Pending rows. The `Ran > 0` half matters
        # on a fresh database: before the app creates the `migrations` table,
        # `migrate:status` answers "Migration table not found." — zero rows of
        # either kind, which must NOT be read as "nothing pending, go ahead".
        if [ "$ran_rows" -gt 0 ] && [ "$pending_rows" -eq 0 ]; then
            migrations_done=true
            break
        fi
        sleep "$MIGRATION_WAIT_INTERVAL"
        waited=$((waited + MIGRATION_WAIT_INTERVAL))
    done
    if [ "$migrations_done" = true ]; then
        echo "[entrypoint] migrações concluídas (esperámos ${waited}s, ${ran_rows} migrações aplicadas) — a arrancar."
    else
        echo "[entrypoint] AVISO: as migrações continuam pendentes ao fim de ${MIGRATION_WAIT_SECONDS}s — a arrancar mesmo assim."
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

# LF-100550 — everything above needs root (chown, storage:link, migrations);
# the long-running process itself must NOT keep it. Apache is the exception:
# it has to start as root to bind :80 and drops its children to www-data on its
# own. Anything else this image runs — `php artisan schedule:work` in the
# scheduler service, a future `queue:work` — would otherwise run as root for
# the whole life of the container, and every file it writes on the private disk
# (0600 files / 0700 dirs) stays unreadable to apache until the NEXT boot's
# chown: «File must be readable» (500), or a silent 404 when the directory is
# root's too. setpriv (util-linux, always in the base image) exec()s in place —
# no extra process between tini and the scheduler, so signals still arrive.
# It keeps the environment, HOME included, and www-data cannot write /root
# (psysh/tinker died on /root/.config/psysh when tried); its passwd home
# /var/www belongs to root, so point HOME at /tmp instead.
# >>> drop-privileges
if [ "$(id -u)" = "0" ] && [ "${1:-}" != "apache2-foreground" ]; then
    export HOME=/tmp
    set -- setpriv --reuid=www-data --regid=www-data --init-groups -- "$@"
fi
# <<< drop-privileges

# Hand control to apache (or, as www-data, to the service's command).
exec "$@"
