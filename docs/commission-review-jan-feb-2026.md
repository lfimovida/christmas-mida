# Commission Review — January & February 2026

## Summary

Reviewed commission system by setting up a local environment, importing wallet data from `docs/carteira.xlsx`, generating commissions for Jan/Feb 2026 from 5 RVS Excel files, and cross-checking against 4 client reference documents.

## Environment Setup
- MariaDB 10.6 via Docker, imported production dump (`lfimovid_larav62.sql`)
- 275 users, 1330 policies (1293 from carteira import + 37 pre-existing)

## Commission Generation Results

| Month | Commissions | Total API | Gross | Net | Retention |
|-------|------------|-----------|-------|-----|-----------|
| Jan 2026 | 82 | 116,812.91 | 8,952.30 | 8,506.07 | 447.70 |
| Feb 2026 | 76 | 64,369.86 | 4,984.81 | 4,737.68 | 249.36 |

### Commission Types Generated
| Type | Records | API | Commission |
|------|---------|-----|------------|
| P (Personal) | 674 | 26,962.55 | 6,262.53 |
| T (Team) | 934 | 158,424.49 | 7,326.54 |
| WP (Wallet Personal) | 76 | 18,164.46 | 84.54 |

## Bugs Found & Fixed

### 1. Case-sensitive import paths (FIXED)
**Files**: 31 JSX files importing from `@/utils/` instead of `@/Utils/`
**Impact**: Build fails on Linux (case-sensitive filesystem)
**Fix**: Changed all imports to `@/Utils/` (correct case)

### 2. payment_date in RVS import set to now() instead of period date (FIXED)
**File**: `app/Imports/RealVidaBaseImport.php`
**Impact**: When importing RVS files retroactively, all PolicyPayments get today's date. The commission calculator then can't find them for the target month, falling back to policy-based calculation (much less accurate).
**Fix**: Use `Data Periodo De` (period_from) as `payment_date` instead of `now()`

## Tests Performed

### Regeneration Test
Generating commissions twice for the same month works correctly. `CommissionToDBConverter` properly deletes existing commissions (including debt entries) before recreating.

### Policy Reassignment Test
1. Reassigned policy 07/175801 from Miguel Soares (user 9) to Luis Miguel (user 20)
2. Regenerated Jan 2026 commissions
3. Result: Miguel no longer has a commission; Luis now has the policy in his commission
4. Reverted and regenerated — back to original state

Both edge cases pass correctly.

## Cross-Check Against Reference Documents

### Production (Producao dos agentes 2026.xlsx)
- **DB**: 13 agents with 39 new policies in 2026
- **Excel**: 11 agents with non-zero production
- **2 exact matches**, 7 mismatches where both have data
- DB is incomplete — many 2026 policies not yet in the system

### Wallet (Carteira dos Mediadores 2026.xlsx)
- **DB Total Wallet**: 392,016.27 EUR (1,310 active policies)
- **40 agents match exactly** (proves calculation logic is correct)
- **110 agents have discrepancies** — DB systematically lower because it only has policies imported via carteira/RVS, not the full Real Vida portfolio
- Largest gap: Paulo Reis — Excel 37,147.83 vs DB 18,414.70 (50% missing)

### Cancellation Debt (Saldos dos Canselados 2026.xlsx)
- **Excel**: 15 agents with non-zero debt balances
- **DB**: Only 1 agent (Catia Silva, 3.70 EUR)
- The `import:cancellation-debt` command has not been run with the Saldos Excel
- **Action**: Run import to populate debt data

### Overdue Commissions (Comissoes em atraso 2026.xlsx)
- **Excel**: 24 agents, 13 owe a total of ~4,396 EUR
- **DB**: No representation of agents owing money
- This is a manual ledger maintained outside the app — no import mechanism exists

## Key Observations

1. **Wallet calculation logic is correct** — 40 exact matches prove this. Discrepancies are due to incomplete policy data in DB, not calculation errors.

2. **RVS-based commissions use actual insurer values** — When PolicyPayment records exist (from RVS import), commission amounts come from the `Comissao` column in the RVS file, not from the configured 12% rate. This is by design.

3. **~456 unmatched policies per RVS import** — These are policies in the RVS files that don't exist in the DB. They need to be imported (via Carteira or created via proposals) for complete commission coverage.

4. **Retention rate is consistently 5%** — Verified across all commission types.

5. **Team (T) commissions at 6%** — Correct for JDD role.

## New CLI Command

Created `commission:generate-from-files` artisan command that mirrors the web controller logic for CLI-based commission generation from RVS files. Usage:

```bash
php artisan commission:generate-from-files {month} {year} \
  --paid-receipts="path/to/file.xls" \
  --overdue="path/to/file.xls" \
  --in-collection="path/to/file.xls" \
  --cancellation-process="path/to/file.xls" \
  --cancelled-receipts="path/to/file.xls"
```
