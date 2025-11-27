# Processos Page - Database Structure Review

## Executive Summary

This document reviews the current database structure and identifies required changes to support the Processos page functionality for CreditManager role. The page allows viewing and managing funding proposals by priority, stage, issuer, and completed status.

**Key Decision:** Stage will **replace** status as the primary workflow field. The UI stages are the source of truth.

## Current State Analysis

### Current Database Structure

**Tables:**
- `proposals` - Main proposal table
  - `id`
  - `business_sector_id` (2 = Fundings)
  - `proposal_status_id` (FK to proposal_statuses) - **Will be replaced by `stage`**
  - `creator_id` (FK to users - the consultant who created it)
  - `number` (nullable - process number like "LFS.04.001")
  - `timestamps`

- `funding_proposals` - Funding-specific details
  - `id`
  - `proposal_id` (FK to proposals)
  - `requested_capital`
  - `timestamps`

- `proposal_statuses` - Status definitions (legacy, may be kept for backward compatibility)
  - `id`
  - `name` (e.g., "Pendente de Validação")
  - `slug` (e.g., "funding-pending-validation")
  - `business_sector_id` (FK to business_sectors)

**Note:** Current status system exists but will be replaced by stage-based workflow. Existing statuses can be kept for backward compatibility but won't be used in the new processos page.

### UI Requirements (Source of Truth)

**Active Stages (Etapas) shown in UI:**
1. "Novo" - New proposals (default when created)
2. "RGPD Submetido" - RGPD submitted
3. "Documentos Submetidos" - Documents submitted
4. "Simulação de Bancos Enviada" - Bank simulation sent
5. "Banco Selecionado" - Bank selected
6. "Crédito Aprovado" - Credit approved
7. "Escrituras Agendada" - Deed scheduled

**Completed Stages:**
- "Escriturado" - Completed/Deeded
- "Cancelado" - Cancelled
- "Descontinuado" - Discontinued

**Priorities:**
- "alta" (High)
- "media" (Medium) - Default
- "baixa" (Low)

**Other Features:**
- Filter by issuer (creator/consultant who submitted)
- Drag and drop to change priority
- Drag and drop to change stage
- Process number auto-assignment (format: "LFS.{month}.{number}" e.g., "LFS.04.001")

## Required Database Changes

### 1. Add Priority Field to Proposals Table

**Migration:** `add_priority_to_proposals_table.php`

```php
Schema::table('proposals', function (Blueprint $table) {
    $table->enum('priority', ['alta', 'media', 'baixa'])
          ->default('media')
          ->after('number');
});
```

**Rationale:**
- Priority is a property of the proposal itself
- Needed for filtering and sorting by priority
- Default to "media" for existing records
- Manual assignment only (via drag-and-drop)

### 2. Add Stage Field to Proposals Table (Replaces Status)

**Migration:** `add_stage_to_proposals_table.php`

```php
Schema::table('proposals', function (Blueprint $table) {
    $table->string('stage')->default('Novo')->after('priority');
});
```

**Rationale:**
- **Stage replaces status** as the primary workflow field
- UI stages are the source of truth
- Default to "Novo" for new proposals
- Needed for drag-and-drop stage changes

**Stage Values (from UI):**
- Active: "Novo", "RGPD Submetido", "Documentos Submetidos", "Simulação de Bancos Enviada", "Banco Selecionado", "Crédito Aprovado", "Escrituras Agendada"
- Completed: "Escriturado", "Cancelado", "Descontinuado"

**Note:** `proposal_status_id` can remain for backward compatibility but won't be used in processos page.

### 3. Process Number Auto-Assignment

**Implementation:** Update proposal creation/update logic

**Current Format:** `"LFS.{month}.{number}"` (e.g., "LFS.04.001")
- Month: Current month (2 digits)
- Number: 3-digit padded sequential number

**Logic (from `generateProposalNumber` method):**
1. Get current month: `Carbon::now()->format('m')`
2. Create prefix: `"LFS." . $month . "."`
3. Find last proposal with same prefix
4. Increment number, pad to 3 digits
5. Return: `"LFS.04.001"`, `"LFS.04.002"`, etc.

**When to Auto-Assign:**
- Option A: When stage changes from "Novo" to any other stage
- Option B: When first accessed by CreditManager
- **Recommendation:** Option A - assign when leaving "Novo" stage

### 4. Add Indexes for Performance

**Migration:** `add_indexes_to_proposals_table.php`

```php
Schema::table('proposals', function (Blueprint $table) {
    $table->index('priority');
    $table->index('stage');
    $table->index('creator_id'); // For issuer filtering
    $table->index(['business_sector_id', 'proposal_status_id']); // Composite for common queries
});
```

**Rationale:**
- Improve query performance for filtering
- Essential for listing pages with many proposals

## Data Migration Strategy

### For Existing Proposals

1. **Priority Migration:**
   - Set all existing proposals to `priority = 'media'` (default)
   - Manual assignment only going forward

2. **Stage Migration:**
   - Since we're replacing status with stage, map existing `proposal_status_id` to stage:
     - `funding-pending-validation` → "Novo" (default for new)
     - `funding-pending-documentation` → "Documentos Submetidos"
     - `funding-pending-acceptance` → "RGPD Submetido" (or appropriate)
     - `funding-pending-approval` → "Crédito Aprovado"
     - `funding-pending-evaluation` → "Simulação de Bancos Enviada"
     - `funding-pending-document-signing` → "Banco Selecionado"
     - `funding-pending-deed` → "Escrituras Agendada"
     - `funding-deeded` → "Escriturado"
     - `funding-discontinued` → "Descontinuado"
   - **Note:** Any proposals without clear mapping default to "Novo"

3. **Process Number:**
   - Auto-assign to existing proposals that don't have a number when they leave "Novo" stage
   - Or assign immediately during migration if they're past "Novo"

## Implementation Considerations

### Stage as Primary Workflow Field

**Decision:** Stage replaces status for processos page
- `proposal_status_id` remains in DB for backward compatibility
- New processos page uses `stage` field exclusively
- Old review page can continue using status if needed during transition

### Priority Assignment

**Decision:** Manual only
- CreditManager assigns via drag-and-drop
- Default to "media" for new proposals
- No automatic rules needed initially

### Stage Progression

**Decision:** Free movement
- CreditManager can move proposals to any stage
- No sequential enforcement
- Can add validation later if business rules require it

### Process Number Assignment

**Decision:** Auto-assign when leaving "Novo" stage
- Format: "LFS.{month}.{number}" (e.g., "LFS.04.001")
- Use existing `generateProposalNumber()` logic
- Assign automatically when stage changes from "Novo" to any other stage
- Can also be manually triggered if needed

## API/Backend Changes Required

### New Endpoints Needed

1. **GET /api/processos** - List all processes with filters
   - Query params: `priority`, `stage`, `issuer`, `status`, `search`
   - Returns: paginated list of proposals

2. **GET /api/processos/stages** - Get stage counts
   - Returns: `[{ stage: "Novo", count: 3 }, ...]`

3. **GET /api/processos/priorities** - Get priority counts
   - Returns: `[{ priority: "alta", count: 5 }, ...]`

4. **GET /api/processos/issuers** - Get issuers with pending counts
   - Returns: `[{ name: "João Silva", count: 10 }, ...]`

5. **PATCH /api/processos/{id}/priority** - Update priority
   - Body: `{ priority: "alta" }`

6. **PATCH /api/processos/{id}/stage** - Update stage
   - Body: `{ stage: "Documentos Submetidos" }`

7. **PATCH /api/processos/{id}/status** - Update status (existing, may need modification)
   - Body: `{ status_id: 5, notes: "..." }`

### Controller Updates

- Create `ProcessManagementController` or extend `ProposalsController`
- Add methods for:
  - Listing with filters
  - Updating priority
  - Updating stage
  - Getting counts/statistics

## Frontend Integration Points

### Data Flow

1. **Index Page (`/processos`)**
   - Fetch stage counts
   - Fetch priority counts
   - Fetch issuer counts
   - Fetch completed status counts

2. **Listing Pages (`/processos/prioridade/{priority}`, etc.)**
   - Fetch proposals filtered by view type
   - Support search
   - Handle drag-and-drop updates

3. **Detail Page (`/processos/detalhe/{id}`)**
   - Fetch full proposal details
   - Allow stage/priority/status updates
   - Show history

### State Management

- Use Inertia.js props for initial data
- Use Inertia router for navigation
- Handle drag-and-drop with optimistic updates + API calls

## Testing Considerations

1. **Unit Tests:**
   - Priority enum validation
   - Stage string validation
   - Status to stage mapping logic

2. **Integration Tests:**
   - Create proposal → appears in "Novo" stage
   - Update priority → reflects in filtered views
   - Update stage → reflects in stage counts
   - Drag-and-drop → updates database

3. **Data Migration Tests:**
   - Existing proposals get default priority
   - Existing proposals get correct stage mapping
   - No data loss during migration

## Risks and Mitigations

### Risk 1: Data Loss During Migration
- **Mitigation:** Backup database before migration
- **Mitigation:** Test migration on staging first

### Risk 2: Incorrect Stage Mapping
- **Mitigation:** Review mapping with business stakeholders
- **Mitigation:** Allow manual correction after migration

### Risk 3: Performance Issues
- **Mitigation:** Add indexes as specified
- **Mitigation:** Implement pagination
- **Mitigation:** Cache counts if needed

### Risk 4: Status/Stage Confusion
- **Mitigation:** Clear documentation
- **Mitigation:** UI clearly shows both
- **Mitigation:** Training for users

## Recommended Implementation Order

1. ✅ Add `priority` field to proposals
2. ✅ Add `stage` field to proposals
3. ✅ Add cancelled status
4. ✅ Create indexes
5. ✅ Migrate existing data
6. ✅ Create API endpoints
7. ✅ Update frontend to use real data
8. ✅ Implement drag-and-drop backend
9. ✅ Testing and refinement

## Implementation Details

### Stage Values (Enum-like, stored as string)

**Active Stages:**
- "Novo" (default for new proposals)
- "RGPD Submetido"
- "Documentos Submetidos"
- "Simulação de Bancos Enviada"
- "Banco Selecionado"
- "Crédito Aprovado"
- "Escrituras Agendada"

**Completed Stages:**
- "Escriturado"
- "Cancelado"
- "Descontinuado"

### Process Number Generation

**Format:** `"LFS.{month}.{number}"`
- Example: "LFS.04.001", "LFS.04.002", "LFS.05.001"
- Month: 2-digit current month (01-12)
- Number: 3-digit padded sequential (001, 002, ...)

**Implementation:**
- Use existing `generateProposalNumber()` method
- Auto-trigger when stage changes from "Novo"
- Can be manually triggered via button if needed

### History Tracking

**Option:** Extend `proposal_status_histories` table or create new table
- Track stage changes
- Track priority changes (optional)
- Keep user and timestamp
- Add notes/description

**Recommendation:** Extend existing table with `stage` field, or create `proposal_stage_histories` table

## Summary

**Required Changes:**
1. ✅ Add `priority` enum field to `proposals` (default: 'media')
2. ✅ Add `stage` string field to `proposals` (default: 'Novo', replaces status)
3. ✅ Add indexes for performance
4. ✅ Implement auto-assignment of process number when leaving "Novo" stage
5. ✅ Migrate existing proposals to use stage field

**Implementation Notes:**
- Stage replaces status as primary workflow field
- UI stages are source of truth
- Priority: manual only (drag-and-drop)
- Process number: auto-assigned when stage changes from "Novo"
- `proposal_status_id` kept for backward compatibility but not used in processos page

**Estimated Impact:**
- **Database:** 2 new fields (`priority`, `stage`), indexes
- **Backend:** New controller methods, stage-based queries, auto-number assignment
- **Frontend:** Connect to real data, implement drag-and-drop API calls
- **Migration:** One-time data migration (priority default, status→stage mapping)

