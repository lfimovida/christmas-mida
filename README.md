## LF Seguros WEB
### Dependencies
**PHP version:** 8.2

**Node version:** 20.17.0

Project dependencies:
- `composer install`
- `npm install`

### DB setup
Fresh:
- `php artisan migrate`
- `php artisan db:seed`
- `npm install`

Rerun everything from scratch:
- `php artisan migrate:fresh --seed`

Additional testing DB data:
- Users: `php artisan db:seed --class=MockUsersSeeder`
- News: `php artisan db:seed --class=MockNewsSeeder`
- Policies: `php artisan db:seed --class=MockPoliciesSeeder`
- Fundings: `php artisan db:seed --class=MockFundingsSeeder`

### Run in test mode:
- `php artisan serve`
- `npm run dev`

### Deploy

**Local (Development):**
- Build the frontend: `npm run build` (for local testing)

**Server (Production):**

**Option 1 - Use deployment script (Recommended):**
```bash
cd /public_html/app
chmod +x deploy.sh  # First time only - make script executable
./deploy.sh
```
This automatically handles: git pull, dependencies, frontend build, migrations, cache clearing, and syncing public folder to root.

**Note:** Requires Node.js on server. If `node` command not found, contact your host or install Node.js.

**Option 2 - Manual deployment:**
```bash
cd /public_html/app
git pull origin main
composer install --no-dev --optimize-autoloader
npm install
npm run build
php artisan migrate --force
php artisan config:clear
php artisan cache:clear
php artisan route:clear
php artisan view:clear
# Sync public folder to root (required for root domain setup)
rsync -aq --delete --exclude='storage' public/ ../
php artisan storage:link
```


### After updating .env on cPanel (IMPORTANT!)
If you update the `.env` file and changes aren't being reflected, you need to clear Laravel caches:

**Via SSH/Terminal (recommended):**
```bash
cd /public_html/app
php artisan config:clear
php artisan cache:clear
php artisan route:clear
php artisan view:clear
```

**Via cPanel File Manager:**
1. Delete these files/folders if they exist:
   - `bootstrap/cache/config.php` (if exists)
   - `storage/framework/cache/data/*` (clear cache files)
   - `storage/framework/views/*` (clear compiled views)

**Note:** If `config.php` exists in `bootstrap/cache/`, Laravel will NOT read from `.env` - it will only use the cached config. Always clear config cache after updating `.env`.
