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
chown -R www-data:www-data storage bootstrap/cache

# storage symlink (idempotent — Laravel handles already-exists gracefully).
php artisan storage:link 2>/dev/null || true

# Run migrations on every boot. The team's deploy.sh runs them too; this keeps
# Coolify rebuild parity with Bluehost's deploy.sh.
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

# Clear all caches so the live env from Coolify takes effect.
# Match the team's deploy.sh: clear only, never cache. route:cache in particular
# fails because two routes share the name admin.general-settings.update
# (Portuguese + English paths). Route resolution still works fine uncached.
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan cache:clear

# Hand control to apache.
exec "$@"
