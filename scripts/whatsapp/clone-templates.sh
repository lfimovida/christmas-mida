#!/usr/bin/env bash
#
# Copies the eight credit-flow WhatsApp templates from one WhatsApp Business
# Account (WABA) to another, exactly as they are approved on the source.
#
# Templates belong to the WABA, not to the app or the portfolio, so a new WABA
# starts empty. The source of truth is the dev WABA: that is the wording the
# code was tested against end to end. See docs/features/whatsapp-meta-access.md.
#
# A token only reaches its own environment's WABA, so there are two steps, each
# run with its own token on the clipboard:
#
#   1) export (DEV token):
#        TOKEN=$(pbpaste) SRC_WABA=1739764823995739 scripts/whatsapp/clone-templates.sh export
#      → writes templates.json next to this script (no secrets in it)
#
#   2) import (PRODUCTION token), dry run first:
#        TOKEN=$(pbpaste) DST_WABA=1084225177676601 DRY_RUN=1 scripts/whatsapp/clone-templates.sh import
#        TOKEN=$(pbpaste) DST_WABA=1084225177676601 scripts/whatsapp/clone-templates.sh import
#
# templates.json is committed as exported on 25/09/2026, with
# rgpd_consent_request set back to UTILITY (Meta had reclassified it as
# MARKETING on the dev WABA). Re-importing a template that already exists
# returns an error for that one and moves on — harmless.
#
# Sample values (`example`) pointing at lf.outsmartis.dev are rewritten to
# lfimovida.pt: the sample stays attached to the approved template for good.
#
set -uo pipefail

API="${API:-v21.0}"
DRY_RUN="${DRY_RUN:-0}"
DIR="$(cd "$(dirname "$0")" && pwd)"
FILE="$DIR/templates.json"
# Same keys as config/services.php → whatsapp.templates.
NAMES="rgpd_consent_request rgpd_consent_reminder funding_documents_request funding_documents_reminder funding_documents_rejected funding_documents_approved funding_approved_client funding_deeded_client"

: "${TOKEN:?TOKEN is missing}"

case "${1:-}" in
export)
    : "${SRC_WABA:?SRC_WABA is missing}"
    curl -s "https://graph.facebook.com/${API}/${SRC_WABA}/message_templates?fields=name,language,category,parameter_format,components,status&limit=100&access_token=${TOKEN}" \
    | NAMES="$NAMES" FILE="$FILE" python3 -c '
import json, os, sys
raw = sys.stdin.read()
try:
    d = json.loads(raw)
except ValueError:
    print("UNEXPECTED RESPONSE:", raw[:300]); sys.exit(1)
if "error" in d:
    print("ERROR:", d["error"]["message"]); sys.exit(1)
wanted = os.environ["NAMES"].split()
out = []
for t in d.get("data", []):
    if t["name"] not in wanted:
        continue
    print("  %-9s %-9s %s" % (t.get("status"), t.get("category"), t["name"]))
    if t.get("status") != "APPROVED":
        continue
    out.append({k: t[k] for k in ("name", "language", "category", "parameter_format", "components") if k in t})
missing = sorted(set(wanted) - {t["name"] for t in out})
json.dump(out, open(os.environ["FILE"], "w"), ensure_ascii=False, indent=2)
print("\n%d approved templates exported to %s" % (len(out), os.environ["FILE"]))
if missing:
    print("MISSING or not approved on the source:", ", ".join(missing)); sys.exit(1)
'
    ;;
import)
    : "${DST_WABA:?DST_WABA is missing}"
    [ -f "$FILE" ] || { echo "$FILE not found — run export first"; exit 1; }
    python3 -c '
import json, sys
for t in json.load(open(sys.argv[1])):
    print(json.dumps(t, ensure_ascii=False).replace("lf.outsmartis.dev", "lfimovida.pt"))
' "$FILE" | while IFS= read -r payload; do
        name=$(printf '%s' "$payload" | python3 -c 'import json,sys; print(json.load(sys.stdin)["name"])')
        if [ "$DRY_RUN" = "1" ]; then
            echo "$payload"; echo; continue
        fi
        echo "→ $name"
        # The raw response is kept and printed when it is not JSON: on 25/09 one
        # call came back unreadable and the old version of this script crashed
        # without saying which template or what Meta answered.
        resp=$(curl -sS -X POST "https://graph.facebook.com/${API}/${DST_WABA}/message_templates" \
            -H "Authorization: Bearer ${TOKEN}" \
            -H "Content-Type: application/json" \
            -d "$payload" -w '\nHTTP %{http_code}' 2>&1 </dev/null)
        RESP="$resp" python3 -c '
import json, os
body, _, code = os.environ["RESP"].rpartition("\nHTTP ")
try:
    r = json.loads(body)
except ValueError:
    print("   UNEXPECTED RESPONSE (%s): %s" % (code, body[:300])); raise SystemExit
if "error" in r: print("   ERROR:", r["error"].get("error_user_msg") or r["error"]["message"])
else: print("   ok:", r.get("status"), r.get("category"), r.get("id"))'
    done
    [ "$DRY_RUN" = "1" ] && exit 0
    echo; echo "Templates on the destination WABA now:"
    curl -s "https://graph.facebook.com/${API}/${DST_WABA}/message_templates?fields=name,status,category&limit=50&access_token=${TOKEN}" \
    | python3 -c '
import json, sys
raw = sys.stdin.read()
try: d = json.loads(raw)
except ValueError: print("  UNEXPECTED RESPONSE:", raw[:300]); sys.exit(1)
if "error" in d: print("  ERROR:", d["error"]["message"]); sys.exit(1)
for t in d.get("data", []): print("  %10s  %-9s %s" % (t["status"], t["category"], t["name"]))'
    ;;
*)
    echo "Usage: $0 export|import  (see header)"; exit 1 ;;
esac
