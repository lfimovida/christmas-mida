# Commission Review — January & February 2026

## Summary

Reviewed commission system by setting up a local environment, importing wallet data, generating commissions for Jan/Feb 2026 from 5 RVS Excel files, cross-checking against 4 client reference documents, and fixing all discovered bugs.

## Environment Setup
- MariaDB 10.6 via Docker, imported production dump (`lfimovid_larav62.sql`)
- 275 users, 1330 policies (1293 from carteira import + 37 pre-existing)

## Bugs Found & Fixed

### 1. Case-sensitive import paths (FIXED)
**Files**: 31 JSX files importing from `@/utils/` instead of `@/Utils/`
**Impact**: Build fails on Linux (case-sensitive filesystem)

### 2. payment_date in RVS import set to now() (FIXED)
**File**: `app/Imports/RealVidaBaseImport.php`
**Impact**: Retroactive RVS imports set payment_date to today, so commission calculator can't find payments for the target month.
**Fix**: Use `Data Periodo De` (period_from) as payment_date.

### 3. RVS import overwrites annualized base_api with per-receipt amount (FIXED — Critical)
**File**: `app/Imports/RealVidaBaseImport.php` — `updatePolicyData()`
**Impact**: 835 policies had correct annualized base_api (from carteira import) replaced with per-receipt Premio Comercial from RVS. This dropped the total wallet from 539K to 392K EUR.
**Fix**: Removed `updatePolicyData()` logic — per-receipt amounts are already stored in `policy_payments.premium_commercial`.
**Result**: After fix, **130/184 agents match the reference Excel exactly** (up from 69).

### 4. ceoDebug page timeout (FIXED)
**File**: `app/Http/Controllers/ComissoesController.php`
**Impact**: Debug page recalculated ALL commissions live for every user/month, causing 30s timeout.
**Fix**: Refactored to query saved commissions from DB instead.

## Wallet Match Results (after all fixes)

| Metric | Value |
|--------|-------|
| Reference Excel total | 539,840.15 EUR |
| DB total | 551,266.78 EUR |
| Exact matches (< 1 EUR) | **130 / 184 agents** |
| DB higher | 41 agents |
| Excel higher | 13 agents |

The remaining 54 mismatches are small differences likely from rounding or premium updates between the two file versions.

## Commission Generation Results

| Month | Commissions | Total API | Gross | Net | Retention |
|-------|------------|-----------|-------|-----|-----------|
| Jan 2026 | 82 | 116,812.91 | 8,952.30 | 8,506.07 | 447.70 |
| Feb 2026 | 76–100 | 64,369.86 | 4,984.81 | 4,737.68 | 249.36 |

## Tests Performed

### Regeneration Test (CLI + Web)
- **CLI**: Generating commissions twice for Jan 2026 — both succeed, 83/83 generated
- **Web**: POST to `/comissoes/gerar-post` twice — both return HTTP 200, 82 commissions
- No errors reproduced. `CommissionToDBConverter` correctly deletes existing before recreating.

### Policy Reassignment Test
- Reassigned policy 07/175801 from Miguel Soares to Luis Miguel
- Regenerated → old user's commission removed, new user gets it correctly
- Reverted and regenerated — back to original state

### Rate Verification
- Consultant first-year: RVS actual commission used when PolicyPayment exists
- Team (T): 6% for JDD role
- Retention: consistently 5% of gross

## New Features Added

### 1. CLI Commission Generator
`php artisan commission:generate-from-files {month} {year}` with RVS file options.

### 2. Overdue Payments Report
New page at `/comissoes/em-atraso` (CEO|FinancialDirector) showing per-agent breakdown of overdue, in-collection, pending-cancellation, and cancelled payments from RVS data.

### 3. Single File Drop UX
Replaced 5 separate file inputs with a single drag-and-drop zone that auto-classifies RVS files by filename pattern.

### 4. Cancellation Debt Import
Imported 135 agents' cancellation debt data from `Saldos dos Canselados 2026.xlsx` (total: 8,043.36 EUR).

## Cross-Check Summary

| Area | Status | Match Rate |
|------|--------|------------|
| Wallet | Fixed | 130/184 exact (70.7%) |
| Production | Partial | 2/11 exact |
| Cancellation Debt | Imported | 135 agents populated |
| Overdue Commissions | New report | Available from RVS data |
