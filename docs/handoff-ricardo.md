# Handoff Document — LF Seguros Commission System
**From:** André Conde | **To:** Ricardo Correia | **Date:** 2026-03-27

---

## Project Overview

LF Seguros is an insurance brokerage platform (Laravel 11 + Vue.js/React via Inertia.js). The main work area is the **commission calculation system** — generating monthly commission receipts (PDFs) for insurance agents based on their policy production, wallet, and funding activity.

**Stack:** Laravel 11, PHP 8.4, MySQL, Inertia.js, React (JSX), Vite, Tailwind CSS

---

## Current State

Branch `feat/meeting-feedback-march26` has 21 commits with bug fixes and new features. NOT yet merged to main or deployed.

### Key Files
| Area | Files |
|------|-------|
| Commission calculators | `app/Services/Commissions/ConsultantCommission.php`, `TeamDirectorCommission.php`, `BaseCommissionCalculator.php` |
| Commission generator | `app/Services/Commissions/CommissionGenerator.php` |
| Commission DB saver | `app/Services/Commissions/CommissionToDBConverter.php` |
| Commission config | `config/commissions.php` (fallback), `commission_settings` DB table (primary) |
| PDF generator | `resources/js/Components/Comissoes/pdfGenerator.jsx` |
| Commission controller | `app/Http/Controllers/CommissionController.php` |
| RVS imports | `app/Imports/` (PaidReceiptsImport, OverduePaymentsImport, etc.) |
| Policy model | `app/Models/Policy.php` |

### Commission Model
- **First year (P):** One-time annual commission at policy start. Rate: Consultant 12%/12% base/comp. Commission = `base_api × rate + comp_api × rate`.
- **Wallet (WP):** For policies 12+ months old. Charged per renewal period (monthly/quarterly/annual). Rate: 10%/5% VH, 5%/5% VP (from DB).
- **Team (T):** TeamDirector gets team rate (7%/7%) on subordinates' policies. Personal uses Consultant rate.
- **Cancellation:** Proportional clawback: `annual_commission × (months_remaining / 12)`.
- **Rappel:** Tiered bonus based on annualized API total per month.
- **Fundings:** Commission + Royal on real estate deed amounts.
- **Retention fund:** 5% of gross commission withheld.
- **Debt:** Cancellation debt tracked in `cancellation_debt_balances` ledger.

### Historical Rate System
`CommissionSetting::getRate()` checks the `commission_setting_audits` table to reconstruct the rate that was in effect at a given date. When the "Usar taxas atuais" toggle is checked on the generation page, it skips the audit trail and uses current DB values.

### Supervision History
Team commissions now use `policy_status_histories` and `supervisions` tables instead of current `supervisor_id`. This ensures historical accuracy — if someone changed supervisors, the old month uses the old supervisor.

### Wallet Catch-Up (Reactivation)
When a cancelled policy is reactivated, `PolicyStatusHistory::getMissedWalletMonths()` calculates missed renewal months. These appear as an aggregated line in the wallet section with `months_paid > 1`.

---

## Dev Environment Setup (from prod DB)

1. Clone repo, `composer install`, `npm install`
2. Copy `.env.example` to `.env`, set DB credentials
3. Import production DB into local MySQL
4. `php artisan migrate` (runs pending migrations)
5. `php artisan policy:seed-status-history` (seeds retroactive status history)
6. Reset password: `php artisan tinker --execute="App\Models\User::where('id',1)->update(['password'=>password_hash('YourPassword',PASSWORD_BCRYPT)])"`
7. `php artisan serve` + `npm run dev`

### Commission Generation
1. Upload 5 RVS files at `/comissoes/gerar`
2. Select month/year, optionally check "Usar taxas atuais"
3. Review at `/comissoes/comissoes-test`
4. Generate PDF via "Ver Detalhes → Gerar resumo → Visualizar"

---

## What Was Done (21 commits)

### Bug Fixes
1. **PDF header month** — shows commission period, not generation date
2. **Royal in PDF** — `royal_receivable` displayed in funding sections
3. **Funding split P/T** — separate sections when TD has both personal and team fundings
4. **TD rates** — personal at 12%/12% (was 7%/7%), own policies removed from team section
5. **Missing policies** — all policies starting in target month included regardless of payment status
6. **Supervision history** — team calculations use `supervisions` table
7. **PDF subtotals** — Valor Cobrado column shows charged values, not commission
8. **PDF detailed notes** — per-policy cancellation calculation, rappel recalculation explanation
9. **PDF layout** — "Total Comissão Bruta" row fixed, no more wrapping gap
10. **Policy table Estado** — status column now reads both camelCase and snake_case

### New Features
1. **Organograma** (`/organograma`) — hierarchy tree with color-coded roles
2. **Policy table view** — grid/table toggle on production page
3. **Supervision history display** — timeline on staff edit page
4. **Policy price history** — on policy detail page
5. **Rate override toggle** — "Usar taxas atuais" checkbox on commission generation
6. **Policy status history** — `policy_status_histories` table + model + seeder
7. **Wallet catch-up** — missed renewal months on reactivation
8. **RVS status tracking** — cancellation imports record status history

---

## Known Issues / Pending Work

1. **Duplicate policy 91/078039** — zero-padding import created `91/91/078039` and `91/078039` as separate records
2. **Wallet detail redirect** (2.3) — wallet button should link to filtered policy list
3. **Unlock button on individual wallet** (2.5) — needs UX exploration
4. **DDJ royal on credits** (1.3) — confirm if DDJ should get royal
5. **`is_reactivated` column** — can be dropped once `policy_status_histories` is fully integrated. For now: wallet ignores it, first-year still uses it
6. **Carteira Excel ↔ DB mapping** — Excel uses RVS mediator numbers, DB uses LF agent codes. Need mapping table for full cross-reference
7. **Edson Lázaro** — is a Consultant with subordinates. Client confirmed he should NOT get team commissions (correct behavior)

---

## Cross-Check Results

All 19 commissions (Jan + Feb 2026) validated:
- ✓ Gross commission formula matches for every user
- ✓ All policy counts match DB
- ✓ 1349/1349 RVS paid receipts matched
- ✓ Rates verified across all roles

Reports in `docs/cross-check-report-2026-03-27.md` and `docs/cross-check-full-report.md`.

---

## Testing Credentials

| Environment | URL | Email | Password |
|-------------|-----|-------|----------|
| Local dev | `http://localhost:8000` | `francisco.barbosa@lfimovida.pt` | `Kp7#xM2qLf` |
| Test server | `https://lf-seguros-test.painelgestao.pt` | `francisco.barbosa@lfimovida.pt` | `Kp7#xM2qLf` |

---

## Deployment Steps

1. Merge `feat/meeting-feedback-march26` to `main`
2. `npm run build` (build frontend)
3. Push to `main` (triggers CI/CD auto-deploy to dev)
4. On server: `./deploy.sh` (or let CI handle it)
5. On server: `php artisan migrate` (creates `policy_status_histories` table)
6. On server: `php artisan policy:seed-status-history` (seeds retroactive data)
7. Verify on test server

### Local Dev Setup (from zip)
1. Import `lfimovid_larav62_2026-03-27.sql` into local MySQL/MariaDB
2. `composer install && npm install`
3. Copy `.env.example` to `.env`, set DB credentials
4. `php artisan serve` + `npm run dev`
5. Login: `francisco.barbosa@lfimovida.pt` / `Kp7#xM2qLf`
