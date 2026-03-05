# Commission System Analysis

**Date:** 2026-02-11
**Branch:** review-commissions-wallet-cancelled

## Table of Contents
1. [System Overview](#system-overview)
2. [Architecture](#architecture)
3. [Commission Calculation Flow](#commission-calculation-flow)
4. [Wallet (Carteira) System](#wallet-carteira-system)
5. [RVS Document Import](#rvs-document-import)
6. [Cancellation Logic](#cancellation-logic)
7. [Data Model](#data-model)
8. [Carteira Excel Analysis](#carteira-excel-analysis)
9. [Known Issues & Required Changes](#known-issues--required-changes)
10. [Import Strategy](#import-strategy)

---

## 1. System Overview

L&F Seguros is an agent of Real Vida Seguros (RVS). The platform manages insurance policies created by consultants and calculates commissions based on:
- **First-year commissions**: Policies closed in the target month
- **Wallet commissions**: Ongoing commissions for policies older than 12 months (once wallet is unlocked)
- **Funding commissions**: Credits in "escriturado" status marked as available
- **Rappel (bonus)**: Tier-based bonuses when API thresholds are reached

The website started on **January 1, 2026**, but agents have historical production dating back to 2019.

---

## 2. Architecture

### Backend Services (`app/Services/Commissions/`)

| File | Purpose |
|------|---------|
| `CommissionGenerator.php` | Orchestrator - routes to the right calculator per role |
| `GenericCommissionMethods.php` | Maps roles to calculator classes |
| `BaseCommissionCalculator.php` | Abstract base with shared logic |
| `ConsultantCommission.php` | Consultant-specific calculation |
| `TeamDirectorCommission.php` | Team Director calculation (personal + team) |
| `JuniorDistrictDirectorCommission.php` | JDD global commissions |
| `NationalCoordinatorCommission.php` | National Coordinator global commissions |
| `OperationsDirectorCommission.php` | Ops Director global commissions |
| `CommissionToDBConverter.php` | Persists CommissionSummary to database |
| `CommissionSummary.php` | Data structure holding all calculation results |
| `InsuranceCommissionDetail.php` | Per-type (P/T/WP/WT) detail container |
| `FundingCommissionDetail.php` | Funding commission container |

### Wallet Unlock (`app/Services/WalletUnlock/`)

| File | Purpose |
|------|---------|
| `ConsultantWalletUnlock.php` | Checks if consultant meets 20k API threshold after 1 year |
| `TeamDirectorWalletUnlock.php` | Checks if team meets 55k API threshold |
| `WalletUnlockVerifier.php` | Dispatches to correct verifier |
| `GenericWalletUnlockMethods.php` | Shared date/qualification helpers |

### Controllers

| File | Purpose |
|------|---------|
| `CommissionController.php` | Generate commissions, upload RVS files, API endpoints |
| `ComissoesController.php` | Commission listing pages (Consultor, Financial, CEODebug) |
| `CommissionReceiptController.php` | Receipt upload/view/download, mark paid |

### Config (`config/commissions.php`)

All commission percentages are **hardcoded** in this config file. Structure:
- `insurances.first_year_commissions` - Rates by role and insurance type
- `insurances.unlocked_wallet_commissions` - Wallet rates
- `insurances.global_commissions` - Global rates for managers
- `insurances.rappel` - Tier-based bonus thresholds
- `insurances.splitting_factor_for_months_to_pay` - Payment frequency multipliers
- `insurances.splitting_factor_for_comission` - Commission divisors by frequency
- `insurances.api_for_wallet_unlock` - Unlock thresholds (Consultant: 20k, TeamDirector: 55k)
- `fundings.royal` - Funding commission tiers
- `retention_fund_percentage` - 5% retention fund

---

## 3. Commission Calculation Flow

### Step 1: Financial uploads RVS files (`POST /painel/comissoes/gerar-post`)
Five optional Excel files from RVS:
1. **Recibos cobrados** (Paid receipts) → `payment_status = 'paid'`
2. **Apólices com atraso** (Late payments, 1st stage) → `payment_status = 'overdue'`
3. **Recibos em cobrança** (In collection) → `payment_status = 'in_collection'`
4. **Processo de anulação** (Cancellation process, 2nd stage) → `payment_status = 'pending_cancellation'`
5. **Recibos anulados** (Cancelled, 3rd stage) → `payment_status = 'cancelled'`

These files are imported via `RealVidaBaseImport` subclasses and update `PolicyPayment` records.

### Step 2: Commission generation (scoped to RVS activity)
When RVS files are uploaded, commissions are only generated for:
1. **Users whose policies appear in the RVS files** — `RealVidaBaseImport` tracks `matchedUserIds[]` for each matched policy row, exposed via `getMatchedUserIds()`.
2. **Their supervisors up the hierarchy** — after collecting all matched user IDs across all importers, the controller walks `supervisor_id` up to **5 levels**, adding each supervisor to the target set.

If **no RVS files** are uploaded, commissions fall back to all eligible users (existing behaviour).

Eligible roles: `Consultant`, `TeamDirector`, `JuniorDistrictDirector`, `Coordinator`, `NationalCoordinator`, `OperationsDirector`.

For each targeted user:

```
CommissionGenerator::generateCommission(user, month, year)
  → Instantiates role-specific calculator (e.g., ConsultantCommission)
  → Calls calculator->calculate()
  → CommissionToDBConverter::saveToDatabase(summary, userId)
```

### Step 3: Consultant calculation detail (`ConsultantCommission::calculate()`)

1. **Wallet unlock check** via `ConsultantWalletUnlock::verify()`
2. **Monthly production** (`calculateTotalToReceiveInMonth()`):
   - First tries `PolicyPayment` records with `payment_status = 'paid'` and `payment_date` in target month
   - Falls back to `Policy` records with `start_date` in target month (for months without RVS data)
   - Calculates commission using config rates
   - Calculates rappel bonus if applicable
3. **Monthly cancellations** (`calculateTotalCancelledInMonth()`):
   - Finds `PolicyPayment` records with `payment_status = 'cancelled'` and `due_date` in target month
   - Calculates commission refund
   - Calculates rappel refund (difference between original and new tier)
4. **Funding commissions** (`calculateTotalToReceiveFromFundingsInMonth()`):
   - Finds fundings whose proposals reached "funding-deeded" status this month
   - Applies percentage-based or royal tier commission
5. **Global wallet** (`calculateGlobalWalletInAPI()`):
   - All visible policies (since `unlock_start_date`) that are active and not reactivated
6. **Wallet commissions** (`calculateTotalToReceiveFromWallet()`):
   - Only if `wallet_unlocked = true`
   - Policies older than 12 months, active, not reactivated
   - Filtered by payment splitting frequency (only charges in correct months)
   - Uses wallet commission rates (lower than first-year)
7. **Final calculation**:
   - `gross = month_receivable - month_refund - bonus_refund + wallet_receivable + funding_receivable`
   - `retention_fund = gross * 5%` (if gross >= 0)
   - `net = gross - retention_fund`

### Commission Types (stored as `type` field)
| Code | Name | Description |
|------|------|-------------|
| P | Personal/Exclusivo | Consultant's own policies |
| T | Team/Ligado | Team members' policies (for managers) |
| WP | Personal Wallet | Consultant's wallet commissions |
| WT | Team Wallet | Team wallet commissions |

### Commission Statuses
| Slug | Flow |
|------|------|
| `pending-receipt` | Commission generated, consultant needs to upload receipt |
| `pending-payment` | Receipt uploaded, waiting for financial to mark paid |
| `paid` | Payment confirmed by financial |

---

## 4. Wallet (Carteira) System

### Unlock Mechanism
- **Consultant**: Must accumulate >20,000 EUR in API from visible policies within 1 year of `unlock_start_date`
- **TeamDirector**: Team must accumulate >55,000 EUR in API
- If threshold not met after 1 year, `unlock_start_date` advances by 1 year and re-checks
- Once unlocked, `wallet_unlocked = true` is set on the User

### Visible Policies
- `User::visiblePolicies()` returns policies with `start_date >= unlock_start_date`
- `User::lostPolicies()` returns policies before `unlock_start_date`
- This means policies created before the user's unlock window are excluded from wallet calculations

### Wallet Commission Qualification
A policy qualifies for wallet commission when:
1. `wallet_unlocked = true`
2. Policy is active (`cancel_date IS NULL`)
3. Not reactivated (`is_reactivated = false`)
4. Policy is >12 months old (`TIMESTAMPDIFF(MONTH, start_date, reference_date) >= 12`)
5. Payment is due this month (based on splitting frequency modulo check)

### Current Wallet Rates (from config)
| Role | Insurance Type | Base | Complementary |
|------|---------------|------|---------------|
| Consultant | home-life/full-life | 10% | 5% |
| Consultant | health/personal-accidents | 5% | 5% |
| TeamDirector | home-life/full-life | 1.5% + 6% extra | 1.5% + 6% extra |
| TeamDirector | health/personal-accidents | 1.5% + 5% extra | 1.5% + 5% extra |

---

## 5. RVS Document Import

### Import Classes (`app/Imports/`)
All inherit from `RealVidaBaseImport.php`:
- `PaidReceiptsImport`
- `OverduePaymentsImport`
- `InCollectionPaymentsImport`
- `CancellationProcessImport`
- `CancelledReceiptsImport`

### RVS Excel Column Schema (26-27 columns)
Key columns: Tomador, NIF, Modalidade, Versao, Apolice, Produto, Recibo, Especie (`NOVO/1º ANO` or `CONTINUADO`), Premio Total, Premio Comercial, Comissao, Data Emissao, Data Periodo De/Ate, Data Cobranca, Data Vencimento, Situacao, Cobranca, Cod. Agente

The RVS files only contain L&F's global agent code (28269), NOT individual consultant codes. Matching to individual consultants is done via the `Policy` table which already links policies to users.

### Import Flow
1. Each row creates/updates a `PolicyPayment` record
2. Policy matching is done by `Modalidade/Apolice` combined key → matches `Policy.number`
3. Payment status is set based on import type
4. Conflicts are tracked via `ImportConflict` model
5. Each matched policy's `user_id` is recorded in `$matchedUserIds[]` — retrieved after import via `getMatchedUserIds()` and used to scope commission generation (see Step 2 above)

### Unmatched policies
If a policy number from the RVS file has no match in the `policies` table, it is recorded in `$unmatched[]` and surfaced in the import report modal. **No `PolicyPayment` record is created and no commission is calculated for that policy.** The agent's production for that policy is excluded from that month's commission entirely. The operator must register the missing policy in the system and re-run the import to include it.

---

## 6. Cancellation Logic

### Policy Cancellation Sources
1. **Manual cancellation** (`PolicyController::cancel()`): Sets `cancel_date = now()`, AdminCoordinator/CEO only
2. **RVS import**: `CancelledReceiptsImport` sets policy `cancel_date` and payment status
3. **Cancellation process**: `CancellationProcessImport` sets `pending_cancellation` (intermediate step)

### Reactivation
- `PolicyController::reactivate()` clears `cancel_date`, sets `is_reactivated = true`
- **Critical**: `is_reactivated = true` means NO NEW first-year commissions are generated
- Reactivated policies are excluded from most calculations

### Commission Refund on Cancellation
- `ConsultantCommission::calculateTotalCancelledInMonth()` handles refunds
- Uses `PolicyPayment` records with `payment_status = 'cancelled'`
- Commission amount from cancelled payments is returned as refund
- **Rappel refund**: Recalculates the original month's rappel tier with and without the cancelled policy; the difference is refunded

### Wallet Cancelled Policies
- `calculateCancelledGlobalWalletInAPI()` tracks cancelled policies in the wallet
- These are policies with `cancel_date < reference_date` from visible policies
- Currently only tracked for display, no commission refund applied to wallet

---

## 7. Data Model

### Key Tables

**commissions**
- `id`, `month`, `year`, `user_id`, `commission_status_id`
- `total_api`, `gross_commission`, `retention_fund`, `net_amount`
- `commission_refund_total`, `total_charged`

**commission_policies**
- `commission_id`, `user_id`
- `status` (A/C), `type` (P/T/WP/WT)
- `policy_number`, `start_date`, `cancel_date`, `nif`
- `insurance_type`, `payment_splitting`
- `total_api`, `total_commission`
- `base_api`, `base_rate`, `base_commission`
- `complementary_api`, `complementary_rate`, `complementary_commission`
- `charged_base_ammount`, `charged_complementary_ammount`
- `months_paid`

**commission_insurance_totals**
- `commission_id`, `type` (P/T/WP/WT)
- Active: `active_api`, `active_charged`, `commission_receivable`, `bonus_receivable`
- Cancelled: `cancelled_api`, `cancelled_charged`, `commission_refund`, `bonus_refund`

**commission_funding_totals**
- `commission_id`, `type` (P/T)
- `total_deed_amount`, `commission_receivable`, `royal_receivable`

**policies**
- `number`, `start_date`, `cancel_date`, `base_api`, `complementary_api`
- `taxpayer_number`, `current_payment_status`, `is_reactivated`
- `real_vida_agent_code`, `insurance_type_id`, `policy_status_id`, `payment_splitting_id`, `user_id`

**policy_payments**
- `receipt_number`, `premium_total`, `premium_commercial`, `commission_amount`
- `emission_date`, `period_from`, `period_to`, `due_date`, `payment_date`
- `payment_status` (paid/overdue/in_collection/cancelled/pending_cancellation)
- `policy_type` (NOVO/1º ANO or CONTINUADO), `source_file`

**users** (relevant fields)
- `agent_code` (unique, string, immutable after creation)
- `register_date`, `wallet_unlocked`, `unlock_start_date`
- `team_wallet_unlocked`, `team_unlock_start_date`
- `supervisor_id`, `is_interno`

**supervisions** (role/supervisor history)
- `user_id`, `supervisor_id`, `start_date`, `end_date`

---

## 8. Carteira Excel Analysis

### File: `docs/carteira.xlsx`

**Structure:**
- **184 sheets**: 183 agent sheets (`Carteira do Agente XXX`) + 1 summary (`Total L&F`)
- Agent numbers range from 001 to 385 (not all sequential)

**Per-sheet metadata (rows 1-7):**
- Row 2: `Numero do Agente:` + number (integer, e.g., 1)
- Row 3: `Nome:` + name (e.g., `CEO_ Francisco Barbosa`)
- Row 4: `Data Entrada` + date (entry date)
- Row 5: May contain `Dívida a L&F Lda` (debt amount) — important!
- Row 6: `Ultimo Registot:` + date (2026-02-02 for most)
- Row 7: `Carteira do Agente :` + total value (e.g., 65,754.82 EUR)

**Data columns (starting row 8):**
| Column | Name | Example |
|--------|------|---------|
| A | Nº Apólice | `93/045685` |
| B | Dia inicio | `2019-06-26` |
| C | Tipo de apolice | `V H B`, `S H`, `I A` |
| D | NIF | `266657800` |
| E | Fracionamento | `Mensal`, `Semestral`, `Anual` |
| F | Valor Cobrado | `41.86` |
| G | Total Anualizado | `83.72` |
| H | Activo/Não Activo | `Activo`, `Cancelado` |
| I | Data de Anulação | date or empty |

**Totals from `Total L&F` sheet:**
- ~2,461 policy rows
- ~2,429 active, ~32 cancelled
- Collected: 47,326.40 EUR
- General Portfolio (annualized): 563,939.16 EUR

**Policy type codes (inconsistent formatting):**
| Code | Likely Meaning | Count |
|------|---------------|-------|
| V H B | Vida Habitação B (Life Housing Capital) | ~999 |
| V H C | Vida Habitação C (Life Housing Interest) | ~892 |
| V P B | Vida Pleno B (Full Life Capital) | ~179 |
| V P C | Vida Pleno C (Full Life Interest) | ~164 |
| S H | Saúde (Health) | ~106 |
| I A | Incapacidade por Acidente (Personal Accidents) | ~50 |
| I D | Incapacidade por Doença (Disability by Disease) | 8 |
| H A | Habitação A (Multi-risk Housing) | 6 |

**Data quality issues:**
- Inconsistent type code formatting (trailing spaces, `SH` vs `S H`)
- One policy with status `c` instead of `Cancelado`
- Some sheets have `Dívida a L&F Lda` (debt) field that others don't
- Prices are **outdated** — the Excel doesn't have updated RVS information

---

## 9. Known Issues & Required Changes

### Priority 1: Wallet Import
- [ ] Build import script to read `carteira.xlsx` and create Policy records per agent
- [ ] Match agents via `agent_code` field on User model
- [ ] Map Excel policy types to existing `InsuranceType` slugs
- [ ] Map Excel payment frequency to `PaymentSplitting` records
- [ ] Handle active/cancelled status
- [ ] Set `base_api` and `complementary_api` from Excel data (annualized values)
- [ ] **Problem**: Excel prices are outdated; future RVS imports will update them

### Priority 2: Resumo Month Display Bug
- [ ] The "Resumo" button shows the month of generation (e.g., February when generated Feb 1st)
- [ ] Should show the month **for which** it was generated (e.g., January)
- [ ] Fix is likely in the frontend commission display components

### Priority 3: Role History Tracking
- [ ] Currently only `Supervision` table tracks supervisor changes with dates
- [ ] No dedicated role history table exists — roles are set via Spatie (current only)
- [ ] Need a `role_history` table: `user_id`, `role_name`, `start_date`, `end_date`
- [ ] Commission calculations must use **historical role** at calculation date, not current role
- [ ] Staff edit page should show role change history and allow edits
- [ ] Edits should optionally trigger commission recalculation

### Priority 4: Registration Date vs Entry Date
- [ ] Currently: `register_date` exists on User model (one field)
- [ ] Need: `Data de registo` (platform registration, e.g., when they became trainee) AND `Data de entrada` (operational date for wallet, when they became consultant)
- [ ] Alternative: If role history is implemented, `Data de entrada` = first date with non-Trainee role
- [ ] `unlock_start_date` on User currently serves as the wallet entry date

### Priority 5: Admin-Configurable Commission Percentages
- [ ] Currently hardcoded in `config/commissions.php`
- [ ] Need a UI for Financial/CEO to configure:
  - First-year commission rates per role and insurance type
  - Wallet commission rates
  - Global commission rates
  - Rappel tiers
  - Funding royal tiers
  - Retention fund percentage
  - Wallet unlock thresholds
- [ ] Must track history of changes (effective dates)
- [ ] Commission recalculation should use rates valid at the calculation date

### Priority 6: Cancellation Logic Review
- [ ] Current cancellation through RVS imports works for `PolicyPayment` records
- [ ] Wallet cancelled policies are tracked but not refunded (only display)
- [ ] Need to verify: should wallet commissions be refunded for cancelled policies?
- [ ] Rappel refund logic exists and recalculates tier differences
- [ ] Need to confirm behavior when a policy is cancelled and later reactivated

### Priority 7: Policy Price Updates
- [ ] Excel has outdated prices
- [ ] When RVS files are imported, `PolicyPayment` records have current premiums
- [ ] Need to track price changes on `Policy.base_api` and `Policy.complementary_api`
- [ ] A `policy_price_history` table may be needed
- [ ] Commission recalculation should use prices valid at the time

### Priority 8: God Mode Cleanup
- [ ] Remove "god mode" gating from: generate commissions page, commission pages for all roles, wallet page, financial dashboards
- [ ] Ensure all pages work correctly before ungating

---

## 10. Import Strategy for Carteira Excel

### Proposed Approach

#### Phase 1: Import Script (Artisan Command)
Create `php artisan import:carteira` that:

1. **Reads each sheet** of `carteira.xlsx`
2. **Extracts agent number** from row 2 → matches `users.agent_code`
3. **Extracts entry date** from row 4 → can update `users.register_date` or `users.unlock_start_date`
4. **Extracts debt** from row 5 (if present) → store somewhere for reference
5. **For each policy row** (starting row 8+):
   a. Match policy number format to existing policies
   b. Map policy type code to `InsuranceType` (need mapping table)
   c. Map `Fracionamento` to `PaymentSplitting`
   d. Create `Policy` record with:
      - `number` = Nº Apólice
      - `start_date` = Dia inicio
      - `base_api` + `complementary_api` from Total Anualizado (need splitting logic)
      - `taxpayer_number` = NIF
      - `cancel_date` = Data de Anulação (if Cancelado)
      - `user_id` = matched user
      - `current_payment_status` = 'all_paid' (assume from Excel)
      - `is_reactivated` = false
6. **Skip duplicates** — check if policy number already exists in DB
7. **Log all actions** for audit

#### Phase 2: Type Code Mapping
Need to create/confirm mapping:
```
V H B → home-life (Vida Habitação B - Capital)
V H C → home-life (Vida Habitação C - Juros)
V P B → full-life (Vida Pleno B - Capital)
V P C → full-life (Vida Pleno C - Juros)
S H   → health-hospitalization (Saúde)
I A   → personal-accidents (Incapacidade Acidente)
I D   → ??? (Incapacidade Doença - may need new type)
H A   → ??? (Multi-risk Housing - may need new type)
```

#### Phase 3: Validation
After import:
- Compare total annualized values per agent with Excel totals
- Check wallet unlock calculations with imported data
- Run commission generation for a test month and verify

### Questions for Client
1. How should `Total Anualizado` be split between `base_api` and `complementary_api`?
   - Are V H B / V P B = base (capital) and V H C / V P C = complementary (interest)?
   - Or is the split stored elsewhere?
2. What are the correct `InsuranceType` mappings for all Excel type codes?
3. Should we update `unlock_start_date` from the Excel's `Data Entrada`?
4. What to do with `Dívida a L&F Lda` (debt) values?
5. For the role history: does the Excel contain any role change information, or do we need a separate list?
6. Policies in the Excel marked "Activo" but with outdated prices — should we import with Excel prices and let future RVS imports update them?
