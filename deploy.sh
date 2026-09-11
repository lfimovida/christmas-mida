#!/bin/bash

# Simple deployment script for shared hosting
# Run from: /public_html/app/
# Note: Build frontend locally and commit before deploying

set -e

echo "🚀 Deploying..."

# Git pull
echo "📥 Pulling latest code..."
git pull origin main

# Migrations
echo "🗄️  Running migrations..."
php artisan migrate --force

# Seed roles first — new roles (e.g. CreditTeamManager) must exist before any
# code path queries them. RolesSeeder uses findOrCreate, safe on every deploy.
echo "🌱 Seeding roles..."
php artisan db:seed --class=RolesSeeder --force

# Seed commission settings and role history (idempotent)
echo "🌱 Seeding commission settings..."
php artisan seed:commission-settings

echo "🌱 Seeding role history..."
php artisan seed:role-history

# Seed RGPD notification types and the funding-rgpd-rejected proposal status.
# Both seeders use updateOrCreate / firstOrCreate, so they are safe to run on
# every deploy and never overwrite admin customisations.
echo "🌱 Seeding email notification types..."
php artisan db:seed --class=EmailNotificationTypesSeeder --force

echo "🌱 Seeding proposal statuses..."
php artisan db:seed --class=ProposalStatusSeeder --force

# LF-262: seed the "Formulário de Acompanhamento de 30 dias" question set.
# NOTE: early-returns if ANY active PostTrainingQuestionSet already exists, so on
# an env where the DA already created a form this is a no-op — it does NOT switch
# the active set to the XD set. Replacing an existing set is a deliberate decision.
echo "🌱 Seeding acompanhamento question set..."
php artisan db:seed --class=AcompanhamentoQuestionSetSeeder --force

# Clear caches
echo "🧹 Clearing caches..."
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan cache:clear

# Sync public folder to root
echo "📂 Syncing public folder..."
# Copy all files and folders from public/ to root (overwrites existing)
cp -r public/* ../
# Copy hidden files (cp -r doesn't copy hidden files starting with .)
# Check if maintenance mode is active by looking for maintenance.html redirect in current .htaccess
MAINTENANCE_ACTIVE=false
if [ -f ../.htaccess ]; then
    if grep -q "MAINTENANCE MODE" ../.htaccess 2>/dev/null; then
        MAINTENANCE_ACTIVE=true
    fi
fi

if [ "$MAINTENANCE_ACTIVE" = true ]; then
    echo "⚠️  Maintenance mode is active - preserving current .htaccess"
    # Don't overwrite .htaccess if maintenance mode is active
else
    # Copy normal .htaccess if maintenance mode is not active
    cp public/.htaccess ../ 2>/dev/null || true
fi
# Copy maintenance mode files (these are hidden files, so copy explicitly)
cp public/maintenance.html ../ 2>/dev/null || true
cp public/maintenance.php ../ 2>/dev/null || true
cp public/.htaccess.normal ../ 2>/dev/null || true
cp public/.htaccess.maintenance ../ 2>/dev/null || true

# Recreate storage symlink
echo "🔗 Creating storage symlink..."
php artisan storage:link

# Ensure Laravel scheduler runs every minute. The marker keeps this idempotent
# across re-deploys; if crontab isn't reachable from the SSH user (some shared
# hosts only expose cron via cPanel), we print the line so it can be added
# manually.
echo "⏰ Ensuring cron entry for Laravel scheduler..."
SCHEDULE_MARKER="# lf-seguros laravel schedule"
SCHEDULE_LINE="* * * * * cd \"$(pwd)\" && php artisan schedule:run >> /dev/null 2>&1 $SCHEDULE_MARKER"
if command -v crontab >/dev/null 2>&1; then
    EXISTING="$(crontab -l 2>/dev/null || true)"
    if echo "$EXISTING" | grep -qF "$SCHEDULE_MARKER"; then
        echo "  cron entry already present"
    else
        printf '%s\n%s\n' "$EXISTING" "$SCHEDULE_LINE" | crontab -
        echo "  cron entry added"
    fi
else
    echo "  ⚠️  crontab not available on this host — add this line manually via cPanel cron jobs:"
    echo "  $SCHEDULE_LINE"
fi

echo "✅ Done! Site should be live at root domain."

