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

### Dev setup from production DB
When recreating the dev environment using a production database export:

1. Import the production DB into local MySQL
2. Run pending migrations: `php artisan migrate`
3. Import carteira (wallet) data from Excel: `php artisan import:carteira {path-to-excel}`
4. Seed policy status history (retroactive): `php artisan policy:seed-status-history`
5. Seed commission settings if not present: `php artisan db:seed --class=CommissionSettingsSeeder`
6. Reset test user password if needed: `php artisan tinker --execute="User::where('id',1)->update(['password'=>password_hash('YourPassword',PASSWORD_BCRYPT)])"`
7. Run dev servers: `php artisan serve` + `npm run dev`

**Commission generation workflow:**
1. Upload 5 RVS Excel files (Recibos cobrados, Apólices com atraso, Apólices em cobrança, Apólices em anulação, Recibos anulados) at `/comissoes/gerar`
2. Select month/year and generate
3. Review at `/comissoes/comissoes-test` (CEO debug page)
4. Generate PDF via "Ver Detalhes → Gerar resumo → Visualizar"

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
1. Build the frontend: `npm run build`
2. Commit and push the build folder: `git add public/build && git commit -m "Build frontend" && git push origin main`

**Important:** After changing `vite.config.js`, you MUST rebuild and commit the new build folder.

**Base Path Configuration:**
- Ensure `BASE_PATH=/` is set in your `.env` file (or `BASE_PATH=` for root deployment)
- Vite automatically sets its base to `/build/` to match where assets are served from
- The Laravel `BASE_PATH` config is separate and used for the HTML `<base>` tag
- **Important:** After changing base path config, you MUST rebuild: `npm run build`
- If assets show 404 errors, rebuild and redeploy the `public/build` folder

**Server (Production):**

**Option 1 - Use deployment script (Recommended):**
```bash
cd /public_html/app
chmod +x deploy.sh  # First time only - make script executable
./deploy.sh
```
This automatically handles: git pull, migrations, cache clearing, and syncing public folder to root.

**Note:** Frontend must be built locally and committed before deploying.

**Option 2 - Manual deployment:**
```bash
cd /public_html/app
git pull origin main
php artisan migrate --force
php artisan config:clear
php artisan cache:clear
php artisan route:clear
php artisan view:clear
# Sync public folder to root (required for root domain setup)
cp -r public/* ../
cp public/.htaccess ../ 2>/dev/null || true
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
