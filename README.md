## LF Seguros WEB

### Deploys — produção é SEMPRE manual

**Não existe (nem deve existir) deploy automático para produção.**

- **Produção** = `lfimovida.pt` → `5.75.188.23` (Hetzner, Coolify). Só se publica **manualmente**, com
  janela combinada. Regra em vigor desde o incidente de deploy automático.
- **Dev** = `lf.outsmartis.dev`, esse sim atualiza automaticamente a partir de `main`. É onde a equipa
  valida. **Atenção: o dev envia emails a sério** — não disparar envios de teste a partir de lá.
- **Stagings** por PR (`lf-staging-*.outsmartis.dev`) com `MAIL_MAILER=log`; destruir assim que o PR
  entrar ou fechar.

Existia um workflow (`.github/workflows/deploy-lf-novo.yml`) que publicava `main` em produção a cada
push. Foi **removido a 29/08/2026** (LF-1128): contradizia a regra acima e só nunca disparou por estar
avariado (322 execuções, todas `startup_failure`). Se algum dia se quiser automatizar, tem de ser com
`workflow_dispatch` + aprovação, nunca com `on: push`.

**Antes de qualquer deploy para produção**, correr os dry-runs das migrações que movem ficheiros e
confirmar que não há linhas a apontar para ficheiros inexistentes:

```bash
php artisan fines:move-to-private --dry-run
php artisan documents:move-to-private --dry-run
```

Qualquer linha "file missing on both disks" é **motivo de paragem** — significa que a base de dados e o
disco vêm de fotografias diferentes (ver LF-1120).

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

The user seeders (UsersSeeder, MockUsersSeeder, RealEstateUsersSeeder) refuse to run in production or against an APP_URL on lfimovida.pt. Their accounts use `SEED_USER_PASSWORD`, or a random password printed once on the console when it is not set.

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

### Funcionalidades experimentais (`EXPERIMENTAL_FEATURES`)

O que ainda é proposta nossa e não decisão da L&F (ex.: os painéis dos dashboards de gestão,
LF-1392/LF-1376) fica atrás de uma única flag por ambiente: `EXPERIMENTAL_FEATURES=true` na Coolify
de **dev** (`lf-seguros-test`), **ausente em produção** (= desligada; uma variável vazia conta também
como desligada, aceita-se `true`/`1`/`on`/`yes`). Mudar a variável na Coolify exige **redeploy**, não
basta restart. No backend pergunta-se
`App\Support\Features::experimental()`; no frontend `useFeatures()`
(`resources/js/Components/Hooks/useFeatures.jsx`) — nunca `env()` nem `config()` diretamente.
Esconder no frontend não chega: uma rota ou um dado novo atrás da flag recusa-se também no
servidor (`abort_unless(Features::experimental(), 404)`). Ver LF-100260.

### Deploy

#### ⚠️ `QUEUE_CONNECTION=sync` é obrigatório (LF-100160)

**Não mudar `QUEUE_CONNECTION` para `database`, `redis` ou `sqs` sem antes pôr um
worker de filas a correr.** Se o fizeres, a plataforma deixa de enviar emails —
todos — e não há erro, nem log, nem sinal nenhum de que algo se partiu.

Porquê: todas as notificações estendem `App\Notifications\BaseNotification`, que
`implements ShouldQueue`. Esta instalação **não tem worker**: o
`docker-compose.yml` levanta apenas `app`, `scheduler` e `db`, e não existe
`queue:work` no `Dockerfile`, em `docker/`, no `deploy.sh` nem no
`routes/console.php`. O driver `sync` executa o job "em fila" inline, no próprio
pedido — é só por isso que o email sai. Com um driver a sério, os jobs ficam
numa tabela (ou Redis/SQS) que nenhum processo consome.

Verificar o estado a qualquer momento:

```bash
php artisan about        # secção "Filas (LF-100160)"
```

**Se algum dia for acrescentado um worker:**

1. Acrescentar um serviço ao `docker-compose.yml` com
   `command: php artisan queue:work --tries=3` (mesma imagem e mesmas env vars
   que o `app`, incluindo as de mail) e `restart: unless-stopped`.
2. Só então mudar `QUEUE_CONNECTION` para o driver escolhido.
3. Definir `QUEUE_WORKER_RUNNING=true` — sem isto, o `App\Support\QueueWorkerGuard`
   escreve um log de nível `error` (que vai para o Sentry) no arranque.
4. Rever a deteção de falhas de envio do PR #249: só funciona porque, com `sync`,
   as exceções do envio sobem inline no pedido. Com um worker, essa deteção tem
   de passar a ouvir o evento `NotificationFailed`.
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
| `scheduler` | `"false"` | não migra; espera (até `MIGRATION_WAIT_SECONDS`, por omissão 300s, sondando de `MIGRATION_WAIT_INTERVAL` em `MIGRATION_WAIT_INTERVAL` segundos) que o `migrate:status` não tenha **nenhuma linha com estado `Pending`** e tenha **pelo menos uma `Ran`**, e só depois arranca o `schedule:work` |

- **A espera lê a COLUNA de estado, não o texto todo.** O `migrate:status --no-ansi` imprime uma linha
  por migração e o estado é o **último campo** da linha; o entrypoint conta linhas cujo último campo é
  exatamente `Ran` / exatamente `Pending`. Procurar a palavra `Pending` no output inteiro seria errado:
  há quatro migrações reais com `pending` no **nome** (`add_pending_side_to_proposals_table`,
  `rename_docs_submitted_stage_and_backfill_pending_validation`, `backfill_pending_side_from_stage`,
  `add_pending_side_manual_to_proposals`) e só não partem o teste porque estão em minúsculas. Uma
  migração futura chamada `..._Pending_...` faria o `scheduler` esperar a janela inteira **em todos os
  arranques**. Ao mexer nisto, mantém-se a leitura por coluna e o `--no-ansi` (com cor, o último campo
  deixa de ser `Ran`).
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

**MIDA visual releases (DEV rollout):** Set `MIDA_VISUAL_ASSETS_ENABLED=true` in DEV configuration. After deploying the code, run `php artisan config:clear`, `php artisan migrate --force`, then `php artisan mida:bootstrap-visual-release` from the application directory. The command imports the GLB files currently shipped in `public/mida/avatar/` into private versioned storage, creates the first active release and activation event, and is safe to repeat. It does not import releases or history from any local database. If the source files are missing or releases already exist in an inconsistent state, the command fails without creating a release. Do not run it against a local database containing manual test releases to prepare DEV.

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
