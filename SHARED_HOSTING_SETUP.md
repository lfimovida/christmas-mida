# Shared Hosting Setup - Root Domain

## The Problem
- cPanel doesn't allow changing DocumentRoot for main domain
- DocumentRoot is locked to `/public_html/`
- Laravel app is at `/public_html/app/`
- Need site accessible at root: `https://lfimovida.pt`

## Solution: Move Public Folder to Root

This is the **standard approach** for shared hosting. It's not a workaround - it's how Laravel is commonly deployed when you can't change DocumentRoot.

## One-Time Setup

### Step 1: Move Public Folder Contents
In cPanel File Manager:
1. Go to `/public_html/app/public/`
2. Select ALL files/folders:
   - `index.php` (already updated)
   - `.htaccess`
   - `build/`
   - `fonts/`
   - `img/`
   - `videos/`
   - `favicon.ico`
   - `logo.ico`
   - `robots.txt`
3. **Move** them to `/public_html/ (root)

**Note:** Don't move the `storage` symlink yet - we'll recreate it.

### Step 2: Update .env
Edit `/public_html/app/.env`:
```env
APP_URL=https://lfimovida.pt
BASE_PATH=/
```

### Step 3: Clear Caches & Create Symlink
```bash
cd /public_html/app
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan cache:clear
php artisan storage:link
```

### Step 4: Upload Deployment Script
1. Upload `deploy.sh` to `/public_html/app/`
2. Make it executable:
   ```bash
   chmod +x /public_html/app/deploy.sh
   ```

## Deployment Workflow (After Setup)

**Just run one command:**
```bash
cd /public_html/app
./deploy.sh
```

That's it! The script handles:
- Git pull
- Dependencies
- Migrations
- Cache clearing
- **Syncing public folder to root** (automatic!)
- Storage symlink

## File Structure

```
/public_html/                    (DocumentRoot - web accessible)
├── index.php                    (points to /app/)
├── .htaccess
├── build/                       (synced from app/public/)
├── fonts/                       (synced from app/public/)
├── img/                         (synced from app/public/)
├── storage -> app/storage/app/public (symlink)
└── app/                         (Laravel app - git repository)
    ├── public/                  (source - gets synced to root)
    ├── app/
    ├── bootstrap/
    ├── vendor/
    └── ...
```

## Why This Works

- ✅ **Standard for shared hosting** - This is how many Laravel apps are deployed
- ✅ **Secure** - App files stay in `/app/`, only public files in root
- ✅ **Simple deployment** - One script handles everything
- ✅ **Git workflow unchanged** - Still work in `/public_html/app/`
- ✅ **Automatic syncing** - Script handles it, you don't think about it

## Manual Deployment (If You Prefer)

If you don't want to use the script:

```bash
cd /public_html/app
git pull origin main
php artisan migrate --force
php artisan config:clear
php artisan cache:clear
# Sync public folder
rsync -aq --delete --exclude='storage' public/ ../
php artisan storage:link
```

## Troubleshooting

### Assets not updating?
```bash
cd /public_html/app
rsync -aq --delete public/ ../
```

### Storage symlink broken?
```bash
cd /public_html/app
rm ../storage
php artisan storage:link
```

### 500 errors?
- Check permissions: `chmod -R 755 /public_html/app/storage`
- Check `.env` has correct `APP_URL=https://lfimovida.pt`
- Check Laravel logs: `/public_html/app/storage/logs/laravel.log`


