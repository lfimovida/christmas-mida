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

**Coolify / Docker — quem corre as migrações (LF-100121)**

No stack de contentores (`docker-compose.yml`) os serviços `app` e `scheduler` são construídos a partir
da MESMA imagem e partilham o mesmo `docker/entrypoint.sh`; o `scheduler` só troca o `command`. Como
arrancam ao mesmo tempo, ambos corriam `php artisan migrate` contra a mesma base de dados — e a corrida
deixou, em produção, nove migrações registadas **duas vezes** na tabela `migrations` (lotes 76/76 e
78/79), incluindo `move_documents_to_private_disk`, que chegou a executar duas vezes.

**Regra: exatamente UM contentor migra.** Isso é decidido pela variável `RUN_MIGRATIONS`:

| Serviço | `RUN_MIGRATIONS` | Comportamento no arranque |
| --- | --- | --- |
| `app` | `"true"` | corre `migrate --force` e os seeders idempotentes |
| `scheduler` | `"false"` | não migra; espera (até `MIGRATION_WAIT_SECONDS`, por omissão 300s, sondando de `MIGRATION_WAIT_INTERVAL` em `MIGRATION_WAIT_INTERVAL` segundos) que `migrate:status` deixe de acusar `Pending`, e depois arranca o `schedule:work` |

- **Por omissão migra.** Variável não definida **ou vazia** ⇒ `true`. Isto é deliberado: nenhum ambiente
  pode ficar silenciosamente por migrar, e o Coolify passa uma variável de compose sem valor como
  **string vazia**, nunca como "não definida". Só `false`, `0`, `no` ou `off` (maiúsculas/minúsculas
  indiferentes) desligam.
- Se o tempo de espera do `scheduler` esgotar, ele arranca à mesma com um `AVISO` no log — um contentor
  nunca fica pendurado à espera.
- Não se usa `php artisan migrate --isolated`: o lock atómico vive na cache store e o
  `config/cache.php` tem `CACHE_STORE` a apontar para `database` por omissão, logo o lock precisa da
  tabela `cache_locks`… que é criada por uma migração. Numa base de dados nova é o ovo e a galinha.

Ao acrescentar um novo serviço que reutilize esta imagem (worker de filas, tarefa pontual, etc.),
**tem de levar `RUN_MIGRATIONS: "false"` explicitamente**.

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
