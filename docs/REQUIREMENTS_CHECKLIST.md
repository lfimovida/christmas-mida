# Requirements Checklist - Commission & Payment System

## Original Requirements vs Game Plan Coverage

### ✅ Consultant & Commission Earners Requirements

| Requirement | Status | Game Plan Coverage |
|------------|--------|-------------------|
| See commission history per month | ✅ Covered | Phase 3.1 - Enhance Commission Page (Consultants) |
| Attach receipt for each monthly commission | ✅ Covered | Phase 3.1 - Receipt upload component |
| Color differentiation (has receipt/not) | ✅ Covered | Phase 3.1 - Color coding system |
| Filter by receipt status | ✅ Covered | Phase 3.1 - Filter tabs |
| Receipts stored as sensitive (like CC) | ✅ Covered | Phase 2.1 - DocumentStorageService with encryption |

### ✅ Financial Role Requirements

| Requirement | Status | Game Plan Coverage |
|------------|--------|-------------------|
| "Comissões" menu option | ✅ Covered | Phase 3.5 - Add to Financial menu |
| See same thing as consultants | ✅ Covered | Phase 3.2 - Financial Commissions Page |
| Filter by person/user | ✅ Covered | Phase 3.2 - User filter dropdown/search |
| View/download receipt | ✅ Covered | Phase 2.2 - CommissionReceiptController endpoints |
| Mark as paid/not paid | ✅ Covered | Phase 2.2 - Mark paid/unpaid endpoints |
| Bulk mark as paid | ✅ Covered | Phase 2.2 - Bulk mark as paid endpoint |

### ✅ Internos (Salary Payments) Requirements

| Requirement | Status | Game Plan Coverage |
|------------|--------|-------------------|
| Register payment done to Internos | ✅ Covered | Phase 2.3 - SalaryPaymentController |
| Financial uploads salary receipt | ✅ Covered | Phase 3.4 - Salary receipt uploader |
| Mark as paid when done | ✅ Covered | Phase 2.3 - Mark paid endpoint |
| Bulk mark as paid | ✅ Covered | Phase 2.3 - Bulk mark as paid endpoint |

### ✅ Existing Pages Enhancement

| Requirement | Status | Game Plan Coverage |
|------------|--------|-------------------|
| Dashboard despesas - bring functionality | ✅ Covered | Phase 5.3 - Update DashboardController expenses() |
| Dashboard pagamentos - bring functionality | ✅ Covered | Phase 5.3 - Update DashboardController payments() |
| Pagamentos Consultores - bring functionality | ✅ Covered | Phase 3.3 - Enhance Payments/Consultant Page |
| Pagamentos internos - bring functionality | ✅ Covered | Phase 3.4 - Enhance Payments/Internal Page |

### ✅ Additional Requirements (From User Feedback)

| Requirement | Status | Game Plan Coverage |
|------------|--------|-------------------|
| Date ranges as much as possible | ✅ Covered | Phase 6.5 - Date Range Components |
| Export buttons to download receipts | ✅ Covered | Phase 6.4 - Export Functionality |
| Salary receipt amount for cost calculation | ✅ Covered | Phase 1.2 - Salary Payments Table (amount required) |
| Remove "Fatura/Recibo" card | ✅ Covered | Phase 3.5 - Remove InvoiceReceiptAcademyCard |

## Status Flow Logic

The game plan should also clarify the commission status flow:

1. **pending-receipt** → Commission created, waiting for consultant to upload receipt
2. **pending-payment** → Receipt uploaded, waiting for financial to mark as paid
3. **paid** → Financial marked as paid

This flow is implicit in the game plan but should be explicitly documented.

## Verification

✅ **All requirements are covered in the game plan**

The game plan addresses:
- All consultant requirements
- All financial role requirements  
- All Internos requirements
- All existing page enhancements
- All additional requirements from user feedback

## Potential Clarifications Needed

1. **"consultant (and others)"** - The game plan assumes all commission-earning roles can see commissions. Should verify which roles have access.

2. **Commission Status Updates** - When consultant uploads receipt, should commission status automatically change from `pending-receipt` to `pending-payment`? This should be explicit in the implementation.

3. **Receipt Necessity** - The requirement states "that receipt will be necessary for the financial role to they make the payment" - this suggests financial cannot mark as paid without receipt. Should this be enforced?

4. **Bulk Operations UI** - The game plan mentions bulk operations but should clarify the UI/UX for bulk marking (e.g., select multiple commissions, then bulk action button).





