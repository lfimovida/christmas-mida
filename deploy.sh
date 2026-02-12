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

# Seed commission settings and role history (idempotent)
echo "🌱 Seeding commission settings..."
php artisan commission:seed-settings

echo "🌱 Seeding role history..."
php artisan commission:seed-role-history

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

echo "✅ Done! Site should be live at root domain."

