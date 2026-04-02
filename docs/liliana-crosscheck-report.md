# Liliana Cross-Check Report — Fevereiro 2026
**Generated:** 2026-04-02 | **Source:** Fevereiro-2026.xlsx (Liliana)

## Summary

| Agent | Code | XL Bruto | DB Gross | Diff | Category |
|-------|------|---------|---------|------|----------|
| Edson Lázaro | 1105 | 29.04€ | 29.04€ | **0€** | ✓ Exact |
| Bruno Baptista | 1390 | 34.51€ | 34.51€ | **0€** | ✓ Exact |
| Dora Silveira | 1329 | 30.06€ | 30.07€ | **0.01€** | ✓ Rounding |
| Rui Enes | 1272 | -3.91€ | -3.59€ | **0.32€** | ✓ Cancellation months rounding |
| Ana Vieira | 1022 | 138.41€ | 137.06€ | **1.35€** | RVS wallet value updates |
| Rui Lopes | 1027 | 108.25€ | 111.41€ | **3.16€** | RVS wallet value updates |
| Paulo Andrade | 1213 | 118.11€ | 131.70€ | **13.59€** | RVS wallet value updates |
| Pedro Barbeiro | 1012 | 111.42€ | 132.21€ | **20.79€** | RVS wallet value updates |
| Paulo Reis | 1155 | 347.96€ | 265.03€ | **82.93€** | RVS wallet value updates |
| Ana Bicho | 1369 | 155.33€ | 255.33€ | **100€** | Liliana missing Rappel |
| João Marques | 1074 | 551.94€ | 305.78€ | **246€** | Liliana classification error + Royal |
| Luís Bicho | 1275 | 915.34€ | 410.40€ | **505€** | Royal not in Feb + cancellation formula |
| Rui Pingo (Jan) | 1381 | 1167.29€ | 1269.28€ | **-102€** | Funding deed amount test value |
| Tiago | 1003 | 19.65€ | 54.55€ | **-35€** | Different OD rate (needs clarification) |
| Francisco (CEO) | 1001 | 28.87€ | 0€ | N/A | CEO not in commission system |
| Diogo Silva | 1385 | -6.71€ | 0€ | N/A | Cancelled only, no wallet eligible |

---

## Detailed Explanations

### RVS Wallet Value Updates (Ana Vieira, Rui Lopes, Pedro, Paulo Andrade, Paulo Reis)

All diffs trace to RVS import updating policy API values after the original carteira import. Liliana uses original carteira values; our system uses the latest RVS-updated values.

**Paulo Reis** detailed breakdown:
- Personal (P): Liliana 60.97€ = DB 60.97€ ✓ exact
- Wallet (WP): Liliana 287.00€ vs DB 204.06€ = **82.94€ diff**
- The wallet diff accounts for the entire gross diff (82.93€)
- 52 wallet policies, all with RVS price history updates

**All 5 agents:** Personal production matches exactly. Only wallet values differ due to RVS updates.

### Ana Bicho — Liliana Missing Rappel (100€)

- Ana Bicho Feb API total: 1294.42€
- Rappel threshold: 1000€ → qualifies for 100€ rappel
- DB includes Rappel in P.commission_receivable: 255.33€ = 155.33 + 100
- **Liliana Total Bruto: 155.33€ — does NOT include Rappel**
- **Conclusion: Liliana's sheet is missing Ana Bicho's Rappel bonus. She qualifies.**

### João Marques — Liliana Classification Error

- Liliana puts 2 policies (07/189551, 07/189554) as **personal at 12%** commission
- These policies belong to **Bruno Baptista** (user 192), João's subordinate
- Our system correctly puts them in **T (team) at DDJ 6% rate**
- **Liliana error:** DDJ doesn't have personal production — these are team policies
- Impact: Liliana charges 12% instead of 6% = overpays on these policies
- Additionally: Liliana includes Royal 44€ from FC-REAL-001 in Feb; our system has this in Jan (correct month of deed)
- Wallet: Liliana 134.49€ vs DB 141.20€ (6.71€ RVS update diff)

### Luís Bicho — Royal + Cancellation Formula

- **Royal:** Liliana includes P Royal (330€) + T Royal (110€) = 440€ in Feb Total Bruto. Our system has the funding (FC-REAL-001) in January (deed_date=2026-01-20). Royal should be in the month of the deed, not carried to Feb.
- **Active production:** Matches. P active: both 162.82€ ✓. T active: both 108.15€ ✓
- **Wallet:** XL 112.30€ vs DB 112.23€ = 0.07€ rounding ✓
- **Rappel:** Both 100.00€ ✓
- **Cancellation formula:** Liliana uses `charged × months × 5%`. Our system uses `annual_commission × months_remaining / 12`. Liliana's multipliers (2 and 4 months) could not be reverse-engineered — they appear to be manual entries. Our formula is transparent and verifiable.

### Rui Pingo — January Sheet + Test Funding

- **Liliana's sheet says "Recibo do Mês Janeiro"** — it's January data in the February workbook
- Our Jan commission: 19.28€ (policy only). After adding test funding LFS.10.173 (deed=350000): 1269.28€
- Liliana: 1167.29€ = policy(19€) + RETIFICAÇÃO(248€) + Royal(900€)
- The 248€ is a manual correction entry. Our system calculates 350€ at deed×0.001 rate
- **Note:** The funding deed amount in this test is estimated. Real deed amount needed from Francisco.

### Tiago — OD Rate Question

- Our system uses **2%/2% (VH/VP)** and **1%/1% (SH/APS)** for OperationsDirector global rates
- DB: T recv=76.37 - T refund=21.82 = **54.55€**
- Liliana: **19.65€**
- Ratio: 19.65/54.55 = 36% — Liliana uses a significantly lower rate
- Wallet: locked (no commission, API value 44004.61€ shown for reference)
- **ACTION NEEDED:** Confirm with Francisco what the correct OD team rate should be

---

## Liliana Errors Found

1. **Ana Bicho:** Missing Rappel 100€ — she qualifies (API 1294€ > 1000€ threshold)
2. **João Marques:** Subordinate policies (07/189551, 07/189554) classified as personal at 12% — should be team at DDJ rate (6%)

## Open Questions for Francisco

1. **Tiago OD rate:** Our config has 2%/2%. Liliana calculates ~0.5%. Which is correct?
2. **Cancellation formula:** Our system uses `annual_commission × months_remaining/12`. Liliana uses a different formula with manual multipliers. Values differ but both approaches have been documented.
3. **Rui Pingo funding:** What is the actual deed amount for LFS.10.173?

## Wallet Unlock Status (Changed for This Test)

| Agent | Before | After | Reason |
|-------|--------|-------|--------|
| Pedro Barbeiro | locked | **unlocked** | Liliana calculates wallet for him |
| Ana Vieira | locked | **unlocked** | Same |
| Rui Lopes | locked | **unlocked** | Same |
| Paulo Andrade | locked | **unlocked** | Same |
| Diogo Silva | locked | **unlocked** | Same |
| Rui Pingo | locked | **unlocked** | Same |
| João Marques | locked | **unlocked** | DDJ should show wallet per Francisco |
| Tiago | force_unlocked | **locked** | Per user request, no wallet for OD |
