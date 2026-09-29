#!/usr/bin/env bash
# LF-100370 — corre e2e/seed/seed-staging-users.php no contentor da app de UMA
# staging (Coolify), identificada pelo uuid do recurso.
#
#   E2E_SEED_PASSWORD=… e2e/seed/seed-staging.sh <uuid-coolify-da-staging> [--dry-run]
#
# Sem E2E_SEED_PASSWORD no ambiente, usa E2E_WRITE_CONSULTANT_PASSWORD do .env.e2e
# (a mesma password das contas dev+N da staging). Recusa o DEV. Idempotente.
set -euo pipefail

UUID="${1:-}"
[[ -n "$UUID" ]] || { echo "uso: $0 <uuid-coolify-da-staging> [--dry-run]" >&2; exit 2; }
[[ "$UUID" != "bbo06wn4h3qix4r3qj5crp20" ]] || { echo "RECUSADO: esse uuid é o DEV" >&2; exit 2; }
DRY=0; [[ "${2:-}" == "--dry-run" ]] && DRY=1

HERE="$(cd "$(dirname "$0")" && pwd)"
if [[ -z "${E2E_SEED_PASSWORD:-}" && -f "$HERE/../../.env.e2e" ]]; then
  E2E_SEED_PASSWORD="$(sed -n 's/^E2E_WRITE_CONSULTANT_PASSWORD=//p' "$HERE/../../.env.e2e" | sed 's/^"\(.*\)"$/\1/')"
fi
[[ -n "${E2E_SEED_PASSWORD:-}" ]] || { echo "RECUSADO: E2E_SEED_PASSWORD em falta" >&2; exit 2; }

APP="$(docker ps --format '{{.Names}}' | /usr/bin/grep -E "^app-${UUID}-" | head -1)"
[[ -n "$APP" ]] || { echo "Contentor app-${UUID}-* não encontrado" >&2; exit 2; }

export E2E_SEED_PASSWORD
export E2E_SEED_ROLES="${E2E_SEED_ROLES:-}"
export E2E_SEED_DRY_RUN="$DRY"
# `-e NOME` sem valor: o docker lê-o do ambiente (a password não aparece no ps).
docker exec -i \
  -e E2E_SEED_PASSWORD -e E2E_SEED_ROLES -e E2E_SEED_DRY_RUN \
  -w /var/www/html "$APP" php < "$HERE/seed-staging-users.php"
