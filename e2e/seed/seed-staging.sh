#!/usr/bin/env bash
# LF-100370 — corre e2e/seed/seed-staging-users.php no contentor da app de UMA
# staging (Coolify), identificada pelo uuid do recurso.
#
#   E2E_SEED_PASSWORD=… e2e/seed/seed-staging.sh <uuid-coolify-da-staging> [--dry-run]
#
# Sem E2E_SEED_PASSWORD no ambiente, usa E2E_WRITE_CONSULTANT_PASSWORD do .env.e2e
# (a mesma password das contas dev+N da staging). Recusa o DEV (por uuid, antigo
# e novo, e pelo APP_URL do contentor; se o APP_URL não se lê, recusa). Idempotente.
#
# LF-100841: depois dos utilizadores, garante o teste de avaliação da spec
# write/academia/quiz-envio-duplo (seed-staging-quiz.php) para o formando
# E2E_SEED_QUIZ_TRAINEE_EMAIL; sem ela, usa E2E_WRITE_TRAINEE_EMAIL do .env.e2e;
# sem nenhuma das duas, salta esse passo.
set -euo pipefail

UUID="${1:-}"
[[ -n "$UUID" ]] || { echo "uso: $0 <uuid-coolify-da-staging> [--dry-run]" >&2; exit 2; }
# O DEV mudou de Coolify a 26/10 (uuid novo): a lista tem os dois. Mas o uuid
# fica velho de cada vez que o DEV muda, por isso o domínio (abaixo) é a guarda real.
DEV_UUIDS=(bbo06wn4h3qix4r3qj5crp20 r9n59otj4oqyb8zhosmunqpb)
DEV_HOST="lf.outsmartis.dev"
for d in "${DEV_UUIDS[@]}"; do
  [[ "$UUID" != "$d" ]] || { echo "RECUSADO: esse uuid é o DEV" >&2; exit 2; }
done
DRY=0; [[ "${2:-}" == "--dry-run" ]] && DRY=1

HERE="$(cd "$(dirname "$0")" && pwd)"
if [[ -z "${E2E_SEED_PASSWORD:-}" && -f "$HERE/../../.env.e2e" ]]; then
  E2E_SEED_PASSWORD="$(sed -n 's/^E2E_WRITE_CONSULTANT_PASSWORD=//p' "$HERE/../../.env.e2e" | sed 's/^"\(.*\)"$/\1/')"
fi
[[ -n "${E2E_SEED_PASSWORD:-}" ]] || { echo "RECUSADO: E2E_SEED_PASSWORD em falta" >&2; exit 2; }

APP="$(docker ps --format '{{.Names}}' | /usr/bin/grep -E "^app-${UUID}-" | head -1)"
[[ -n "$APP" ]] || { echo "Contentor app-${UUID}-* não encontrado" >&2; exit 2; }

# Guarda pelo domínio: lê SÓ o APP_URL do contentor (nunca o env inteiro).
# Falha fechada: sem APP_URL legível, recusa.
APP_URL_C="$(docker exec "$APP" printenv APP_URL 2>/dev/null)" || APP_URL_C=""
APP_URL_C="${APP_URL_C//[$'\r\n ']/}"
[[ -n "$APP_URL_C" ]] || { echo "RECUSADO: não consegui ler o APP_URL do contentor ${APP}" >&2; exit 2; }
APP_HOST="$(printf '%s' "$APP_URL_C" | sed -E 's#^[a-zA-Z][a-zA-Z0-9+.-]*://##; s#[/:?].*$##' | tr 'A-Z' 'a-z')"
if [[ "$APP_HOST" == "$DEV_HOST" || "${APP_URL_C,,}" == *"$DEV_HOST"* ]]; then
  echo "RECUSADO: o APP_URL do contentor (${APP_HOST}) é o DEV" >&2; exit 2
fi

export E2E_SEED_PASSWORD
export E2E_SEED_ROLES="${E2E_SEED_ROLES:-}"
export E2E_SEED_DRY_RUN="$DRY"
# `-e NOME` sem valor: o docker lê-o do ambiente (a password não aparece no ps).
docker exec -i \
  -e E2E_SEED_PASSWORD -e E2E_SEED_ROLES -e E2E_SEED_DRY_RUN \
  -w /var/www/html "$APP" php < "$HERE/seed-staging-users.php"

# LF-100898 (parte B): depois dos utilizadores, os registos sintéticos por trás
# das páginas de detalhe (imobiliário, ticket, notícia, manual, reunião e fonte
# da Mida, agendamento e tentativa da academia, RGPD de crédito e de imobiliário)
# que a spec write/detalhes/detalhes-corrigidos.spec.ts abre. O seed repõe-nos e
# dá tokens RGPD NOVOS a cada corrida; imprime ids e tokens na última linha e
# guardam-se em e2e/.auth/detail-pages.json — E2E_DETAIL_PAGES_FILE aponta para lá.
# As contas do Formando e do Formador são as de escrita do .env.e2e (se houver),
# senão e2e+trainee@ / e2e+trainer@; os processos de crédito e de imobiliário
# ficam com a Gestora e o Consultor Imobiliário de escrita do .env.e2e, senão
# e2e+creditmanager@ / e2e+realestateagent@. O seed recusa se faltarem.
DETAILS_FILE="$HERE/../.auth/detail-pages.json"
mkdir -p "$(dirname "$DETAILS_FILE")"
env_e2e() { [[ -f "$HERE/../../.env.e2e" ]] && sed -n "s/^$1=//p" "$HERE/../../.env.e2e" | head -1 | sed 's/^"\(.*\)"$/\1/' || true; }
E2E_DETAIL_TRAINEE_EMAIL="${E2E_DETAIL_TRAINEE_EMAIL:-$(env_e2e E2E_WRITE_TRAINEE_EMAIL)}"
E2E_DETAIL_TRAINER_EMAIL="${E2E_DETAIL_TRAINER_EMAIL:-$(env_e2e E2E_WRITE_TRAINER_EMAIL)}"
export E2E_DETAIL_TRAINEE_EMAIL E2E_DETAIL_TRAINER_EMAIL
E2E_DETAIL_CREDIT_MANAGER_EMAIL="${E2E_DETAIL_CREDIT_MANAGER_EMAIL:-$(env_e2e E2E_WRITE_CREDIT_MANAGER_EMAIL)}"
E2E_DETAIL_AGENT_EMAIL="${E2E_DETAIL_AGENT_EMAIL:-$(env_e2e E2E_WRITE_REAL_ESTATE_AGENT_EMAIL)}"
export E2E_DETAIL_CREDIT_MANAGER_EMAIL E2E_DETAIL_AGENT_EMAIL
DETAILS_OUT="$(docker exec -i \
  -e E2E_SEED_DRY_RUN -e E2E_DETAIL_TRAINEE_EMAIL -e E2E_DETAIL_TRAINER_EMAIL \
  -e E2E_DETAIL_CREDIT_MANAGER_EMAIL -e E2E_DETAIL_AGENT_EMAIL \
  -w /var/www/html "$APP" php < "$HERE/seed-staging-detail-pages.php")"
printf '%s\n' "$DETAILS_OUT" | /usr/bin/grep -v '^E2E_DETAIL_PAGES_JSON=' || true
if [[ "$DRY" != 1 ]]; then
  printf '%s\n' "$DETAILS_OUT" | sed -n 's/^E2E_DETAIL_PAGES_JSON=//p' > "$DETAILS_FILE"
  [[ -s "$DETAILS_FILE" ]] || { echo "RECUSADO: o seed das páginas de detalhe não devolveu ids" >&2; exit 2; }
  echo "[seed-e2e-detalhes] ids e tokens em $DETAILS_FILE — E2E_DETAIL_PAGES_FILE=$DETAILS_FILE"
fi

# LF-100873: depois dos utilizadores, os processos sintéticos por trás dos links
# públicos do cliente (docs, escolha do banco, CPCV) que a spec
# write/publico/links-cliente.spec.ts abre. O seed repõe-nos no estado inicial
# (a spec consome dois) e imprime os tokens na última linha; guardam-se em
# e2e/.auth/client-links.json — E2E_CLIENT_LINKS_FILE aponta para lá.
LINKS_FILE="$HERE/../.auth/client-links.json"
mkdir -p "$(dirname "$LINKS_FILE")"
SEED_OUT="$(docker exec -i \
  -e E2E_SEED_DRY_RUN \
  -w /var/www/html "$APP" php < "$HERE/seed-staging-client-links.php")"
printf '%s\n' "$SEED_OUT" | /usr/bin/grep -v '^E2E_CLIENT_LINKS_JSON=' || true
if [[ "$DRY" != 1 ]]; then
  printf '%s\n' "$SEED_OUT" | sed -n 's/^E2E_CLIENT_LINKS_JSON=//p' > "$LINKS_FILE"
  [[ -s "$LINKS_FILE" ]] || { echo "RECUSADO: o seed dos links não devolveu tokens" >&2; exit 2; }
  echo "[seed-e2e-links] tokens em $LINKS_FILE — E2E_CLIENT_LINKS_FILE=$LINKS_FILE"
fi

if [[ -z "${E2E_SEED_QUIZ_TRAINEE_EMAIL:-}" && -f "$HERE/../../.env.e2e" ]]; then
  E2E_SEED_QUIZ_TRAINEE_EMAIL="$(sed -n 's/^E2E_WRITE_TRAINEE_EMAIL=//p' "$HERE/../../.env.e2e" | sed 's/^"\(.*\)"$/\1/')"
fi
if [[ -n "${E2E_SEED_QUIZ_TRAINEE_EMAIL:-}" ]]; then
  export E2E_SEED_QUIZ_TRAINEE_EMAIL
  docker exec -i \
    -e E2E_SEED_QUIZ_TRAINEE_EMAIL -e E2E_SEED_DRY_RUN \
    -w /var/www/html "$APP" php < "$HERE/seed-staging-quiz.php"
else
  echo "[seed-e2e-quiz] sem E2E_SEED_QUIZ_TRAINEE_EMAIL nem E2E_WRITE_TRAINEE_EMAIL: teste de avaliação não semeado"
fi

# LF-100913: depois dos utilizadores, a turma, o teste, o rascunho e a sessão de
# OUTRO formador (sintético) que a spec regression/academia/academy-scope.spec.ts
# abre com o Formador do lado só-leitura (403) e com o Diretor da Academia (200).
# O formador do lado só-leitura é o E2E_TRAINER_EMAIL do .env.e2e (o seed recusa
# sem ele). Ids em e2e/.auth/academy-scope.json — E2E_ACADEMY_SCOPE_FILE aponta para lá.
SCOPE_FILE="$HERE/../.auth/academy-scope.json"
mkdir -p "$(dirname "$SCOPE_FILE")"
scope_env() { [[ -f "$HERE/../../.env.e2e" ]] && sed -n "s/^$1=//p" "$HERE/../../.env.e2e" | head -1 | sed 's/^"\(.*\)"$/\1/' || true; }
E2E_SCOPE_TRAINER_EMAIL="${E2E_SCOPE_TRAINER_EMAIL:-$(scope_env E2E_TRAINER_EMAIL)}"
export E2E_SCOPE_TRAINER_EMAIL
SCOPE_OUT="$(docker exec -i \
  -e E2E_SEED_DRY_RUN -e E2E_SCOPE_TRAINER_EMAIL \
  -w /var/www/html "$APP" php < "$HERE/seed-staging-academy-scope.php")"
printf '%s\n' "$SCOPE_OUT" | /usr/bin/grep -v '^E2E_ACADEMY_SCOPE_JSON=' || true
if [[ "$DRY" != 1 ]]; then
  printf '%s\n' "$SCOPE_OUT" | sed -n 's/^E2E_ACADEMY_SCOPE_JSON=//p' > "$SCOPE_FILE"
  [[ -s "$SCOPE_FILE" ]] || { echo "RECUSADO: o seed do âmbito da Academia não devolveu ids" >&2; exit 2; }
  echo "[seed-e2e-academia-ambito] ids em $SCOPE_FILE — E2E_ACADEMY_SCOPE_FILE=$SCOPE_FILE"
fi

# LF-100936: os registos sintéticos da spec write/comissoes (o painel de
# comissões só liga os processos que o coordenador abre, #1281): um extrato com
# duas linhas (E2E-COMLINK-DENTRO na estrutura do Coordenador, E2E-COMLINK-FORA
# fora dela). Idempotente; os ids vão para e2e/.auth/commission-links.json
# (E2E_COMMISSION_LINKS_FILE aponta para lá). Precisa da conta e2e+coordinator@.
# NÃO fatal: sem ela o seed recusa, a spec fica SALTADA e o resto continua.
CL_FILE="$HERE/../.auth/commission-links.json"
mkdir -p "$(dirname "$CL_FILE")"
if CL_OUT="$(docker exec -i -e E2E_SEED_DRY_RUN -w /var/www/html "$APP" php < "$HERE/seed-staging-commission-links.php")"; then
  printf '%s\n' "$CL_OUT" | /usr/bin/grep -v '^E2E_COMMISSION_LINKS_JSON=' || true
  if [[ "$DRY" != 1 ]]; then
    printf '%s\n' "$CL_OUT" | sed -n 's/^E2E_COMMISSION_LINKS_JSON=//p' > "$CL_FILE"
    if [[ -s "$CL_FILE" ]]; then
      echo "[seed-e2e-commission-links] ids em $CL_FILE — E2E_COMMISSION_LINKS_FILE=$CL_FILE"
    else
      rm -f "$CL_FILE"; echo "AVISO: o seed commission-links não devolveu ids; a spec write/comissoes fica saltada" >&2
    fi
  fi
else
  rm -f "$CL_FILE"; echo "AVISO: seed commission-links recusado (falta a conta e2e+coordinator@?); a spec write/comissoes fica saltada" >&2
fi
