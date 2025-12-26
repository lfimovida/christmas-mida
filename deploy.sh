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

# Database seeding
echo "🌱 Seeding database..."
php artisan db:seed --force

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
# Copy hidden files like .htaccess
cp public/.htaccess ../ 2>/dev/null || true

# Recreate storage symlink
echo "🔗 Creating storage symlink..."
php artisan storage:link

echo "✅ Done! Site should be live at root domain."

