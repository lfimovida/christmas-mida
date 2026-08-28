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
