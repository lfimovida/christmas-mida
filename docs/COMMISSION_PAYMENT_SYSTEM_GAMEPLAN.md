# Commission & Payment Management System - Game Plan

## Overview
Implement a comprehensive commission receipt and payment management system for consultants and financial staff, including salary payments for Internos (internal staff under contract).

## Current State Analysis

### Existing Infrastructure ✅
1. **Commission System**
   - `commissions` table: Monthly commission records per user
   - `commission_statuses` table: Status tracking (pending-receipt, pending-payment, paid)
   - `commission_receipts` table: Basic structure exists but incomplete
   - Commission calculation and generation already working
   - Consultants can view commissions at `/comissoes`

2. **Document Handling (CC Pattern)**
   - `DocumentStorageService`: Handles encrypted, sensitive documents
   - Private storage disk (`storage/app/private`)
   - Encryption at rest using Laravel Crypt
   - Secure view/download endpoints
   - `is_sensitive` and `encrypted` flags in documents table

3. **Existing Pages Analysis**

   **Dashboard Pagamentos** (`dashboard.payments`):
   - Shows totals: Total de Gastos, Último mês, Objetivo Mensal
   - Shows counters for: Pagamentos Grupo Interno, Pagamentos de Comissões, Pagamentos de Carteiras
   - Each category has: Aprovadas, Em falta, Pendentes
   - Currently uses current month/year only (needs date range filter)
   - Links point to `route("policies")` but should link to actual payment pages
   - Needs: Date range filter, export functionality, proper navigation links

   **Dashboard Despesas** (`dashboard.expenses`):
   - Shows chart: Expenses vs Income by month (current year)
   - Shows expense items grouped by commission type
   - Shows "Despesas Mais Caras" (top 4 users by commission amount)
   - Currently uses current month/year only (needs date range filter)
   - Calculates expenses from `CommissionPolicy` (commissions only)
   - **Missing**: Salary payments not included in expense calculations
   - Needs: Date range filter, include salary payments in calculations

   **Pagamentos Consultores** (`payments.consultant`):
   - Currently: Just displays user groups (INTERNOS, C, DE, DDJ, CN, DO, DA, DF)
   - Shows user cards with name, role, photo
   - **No functionality** - needs to link to commission management
   - Needs: Click user → show their commissions, receipt management

   **Pagamentos Internos** (`payments.internal`):
   - Currently: Same as consultant page - just displays user groups
   - **No functionality** - needs salary payment management
   - Needs: Click user → show salary payments, upload receipts, mark as paid

4. **User Roles**
   - Internos: Users with roles (CEO, OperationsDirector, FinancialDirector, MarketingDirector, AcademyDirector, CreditManager, AdministrativeCoordinator)
   - Consultants: Various commission-earning roles
   - FinancialDirector: Needs "Comissões" option

5. **Homepage Card to Remove**
   - `InvoiceReceiptAcademyCard` ("Fatura/Recibo (inscritos da academia)") - Should be removed since commissions will have receipts linked

## Requirements Summary

### For Consultants & Commission Earners
1. ✅ View commission history per month (already exists)
2. ❌ Upload receipt for each monthly commission
3. ❌ Visual differentiation (color) for commissions with/without receipts
4. ❌ Filter by receipt status (has receipt / no receipt)
5. ❌ Receipts stored as sensitive documents (like CC)

### For Financial Role
1. ❌ New "Comissões" menu option
2. ❌ View all commissions (same as consultants see)
3. ❌ Filter by person/user
4. ❌ View/download receipts
5. ❌ Mark commissions as paid/not paid
6. ❌ Bulk mark as paid functionality

### For Internos (Salary Payments)
1. ❌ Register salary payments for Internos
2. ❌ Upload salary receipts
3. ❌ Mark as paid when payment is done
4. ❌ Bulk mark as paid functionality

## Implementation Plan

### Phase 1: Database Schema Updates

#### 1.1 Enhance Commission Receipts Table
**Migration**: `enhance_commission_receipts_table.php`
- Add `document_id` (nullable, foreign key to `documents` table) - Link to encrypted document
- Add `is_paid` boolean (default: false) - Payment status
- Add `paid_at` timestamp (nullable) - When payment was made
- Add `paid_by` foreign key to users (nullable) - Who marked as paid
- Keep existing fields: `commission_id`, `user_id`, `file_name`, `path`, `bucket` (for backward compatibility)
- Add index on `is_paid` for filtering

**Rationale**: 
- Use existing `documents` table for secure storage (like CC)
- Keep old fields for migration/backward compatibility
- Track payment status and audit trail

#### 1.2 Create Salary Payments Table
**Migration**: `create_salary_payments_table.php`
- `id` (primary key)
- `user_id` (foreign key to users) - The Interno receiving payment
- `month` (integer, 1-12)
- `year` (integer)
- `amount` (decimal 10,4) - **REQUIRED** - Must be set when uploading receipt for cost calculation
- `document_id` (nullable, foreign key to documents) - Salary receipt
- `is_paid` (boolean, default: false)
- `paid_at` (timestamp, nullable)
- `paid_by` (foreign key to users, nullable)
- `created_by` (foreign key to users) - Who created the record
- `notes` (text, nullable) - Optional notes
- `timestamps`
- Unique constraint: `user_id`, `month`, `year` (one salary per person per month)
- Index on `year`, `month` for expense calculations
- Index on `is_paid` for filtering

**Rationale**: 
- Separate table for salary payments (different from commissions)
- Amount is required - will be used in expense dashboard calculations
- Must be set when uploading receipt

#### 1.3 Update Documents Table (if needed)
- Verify `is_sensitive` and `encrypted` fields exist (already confirmed ✅)
- Add `document_type` enum values: 'cc', 'commission_receipt', 'salary_receipt'
- Add `commission_id` (nullable, foreign key) - Link commission receipts
- Add `salary_payment_id` (nullable, foreign key) - Link salary receipts

**Rationale**: Reuse documents table for all sensitive documents

### Phase 2: Backend Implementation

#### 2.1 Update DocumentStorageService
**File**: `app/Services/DocumentStorageService.php`

Add methods:
- `storeCommissionReceipt()` - Store encrypted commission receipt
- `storeSalaryReceipt()` - Store encrypted salary receipt
- `getCommissionReceiptPath()` - Generate path for commission receipts
- `getSalaryReceiptPath()` - Generate path for salary receipts

**Storage Structure**:
```
storage/app/private/
├── commissions/
│   └── {commission_id}/
│       └── receipts/
│           └── receipt_{timestamp}.{ext}
└── salaries/
    └── {user_id}/
        └── {year}/
            └── {month}/
                └── receipt_{timestamp}.{ext}
```

#### 2.2 Commission Receipt Controller
**File**: `app/Http/Controllers/CommissionReceiptController.php`

Endpoints:
- `POST /api/commissions/{commissionId}/receipt` - Upload receipt
  - **Status Update**: Automatically changes commission status from `pending-receipt` to `pending-payment`
  - Creates encrypted document record
  - Links to commission via `commission_receipts` table
- `GET /api/commissions/{commissionId}/receipt/view` - View receipt (secure)
- `GET /api/commissions/{commissionId}/receipt/download` - Download receipt (secure)
- `DELETE /api/commissions/{commissionId}/receipt` - Delete receipt
  - **Status Update**: If receipt deleted, status reverts to `pending-receipt`
- `POST /api/commissions/bulk-mark-paid` - Bulk mark as paid
  - **Validation**: Only commissions with receipts can be marked as paid
  - Updates commission status to `paid`
- `POST /api/commissions/{commissionId}/mark-paid` - Mark single as paid
  - **Validation**: Commission must have receipt before marking as paid
  - Updates commission status to `paid`
  - Sets `is_paid`, `paid_at`, `paid_by` on receipt record
- `POST /api/commissions/{commissionId}/mark-unpaid` - Mark as unpaid
  - Updates commission status back to `pending-payment`
  - Clears `is_paid`, `paid_at`, `paid_by` on receipt record
- `POST /api/commissions/export-receipts` - Export receipts as ZIP (filtered by date range, user, etc.)

**Authorization**: 
- Upload: Consultant can upload their own, Financial can upload any
- View/Download: Same as commission access rules
- Mark paid: Financial role only
- **Enforcement**: Financial cannot mark as paid without receipt (validation required)

**Status Flow**:
1. Commission created → Status: `pending-receipt`
2. Receipt uploaded → Status: `pending-payment` (automatic)
3. Financial marks as paid → Status: `paid` (requires receipt)

**Export Functionality**:
- Accepts filters: date range, user_id, receipt status, payment status
- Returns ZIP file with all matching receipts
- File names: `{user_name}_{month}_{year}_receipt.{ext}`

#### 2.3 Salary Payment Controller
**File**: `app/Http/Controllers/SalaryPaymentController.php`

Endpoints:
- `GET /api/salaries` - List salary payments (filtered by user, date range, paid status)
- `POST /api/salaries` - Create salary payment record (**amount is required**)
- `POST /api/salaries/{id}/receipt` - Upload salary receipt (**amount must be provided**)
- `GET /api/salaries/{id}/receipt/view` - View receipt (secure)
- `GET /api/salaries/{id}/receipt/download` - Download receipt (secure)
- `POST /api/salaries/bulk-mark-paid` - Bulk mark as paid
- `POST /api/salaries/{id}/mark-paid` - Mark single as paid
- `POST /api/salaries/{id}/mark-unpaid` - Mark as unpaid
- `PUT /api/salaries/{id}` - Update salary payment (amount, notes)
- `POST /api/salaries/export-receipts` - Export receipts as ZIP (filtered by date range, user, etc.)

**Authorization**: Financial role only

**Important**: 
- When uploading receipt, `amount` field is **REQUIRED**
- Amount will be used in expense dashboard calculations
- Validation: amount must be > 0

#### 2.4 Update Commission Model
**File**: `app/Models/Commission.php`

Add relationships:
- `receipt()` - HasOne CommissionReceipt
- `receiptDocument()` - HasOne Document (through receipt)

Add methods:
- `hasReceipt()` - Check if receipt exists
- `isPaid()` - Check if paid

#### 2.5 Create SalaryPayment Model
**File**: `app/Models/SalaryPayment.php`

Relationships:
- `user()` - BelongsTo User
- `receiptDocument()` - BelongsTo Document
- `paidBy()` - BelongsTo User (who marked as paid)
- `createdBy()` - BelongsTo User

Scopes:
- `paid()` - Filter paid salaries
- `unpaid()` - Filter unpaid salaries
- `forMonth($month, $year)` - Filter by month/year
- `forUser($userId)` - Filter by user

#### 2.6 Update CommissionReceipt Model
**File**: `app/Models/CommissionReceipt.php`

Add relationships:
- `document()` - BelongsTo Document
- `paidBy()` - BelongsTo User

Add methods:
- `isPaid()` - Check payment status
- `markAsPaid($userId)` - Mark as paid
- `markAsUnpaid()` - Mark as unpaid

### Phase 3: Frontend Implementation

#### 3.1 Enhance Commission Page (Consultants)
**File**: `resources/js/Pages/Comissoes/Consultor.jsx`

Updates:
- Add receipt upload button for each monthly summary
- **Date range filter** (month/year picker) - Filter commissions by date range
- Color coding: Green (has receipt), Yellow (no receipt), Gray (paid)
- Filter tabs: "Todos", "Com Recibo", "Sem Recibo", "Pagas"
- Receipt indicator icon/badge on each commission card
- Click to view/download receipt if exists
- **Export button**: Download all receipts for date range (ZIP)

**Component**: `resources/js/Components/Comissoes/ReceiptUploader.jsx`
- File upload component
- Drag & drop support
- Preview before upload
- Progress indicator

**Component**: `resources/js/Components/Comissoes/DateRangeFilter.jsx`
- Date range picker (start date, end date)
- Month/year quick select
- Apply/Clear buttons

#### 3.2 Create Financial Commissions Page
**File**: `resources/js/Pages/Comissoes/Financial.jsx`

Features:
- List all commissions (grouped by user or month)
- User filter dropdown/search
- **Date range filter** (start date, end date) - Default: current month
- Receipt status filter (All, With Receipt, Without Receipt, Paid, Unpaid)
- Bulk selection checkbox
- Bulk actions: "Mark as Paid", "Download Receipts"
- Individual actions: View receipt, Mark paid/unpaid
- **Export button**: Download all receipts for filtered results (ZIP)
- Color coding same as consultant view

**Component**: `resources/js/Components/Comissoes/FinancialCommissionList.jsx`
- Table/grid view of commissions
- Sortable columns
- Date range picker
- Bulk selection
- Action buttons
- Export receipts functionality

#### 3.3 Enhance Payments/Consultant Page
**File**: `resources/js/Pages/Payments/consultant.jsx`

Updates:
- Click on user card → Show commission management modal/page
- Show commission summary (total pending, paid, etc.)
- Date range filter (month/year picker)
- List commissions for selected user with filters
- Receipt upload/view/download
- Export button: Download all receipts for date range (ZIP)
- Color coding: Green (has receipt), Yellow (no receipt), Gray (paid)

**Component**: `resources/js/Components/Payments/ConsultantCommissionList.jsx`
- List commissions for selected user
- Date range filter (start date, end date)
- Filter by receipt status, payment status
- Receipt management (upload/view/download)
- Export receipts button (downloads ZIP)
- Bulk actions

#### 3.4 Enhance Payments/Internal Page (Salaries)
**File**: `resources/js/Pages/Payments/internal.jsx`

Updates:
- Click on user card → Show salary payment management modal/page
- Date range filter (month/year picker or date range)
- List salary payments with filters
- Upload salary receipt **WITH amount input** (required)
- Mark as paid/unpaid
- Bulk mark as paid
- Create new salary payment record
- Export button: Download all receipts for date range (ZIP)
- Color coding: Green (has receipt), Yellow (no receipt), Gray (paid)

**Component**: `resources/js/Components/Payments/SalaryPaymentList.jsx`
- Table of salary payments
- Date range filter (start date, end date)
- Filter by receipt status, payment status
- Receipt upload/management (with amount input)
- Payment status management
- Export receipts button (downloads ZIP)
- Bulk actions

**Component**: `resources/js/Components/Payments/CreateSalaryPayment.jsx`
- Form to create salary payment
- Month/year selector
- **Amount input (REQUIRED)** - Used for cost calculation
- Notes field
- Receipt upload (optional, but if uploaded, amount must be set)

**Component**: `resources/js/Components/Payments/SalaryReceiptUploader.jsx`
- File upload component
- **Amount input field (REQUIRED)** - Must be filled when uploading receipt
- Month/year selector
- Notes field
- Preview before upload

#### 3.5 Add "Comissões" to Financial Menu & Remove InvoiceReceipt Card
**File**: `resources/js/Components/Homepage/Responsibilities/FinancialDirectorResponsibilities.jsx`

Add:
```jsx
<DashboardCard
    title="Comissões"
    invertColors
    specificRoute="commissions.financial"
/>
```

Remove:
```jsx
// Remove this card since commissions will have receipts linked
<InvoiceReceiptAcademyCard 
    invertColors 
    onClick={`${route("coming-soon")}?feature=${encodeURIComponent("Fatura/Recibo (inscritos da academia)")}`}
/>
```

**Route**: Add to `routes/web.php`
```php
Route::get('/comissoes/financeira', [ComissoesController::class, 'financial'])->name('commissions.financial');
```

### Phase 4: Routes & Navigation

#### 4.1 Add Routes
**File**: `routes/web.php`

```php
// Commission Receipt Routes
Route::middleware(['auth'])->group(function () {
    Route::post('/api/commissions/{commission}/receipt', [CommissionReceiptController::class, 'upload']);
    Route::get('/api/commissions/{commission}/receipt/view', [CommissionReceiptController::class, 'view']);
    Route::get('/api/commissions/{commission}/receipt/download', [CommissionReceiptController::class, 'download']);
    Route::delete('/api/commissions/{commission}/receipt', [CommissionReceiptController::class, 'delete']);
    Route::post('/api/commissions/bulk-mark-paid', [CommissionReceiptController::class, 'bulkMarkPaid']);
    Route::post('/api/commissions/{commission}/mark-paid', [CommissionReceiptController::class, 'markPaid']);
    Route::post('/api/commissions/{commission}/mark-unpaid', [CommissionReceiptController::class, 'markUnpaid']);
    
    // Salary Payment Routes (Financial only)
    Route::middleware(['role:FinancialDirector'])->group(function () {
        Route::get('/api/salaries', [SalaryPaymentController::class, 'index']);
        Route::post('/api/salaries', [SalaryPaymentController::class, 'store']);
        Route::post('/api/salaries/{salary}/receipt', [SalaryPaymentController::class, 'uploadReceipt']);
        Route::get('/api/salaries/{salary}/receipt/view', [SalaryPaymentController::class, 'viewReceipt']);
        Route::get('/api/salaries/{salary}/receipt/download', [SalaryPaymentController::class, 'downloadReceipt']);
        Route::post('/api/salaries/bulk-mark-paid', [SalaryPaymentController::class, 'bulkMarkPaid']);
        Route::post('/api/salaries/{salary}/mark-paid', [SalaryPaymentController::class, 'markPaid']);
        Route::post('/api/salaries/{salary}/mark-unpaid', [SalaryPaymentController::class, 'markUnpaid']);
        Route::put('/api/salaries/{salary}', [SalaryPaymentController::class, 'update']);
    });
    
    // Financial Commissions Page
    Route::get('/comissoes/financeira', [ComissoesController::class, 'financial'])->name('commissions.financial');
});
```

### Phase 5: Update Controllers

#### 5.1 Update ComissoesController
**File**: `app/Http/Controllers/ComissoesController.php`

Add method:
```php
public function financial()
{
    // Get all commissions with receipt status
    // Filter by user if requested
    // Return Inertia render for Financial view
}
```

#### 5.2 Update PaymentsController
**File**: `app/Http/Controllers/PaymentsController.php`

Enhance `consultant()` method:
- Add commission data for each user
- Include receipt status counts
- Add date range support (optional query params)

Enhance `internal()` method:
- Add salary payment data for each user
- Include payment status counts
- Add date range support (optional query params)

#### 5.3 Update DashboardController
**File**: `app/Http/Controllers/DashboardController.php`

Enhance `payments()` method:
- Add date range filter support (query params: start_date, end_date)
- Update links to point to actual payment pages instead of `route("policies")`
- Link "Pagamentos de Comissões" → `route("commissions.financial")`
- Link "Pagamentos Grupo Interno" → `route("payments.internal")`

Enhance `expenses()` method:
- Add date range filter support (query params: start_date, end_date)
- **Include salary payments in expense calculations**
- Query `SalaryPayment` table and add to total expenses
- Update expense items to include salary payments category
- Update "Despesas Mais Caras" to include salary payments

**Cost Calculation Update**:
```php
// Current: Only commissions
$totalGastos = CommissionPolicy::whereHas('commission', ...)->sum('total_commission');

// Updated: Commissions + Salaries
$totalGastos = CommissionPolicy::whereHas('commission', ...)->sum('total_commission')
    + SalaryPayment::whereBetween('created_at', [$startDate, $endDate])->sum('amount');
```

### Phase 6: UI/UX Enhancements

#### 6.1 Color Coding System
- **Green**: Has receipt, ready for payment
- **Yellow**: No receipt, pending upload
- **Gray**: Paid
- **Red**: Overdue (if we add due dates)

#### 6.2 Filter Components
- Receipt status filter (dropdown/tabs)
- User filter (searchable dropdown)
- **Date range filter** (start date, end date picker) - **CRITICAL**
- Month/Year quick select
- Payment status filter

#### 6.3 Bulk Actions UI
- Checkbox selection
- Bulk action toolbar (appears when items selected)
- Confirmation dialog for bulk operations
- Progress indicator for bulk operations

#### 6.4 Export Functionality
- **Export Receipts Button** - Downloads ZIP file
- Export filtered results (respects date range, user filter, status filters)
- File naming convention: `{user_name}_{month}_{year}_receipt.{ext}`
- Progress indicator during ZIP creation
- Download notification

#### 6.5 Date Range Components
- **DateRangePicker** component (reusable)
- Support for:
  - Month/Year picker (quick select)
  - Start/End date picker (custom range)
  - Presets: "This Month", "Last Month", "This Year", "Last Year", "Custom"
- Apply/Clear buttons
- Visual indication of active filter

### Phase 7: Testing & Validation

#### 7.1 Unit Tests
- DocumentStorageService methods
- Commission receipt upload/download
- Salary payment CRUD operations
- Payment status updates

#### 7.2 Feature Tests
- Consultant can upload receipt for own commission
- Financial can view all receipts
- Financial can mark as paid
- Bulk operations work correctly
- Authorization checks

#### 7.3 Integration Tests
- End-to-end receipt upload flow
- Payment marking workflow
- Bulk operations

## Implementation Order

### Sprint 1: Foundation (Week 1)
1. ✅ Database migrations
2. ✅ Update DocumentStorageService
3. ✅ Create CommissionReceiptController (basic CRUD)
4. ✅ Update Commission model relationships

### Sprint 2: Commission Receipts (Week 2)
1. ✅ Frontend receipt upload component
2. ✅ Update consultant commission page
3. ✅ Add receipt indicators and filters
4. ✅ Receipt view/download functionality

### Sprint 3: Financial Commissions (Week 3)
1. ✅ Create financial commissions page
2. ✅ User filtering and search
3. ✅ Payment status management
4. ✅ Bulk mark as paid

### Sprint 4: Salary Payments (Week 4)
1. ✅ Create SalaryPayment model and controller
2. ✅ Enhance Payments/Internal page
3. ✅ Salary receipt upload
4. ✅ Salary payment management

### Sprint 5: Polish & Testing (Week 5)
1. ✅ UI/UX refinements
2. ✅ Error handling
3. ✅ Loading states
4. ✅ Testing and bug fixes

## Security Considerations

1. **Document Access Control**
   - Use same authorization as commission access
   - Financial role can view all, consultants only their own
   - Secure endpoints with middleware

2. **File Encryption**
   - All receipts encrypted at rest (like CC documents)
   - Private storage disk
   - Secure view/download endpoints

3. **Payment Authorization**
   - Only Financial role can mark as paid
   - Audit trail (paid_by, paid_at)
   - Cannot delete paid records (soft delete only)

4. **Data Validation**
   - File type validation (PDF, images)
   - File size limits
   - Commission/salary amount validation

## Important Implementation Notes

### Commission Status Flow
- **CRITICAL**: Commission status must update automatically when receipt is uploaded
- `pending-receipt` → Receipt uploaded → `pending-payment` (automatic)
- `pending-payment` → Financial marks paid → `paid` (requires receipt validation)
- Financial **cannot** mark as paid without receipt (enforce validation)

### Receipt Requirement for Payment
- **CRITICAL**: Receipt is necessary for financial to make payment
- Validation: Financial cannot mark commission as paid if no receipt exists
- UI: Disable "Mark as Paid" button if no receipt
- Error message: "Receipt required before marking as paid"

### Salary Payment Amount Requirement
- **CRITICAL**: When uploading salary receipt for Internos, the amount MUST be input
- Amount is used in expense dashboard calculations
- Validation: amount > 0, required field
- UI: Amount input field should be prominent and required

### Date Range Filters
- **CRITICAL**: All pages should support date range filtering
- Default: Current month
- Options: Month/Year picker OR Start/End date picker
- Apply to:
  - Commission listings
  - Salary payment listings
  - Dashboard calculations
  - Export functionality

### Export Functionality
- Export receipts as ZIP file
- Respects all active filters (date range, user, status)
- File naming: `{user_name}_{month}_{year}_receipt.{ext}`
- Progress indicator during ZIP creation
- Available on:
  - Financial commissions page
  - Consultant commissions page
  - Payments/Consultant page
  - Payments/Internal page

### Dashboard Updates
- **Dashboard Despesas**: Must include salary payments in expense calculations
- **Dashboard Pagamentos**: Update links to point to actual payment pages
- Both dashboards: Add date range filter support

### Homepage Cleanup
- Remove `InvoiceReceiptAcademyCard` component
- Commissions will handle receipts directly

## Future Enhancements (Post-MVP)

1. Email notifications when receipt uploaded
2. Payment reminders for overdue commissions
3. Export to Excel/PDF for financial reports
4. Payment history timeline
5. Integration with accounting software
6. Automated payment processing
7. Commission receipt templates
8. Multi-file upload support
9. Receipt OCR for automatic amount extraction
10. Bulk receipt upload

## Notes

- Reuse existing CC document handling pattern for consistency
- Maintain backward compatibility with existing commission_receipts data
- Consider adding indexes for performance on large datasets
- Add caching for frequently accessed commission lists
- Consider pagination for large commission lists

