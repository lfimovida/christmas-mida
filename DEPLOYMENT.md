# Deploy: notas de configuração

## ⚠️ Antes de tudo: `QUEUE_CONNECTION=sync` (LF-100160)

Qualquer ambiente desta aplicação — produção, staging ou dev — **tem de arrancar
com `QUEUE_CONNECTION=sync`** enquanto não existir um worker de filas.

| | |
|---|---|
| **Valor obrigatório** | `QUEUE_CONNECTION=sync` |
| **Porquê** | Todas as notificações estendem `BaseNotification`, que `implements ShouldQueue`. Não há nenhum `queue:work` no `docker-compose.yml` (só `app`, `scheduler`, `db`), no `Dockerfile`, em `docker/` ou no `routes/console.php`. |
| **O que parte** | Com `database`/`redis`/`sqs`, **todos** os emails da plataforma param. Os jobs são escritos numa fila que ninguém consome: sem exceção, sem 500, sem log. Ninguém dá por isso. |
| **Como verificar** | `php artisan about` → secção "Filas (LF-100160)" |
| **Rede de segurança** | `App\Support\QueueWorkerGuard` regista um `error` (→ Sentry) no arranque se detetar um driver de filas sem worker declarado. Avisa, não bloqueia. |

Ao criar um ambiente novo, copiar o `.env.example` já traz o valor certo. O
`config/queue.php` também faz fallback para `sync` se a variável vier vazia — o
Coolify passa variáveis não definidas como `""`.

**Se for acrescentado um worker:** ver a secção "Deploy" do `README.md` — resumo:
acrescentar o serviço `queue:work` ao compose, mudar o driver, definir
`QUEUE_WORKER_RUNNING=true`, e mover a deteção de falhas de envio do PR #249 para
o evento `NotificationFailed` (hoje só funciona porque `sync` faz subir as
exceções inline).

O antigo guia do `deploy.sh` (alojamento partilhado cPanel) foi removido na LF-100657
(auditoria de segurança #10): o deploy é a imagem Docker via Coolify.
