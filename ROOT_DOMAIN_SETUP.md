# Root Domain Setup - Proper Laravel Deployment

## The Right Way: Change DocumentRoot in cPanel

Instead of moving files around or syncing, simply change where cPanel serves files from.

## Current Setup
- Laravel app: `/public_html/app/`
- Public folder: `/public_html/app/public/`
- DocumentRoot: `/public_html/` (serves from root)
- Accessible at: `https://lfimovida.pt/app/public/...`

## Solution: Change DocumentRoot

Change cPanel's DocumentRoot to point directly to the Laravel `public` folder.

### Steps in cPanel:

1. **Log into cPanel**

2. **Go to "Domains" → "Manage Domains"** (or "Subdomains" if using a subdomain)

3. **Find your domain** (`lfimovida.pt`) and click **"Edit"** or the pencil icon

4. **Change "Document Root":**
   - **Current:** `/public_html` or `/home/username/public_html`
   - **Change to:** `/home/username/public_html/app/public`
   - (Replace `username` with your actual cPanel username)

5. **Save the changes**

6. **Update `.env` file** in `/public_html/app/.env`:
   ```env
   APP_URL=https://lfimovida.pt
   BASE_PATH=/
   ```

7. **Clear Laravel caches:**
   ```bash
   cd /public_html/app
   php artisan config:clear
   php artisan route:clear
   php artisan view:clear
   php artisan cache:clear
   ```

8. **Recreate storage symlink:**
   ```bash
   cd /public_html/app
   php artisan storage:link
   ```

## Result

✅ **Site accessible at:** `https://lfimovida.pt` (root domain, no `/app/public/`)

✅ **Git workflow unchanged:** Still work in `/public_html/app/`

✅ **No file syncing needed:** Everything stays in place

✅ **Standard Laravel structure:** Follows Laravel best practices

## File Structure (Unchanged)

```
/home/username/
└── public_html/
    └── app/                    (Laravel app - where git is)
        ├── public/            (DocumentRoot points here)
        │   ├── index.php
        │   ├── .htaccess
        │   ├── build/
        │   └── storage -> ../storage/app/public
        ├── app/
        ├── bootstrap/
        ├── vendor/
        └── ...
```

## Deployment Workflow (Unchanged)

```bash
cd /public_html/app
git pull origin main
php artisan migrate
php artisan config:clear
php artisan cache:clear
```

**That's it!** No syncing, no moving files, no workarounds.

## Why This is Better

- ✅ **No workarounds** - Uses Laravel's intended structure
- ✅ **No file syncing** - Everything stays where it belongs
- ✅ **Git workflow unchanged** - Continue working in `/public_html/app/`
- ✅ **Standard deployment** - Follows Laravel best practices
- ✅ **Secure** - App files stay outside web root
- ✅ **Simple** - One configuration change in cPanel

## Troubleshooting

### If you can't find "Document Root" in cPanel:
- Look for "Subdomains" section instead
- Or check "Addon Domains" if using an addon domain
- Some hosts call it "Document Root" in domain settings

### If changes don't take effect:
- Wait a few minutes for DNS/propagation
- Clear browser cache
- Check `.htaccess` in `/public_html/app/public/` exists
- Verify DocumentRoot path is correct (use absolute path)

### If you get 500 errors:
- Check file permissions: `chmod -R 755 /public_html/app/storage`
- Check `.env` file exists and has correct `APP_URL`
- Check Laravel logs: `/public_html/app/storage/logs/laravel.log`

