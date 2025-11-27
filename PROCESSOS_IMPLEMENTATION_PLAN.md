# Processos Page - Implementation Plan

This document outlines all implementations needed to connect the processos pages to the database after the schema changes.

## Implementation Checklist

### Phase 1: Backend Controller & Routes

#### 1.1 Create ProcessManagementController

**File:** `app/Http/Controllers/ProcessManagementController.php`

**Methods needed:**

1. **`index()`** - Main processos page
   - Get stage counts (active stages only)
   - Get priority counts
   - Get issuer counts (only with pending processes)
   - Get completed status counts
   - Return to Inertia with all data

2. **`showByPriority($priority)`** - Priority listing page
   - Filter proposals by priority
   - Support search query
   - Return proposals with related data (creator, funding details, account holders)

3. **`showByStage($stage)`** - Stage listing page
   - Filter proposals by stage
   - Support search query
   - Return proposals with related data

4. **`showByIssuer($issuerId)`** - Issuer listing page
   - Filter proposals by creator_id
   - Support search query
   - Return proposals with related data

5. **`showCompleted($status)`** - Completed status page
   - Filter by completed stages: "Escriturado", "Cancelado", "Descontinuado"
   - Support search query
   - Return proposals with related data

6. **`showDetail($processId)`** - Detail page
   - Get full proposal with all relationships
   - Get stage/priority history (if tracking implemented)
   - Return to Inertia

7. **`updatePriority(Request $request, $id)`** - Update priority (drag-and-drop)
   - Validate priority value
   - Update proposal priority
   - Return success response

8. **`updateStage(Request $request, $id)`** - Update stage (drag-and-drop)
   - Validate stage value
   - Update proposal stage
   - **Auto-assign process number if leaving "Novo" stage and number is null**
   - Return success response

9. **`updateStageFromDetail(Request $request, $id)`** - Update stage from detail page
   - Similar to updateStage but with notes/description
   - Track in history if implemented

10. **`updateAccountHolder(Request $request, $proposalId, $holderId)`** - Update account holder info
    - Update email and phone_number
    - Validate email format
    - Return updated holder data

11. **`uploadDocument(Request $request, $proposalId, $holderId?)`** - Upload document
    - Handle file upload
    - Store in documents table
    - Link to proposal or account holder
    - Return document info

12. **`deleteDocument($documentId)`** - Delete document
    - Remove file from storage
    - Delete from database

13. **`updateProcessNotes(Request $request, $id)`** - Update process notes
    - Save notes to proposal or funding_proposal
    - Track update timestamp

14. **`updateFundingDetails(Request $request, $id)`** - Update funding details
    - Update: financing_type, notes, down_payment, loan_capital
    - May require new fields in funding_proposals table

15. **`updateSimulationMap(Request $request, $id)`** - Update simulation map data
    - Save expenses and rates for each bank
    - May require new table: `funding_simulation_maps`

**Data Structure for Proposals:**
```php
[
    'id' => $proposal->id,
    'processId' => $proposal->number ?? $proposal->id, // Use number or fallback to id
    'clientName' => $proposal->proposalDetails->accountHolders->first()->name ?? 'N/A',
    'gcNumber' => $proposal->number ?? 'N/A', // Process number
    'submittedBy' => $proposal->creator->name,
    'stage' => $proposal->stage,
    'priority' => $proposal->priority,
    'requestedCapital' => $proposal->proposalDetails->requested_capital ?? null,
]
```

#### 1.2 Update Routes

**File:** `routes/web.php`

Replace closures with controller methods:

```php
Route::get('/processos', [ProcessManagementController::class, 'index'])->name('processes');

Route::group(['prefix' => 'processos'], function () {
    Route::get('/prioridade/{priority}', [ProcessManagementController::class, 'showByPriority'])
        ->name('process.priority');
    
    Route::get('/etapa/{stage}', [ProcessManagementController::class, 'showByStage'])
        ->name('process.stage');
    
    Route::get('/concluidos/{status}', [ProcessManagementController::class, 'showCompleted'])
        ->name('process.completed');
    
    Route::get('/emissor/{issuer}', [ProcessManagementController::class, 'showByIssuer'])
        ->name('process.issuer');
    
    Route::get('/detalhe/{processId}', [ProcessManagementController::class, 'showDetail'])
        ->name('process.detail');
    
    // API endpoints for drag-and-drop
    Route::patch('/{id}/priority', [ProcessManagementController::class, 'updatePriority'])
        ->name('process.update-priority');
    
    Route::patch('/{id}/stage', [ProcessManagementController::class, 'updateStage'])
        ->name('process.update-stage');
    
    Route::patch('/{id}/stage-detail', [ProcessManagementController::class, 'updateStageFromDetail'])
        ->name('process.update-stage-detail');
    
    // Detail page updates
    Route::patch('/{proposalId}/holder/{holderId}', [ProcessManagementController::class, 'updateAccountHolder'])
        ->name('process.update-holder');
    
    Route::post('/{proposalId}/documents', [ProcessManagementController::class, 'uploadDocument'])
        ->name('process.upload-document');
    
    Route::delete('/documents/{documentId}', [ProcessManagementController::class, 'deleteDocument'])
        ->name('process.delete-document');
    
    Route::patch('/{id}/notes', [ProcessManagementController::class, 'updateProcessNotes'])
        ->name('process.update-notes');
    
    Route::patch('/{id}/funding-details', [ProcessManagementController::class, 'updateFundingDetails'])
        ->name('process.update-funding-details');
    
    Route::patch('/{id}/simulation-map', [ProcessManagementController::class, 'updateSimulationMap'])
        ->name('process.update-simulation-map');
});
```

#### 1.3 Process Number Auto-Assignment Logic

**Location:** In `updateStage()` method

**Logic:**
```php
// If stage is changing from "Novo" to something else AND number is null
if ($proposal->stage === 'Novo' && $newStage !== 'Novo' && !$proposal->number) {
    $proposal->number = $this->generateProposalNumber();
}
```

**Helper method:**
```php
private function generateProposalNumber()
{
    $month = Carbon::now()->format('m');
    $prefix = "LFS." . $month . ".";
    $lastProposal = Proposal::where('number', 'like', $prefix . '%')
        ->orderByRaw("CAST(SUBSTRING_INDEX(number, '.', -1) AS UNSIGNED) DESC")
        ->first();

    $nextNumber = 1;
    if ($lastProposal) {
        $lastNumber = (int) Str::afterLast($lastProposal->number, '.');
        $nextNumber = $lastNumber + 1;
    }

    $nextNumberFormat = str_pad($nextNumber, 3, '0', STR_PAD_LEFT);
    return $prefix . $nextNumberFormat;
}
```

### Phase 2: Frontend Updates

#### 2.1 Index Page (`ProcessManagement/Index.jsx`)

**Changes:**
- Remove dummy data
- Use props from backend: `stages`, `priorities`, `issuers`, `completed`
- Display real counts

**Expected Props:**
```javascript
{
    auth: { user },
    stages: [
        { label: "Novo", count: 3 },
        { label: "RGPD Submetido", count: 12 },
        // ...
    ],
    priorities: {
        alta: 5,
        media: 10,
        baixa: 3
    },
    issuers: [
        { id: 1, name: "João Silva", count: 10 },
        // ...
    ],
    completed: {
        escriturados: 15,
        descontinuados: 8,
        cancelados: 5
    }
}
```

#### 2.2 Priority Page (`ProcessManagement/Priority.jsx`)

**Changes:**
- Remove dummy consultant data
- Use props from backend: `proposals`, `priority`
- Connect drag-and-drop to API endpoint
- Handle search with backend filtering

**Expected Props:**
```javascript
{
    auth: { user },
    priority: "alta",
    proposals: [
        {
            id: 1,
            processId: "12345678",
            clientName: "Ana Rodrigues",
            gcNumber: "LFS.04.001",
            submittedBy: "João Silva",
            stage: "Documentos Submetidos",
            priority: "alta"
        },
        // ...
    ]
}
```

**Drag-and-Drop Implementation:**
- On drop, call `router.patch(route('process.update-priority', { id }), { priority: newPriority })`
- Optimistic update in UI
- Handle errors

#### 2.3 Stage Page (`ProcessManagement/Stage.jsx`)

**Changes:**
- Remove dummy consultant data
- Use props from backend: `proposals`, `stage`
- Connect drag-and-drop to API endpoint
- Handle search

**Expected Props:** Same as Priority page

**Drag-and-Drop Implementation:**
- On drop, call `router.patch(route('process.update-stage', { id }), { stage: newStage })`
- Optimistic update
- Handle process number assignment (should be automatic from backend)

#### 2.4 Issuer Page (`ProcessManagement/Issuer.jsx`)

**Changes:**
- Remove dummy consultant data
- Use props: `proposals`, `issuer` (user object)
- Connect drag-and-drop
- Handle search

**Expected Props:**
```javascript
{
    auth: { user },
    issuer: {
        id: 1,
        name: "João Silva"
    },
    proposals: [ /* same structure as Priority */ ]
}
```

#### 2.5 Completed Page (`ProcessManagement/Completed.jsx`)

**Changes:**
- Remove dummy consultant data
- Use props: `proposals`, `status`
- Map status to stage values: "escriturados" → "Escriturado", etc.
- Connect drag-and-drop

#### 2.6 Detail Page (`ProcessManagement/Detail.jsx`)

**Changes:**
- Remove dummy data
- Use props: `proposal` (full proposal object)
- Connect stage/priority updates
- Show real proposal details

**Expected Props:**
```javascript
{
    auth: { user },
    processId: "12345678",
    proposal: {
        id: 1,
        number: "LFS.04.001",
        stage: "Documentos Submetidos",
        priority: "alta",
        creator: {
            id: 1,
            name: "João Silva",
            email: "...",
            phone: "..."
        },
        supervisor: {
            id: 2,
            name: "Maria Santos",
            // ...
        },
        fundingProposal: {
            requested_capital: 150000,
            accountHolders: [
                {
                    name: "Ana Rodrigues",
                    email: "...",
                    phone: "..."
                },
                // ...
            ]
        },
        // ... other details
    },
    from: "stage",
    filter: "Documentos Submetidos"
}
```

**Stage Update:**
- On stage change, call `router.patch(route('process.update-stage-detail', { id }), { stage, notes })`
- Show success/error feedback

#### 2.7 Detail Page Updates (`ProcessManagement/Detail.jsx`)

**Changes:**
- Connect account holder edit to API
- Connect document upload to API
- Connect process notes save to API
- Connect funding details save to API
- Connect simulation map save to API
- Show real data from backend

**Account Holder Update:**
```javascript
// On save button click
router.patch(route('process.update-holder', { 
    proposalId: proposal.id, 
    holderId: holder.id 
}), {
    email: emailValue,
    phone: phoneValue
});
```

**Document Upload:**
```javascript
// On file selection
router.post(route('process.upload-document', { proposalId: proposal.id }), {
    file: selectedFile,
    holderId: holderId, // optional
    documentType: 'other'
}, {
    forceFormData: true,
    preserveScroll: true
});
```

**Process Notes:**
```javascript
// On save
router.patch(route('process.update-notes', { id: proposal.id }), {
    notes: notesValue
});
```

**Funding Details:**
```javascript
// On save
router.patch(route('process.update-funding-details', { id: proposal.id }), {
    financingType: formData.financingType,
    notes: formData.notes,
    downPayment: formData.downPayment,
    loanCapital: formData.loanCapital
});
```

**Simulation Map:**
```javascript
// On save (or auto-save on change)
router.patch(route('process.update-simulation-map', { id: proposal.id }), {
    expenses: expensesData,
    rates: ratesData,
    banks: banksArray
});
```

#### 2.8 Side Menu Component (`ProcessManagementSideMenu.jsx`)

**Changes:**
- Use real counts from props
- Update counts after drag-and-drop (via Inertia reload or optimistic update)

### Phase 3: Query Optimization

#### 3.1 Eager Loading

**In Controller methods, always eager load:**
```php
Proposal::with([
    'creator',
    'proposalDetails.accountHolders',
    'proposalDetails' => function($query) {
        $query->where('proposal_id', '=', $proposal->id);
    }
])
->where('business_sector_id', 2) // Only funding proposals
```

#### 3.2 Indexes

**Ensure indexes exist on:**
- `proposals.priority`
- `proposals.stage`
- `proposals.creator_id`
- `proposals.business_sector_id`
- Composite: `(business_sector_id, stage)`
- Composite: `(business_sector_id, priority)`

### Phase 4: Database Schema Additions (If Needed)

### 4.1 Add Fields to funding_proposals Table

**Migration:** `add_details_to_funding_proposals_table.php`

```php
Schema::table('funding_proposals', function (Blueprint $table) {
    $table->string('financing_type')->nullable()->after('requested_capital');
    $table->text('notes')->nullable()->after('financing_type');
    $table->decimal('down_payment', 10, 4)->nullable()->after('notes');
    $table->decimal('loan_capital', 10, 4)->nullable()->after('down_payment');
});
```

**Rationale:**
- Store financing type, notes, down payment, loan capital
- Currently not in database, needed for detail page

### 4.2 Add Notes Field to proposals Table (Alternative)

**If process notes should be on proposal level:**

```php
Schema::table('proposals', function (Blueprint $table) {
    $table->text('process_notes')->nullable()->after('stage');
    $table->timestamp('process_notes_updated_at')->nullable();
});
```

### 4.3 Create funding_simulation_maps Table

**Migration:** `create_funding_simulation_maps_table.php`

```php
Schema::create('funding_simulation_maps', function (Blueprint $table) {
    $table->id();
    $table->foreignIdFor(Proposal::class)->constrained()->onDelete('cascade');
    $table->string('bank_name'); // CGD, BPI, SANTANDER, etc.
    
    // Expenses
    $table->string('mensalidade')->nullable();
    $table->string('duracao')->nullable();
    $table->string('seguro_vida')->nullable();
    $table->string('multirriscos')->nullable();
    $table->string('outras_obrigacoes')->nullable();
    $table->string('custos_operacao')->nullable();
    $table->string('despesas_totais')->nullable();
    
    // Rates
    $table->string('spread')->nullable();
    $table->string('euribor')->nullable();
    
    $table->timestamps();
    
    $table->unique(['proposal_id', 'bank_name']);
});
```

**Alternative:** Store as JSON in funding_proposals table (simpler but less queryable)

### 4.4 Link Documents to Proposals

**Migration:** `add_proposal_id_to_documents_table.php`

```php
Schema::table('documents', function (Blueprint $table) {
    $table->foreignIdFor(Proposal::class)->nullable()->constrained()->onDelete('cascade');
    $table->foreignIdFor(AccountHolder::class)->nullable()->constrained()->onDelete('cascade');
    $table->string('document_type')->nullable(); // e.g., "identity", "income", "other"
});
```

**Rationale:**
- Documents can belong to proposal (general) or account holder (specific)
- Track document type for organization

## Phase 5: Data Transformation Helpers

#### 4.1 Proposal Resource/Transformer

**File:** `app/Http/Resources/ProcessProposalResource.php` (optional, or use array in controller)

**Transform proposal to frontend format:**
```php
public function toArray($request)
{
    return [
        'id' => $this->id,
        'processId' => $this->number ?? (string)$this->id,
        'clientName' => $this->getClientName(),
        'gcNumber' => $this->number ?? 'N/A',
        'submittedBy' => $this->creator->name,
        'stage' => $this->stage,
        'priority' => $this->priority,
        'requestedCapital' => $this->proposalDetails->requested_capital ?? null,
    ];
}

private function getClientName()
{
    $firstHolder = $this->proposalDetails
        ->accountHolders
        ->where('first_holder', true)
        ->first();
    
    return $firstHolder ? $firstHolder->name : 'N/A';
}
```

### Phase 6: Search Functionality

#### 5.1 Backend Search

**In controller methods, add search filter:**
```php
if ($request->has('search') && $request->search) {
    $query->where(function($q) use ($request) {
        $q->whereHas('proposalDetails.accountHolders', function($holderQuery) use ($request) {
            $holderQuery->where('name', 'like', '%' . $request->search . '%');
        })
        ->orWhere('number', 'like', '%' . $request->search . '%')
        ->orWhere('id', 'like', '%' . $request->search . '%');
    });
}
```

#### 5.2 Frontend Search

**Already implemented in components, just needs to work with backend:**
- Search input sends query parameter
- Backend filters results
- Frontend displays filtered results

### Phase 7: Error Handling & Validation

#### 6.1 Validation Rules

**In controller update methods:**
```php
$validated = $request->validate([
    'priority' => 'required|in:alta,media,baixa',
    'stage' => 'required|string|in:Novo,RGPD Submetido,Documentos Submetidos,Simulação de Bancos Enviada,Banco Selecionado,Crédito Aprovado,Escrituras Agendada,Escriturado,Cancelado,Descontinuado',
    'notes' => 'nullable|string|max:1000',
]);
```

#### 6.2 Error Responses

**Return JSON for API calls:**
```php
return response()->json([
    'success' => true,
    'message' => 'Priority updated successfully'
]);
```

**Or use Inertia redirect with flash message:**
```php
return redirect()->back()->with('success', 'Stage updated successfully');
```

### Phase 8: Testing Checklist

#### 7.1 Backend Tests
- [ ] Index page returns correct counts
- [ ] Priority filter works correctly
- [ ] Stage filter works correctly
- [ ] Issuer filter works correctly
- [ ] Completed status filter works correctly
- [ ] Search functionality works
- [ ] Priority update works
- [ ] Stage update works
- [ ] Process number auto-assignment works
- [ ] Detail page loads correctly

#### 7.2 Frontend Tests
- [ ] All pages load without errors
- [ ] Drag-and-drop updates priority
- [ ] Drag-and-drop updates stage
- [ ] Process number appears after stage change
- [ ] Search filters results
- [ ] Navigation between pages works
- [ ] Detail page shows all information
- [ ] Mobile menu works

### Phase 9: Migration & Deployment

#### 8.1 Data Migration
- [ ] Run migration to add priority and stage fields
- [ ] Set default priority to 'media' for existing proposals
- [ ] Map existing statuses to stages (if needed)
- [ ] Verify no data loss

#### 8.2 Deployment Steps
1. Run database migrations
2. Deploy backend code
3. Deploy frontend code
4. Test in staging
5. Deploy to production
6. Monitor for errors

## Implementation Order

1. **Database migrations** (priority, stage fields, indexes)
2. **Backend controller** (all methods)
3. **Update routes** (use controller instead of closures)
4. **Frontend Index page** (connect to real data)
5. **Frontend listing pages** (Priority, Stage, Issuer, Completed)
6. **Frontend Detail page** (connect to real data)
7. **Drag-and-drop API integration** (all pages)
8. **Search functionality** (backend + frontend)
9. **Process number auto-assignment** (test thoroughly)
10. **Testing & bug fixes**

## Key Implementation Notes

1. **Process Number Format:** Always use "LFS.{month}.{number}" format
2. **Stage Values:** Must match UI exactly (case-sensitive)
3. **Priority Values:** Must be lowercase: "alta", "media", "baixa"
4. **Only Funding Proposals:** Always filter `business_sector_id = 2`
5. **Eager Loading:** Always load relationships to avoid N+1 queries
6. **Search:** Support searching by client name, process number, or GC number
7. **Pagination:** Consider adding pagination if lists get long (not in initial implementation)

## API Endpoints Summary

| Method | Route | Purpose |
|--------|-------|---------|
| GET | `/processos` | Index page with counts |
| GET | `/processos/prioridade/{priority}` | List by priority |
| GET | `/processos/etapa/{stage}` | List by stage |
| GET | `/processos/emissor/{issuer}` | List by issuer |
| GET | `/processos/concluidos/{status}` | List completed |
| GET | `/processos/detalhe/{id}` | Show detail |
| PATCH | `/processos/{id}/priority` | Update priority |
| PATCH | `/processos/{id}/stage` | Update stage (drag-drop) |
| PATCH | `/processos/{id}/stage-detail` | Update stage (detail page) |
| PATCH | `/processos/{proposalId}/holder/{holderId}` | Update account holder |
| POST | `/processos/{proposalId}/documents` | Upload document |
| DELETE | `/processos/documents/{documentId}` | Delete document |
| PATCH | `/processos/{id}/notes` | Update process notes |
| PATCH | `/processos/{id}/funding-details` | Update funding details |
| PATCH | `/processos/{id}/simulation-map` | Update simulation map |

