#!/bin/bash

# Simple deployment script for shared hosting
# Run from: /public_html/app/

set -e

echo "🚀 Deploying..."

# Git pull
echo "📥 Pulling latest code..."
git pull origin main

# Update dependencies
if [ -f "composer.json" ]; then
    echo "📦 Updating Composer dependencies..."
    composer install --no-dev --optimize-autoloader --quiet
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

