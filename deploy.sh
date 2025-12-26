#!/bin/bash

# Simple deployment script for shared hosting
# Run from: /public_html/app/

set -e  # Exit on error, but we'll handle composer errors gracefully

echo "🚀 Deploying..."

# Git pull
echo "📥 Pulling latest code..."
git pull origin main

# Update dependencies
if [ -f "composer.json" ]; then
    echo "📦 Updating Composer dependencies..."
    set +e  # Temporarily disable exit on error for composer
    composer install --no-dev --optimize-autoloader --quiet 2>/dev/null
    COMPOSER_EXIT=$?
    set -e  # Re-enable exit on error
    if [ $COMPOSER_EXIT -eq 0 ]; then
        echo "✅ Composer dependencies updated"
    else
        echo "⚠️  Composer install failed (proc_open disabled). Skipping..."
        echo "   Run 'composer install' manually if needed, or contact your host to enable proc_open."
    fi
fi

# Update and build frontend
if [ -f "package.json" ]; then
    echo "📦 Updating npm dependencies..."
    npm install --silent
    
    echo "🔨 Building frontend..."
    npm run build
fi

# Migrations
echo "🗄️  Running migrations..."
php artisan migrate --force

# Clear caches
echo "🧹 Clearing caches..."
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan cache:clear

# Sync public folder to root (one command!)
echo "📂 Syncing public folder..."
rsync -aq --delete \
    --exclude='.git' \
    --exclude='storage' \
    public/ ../

# Recreate storage symlink
echo "🔗 Creating storage symlink..."
php artisan storage:link

echo "✅ Done! Site should be live at root domain."

