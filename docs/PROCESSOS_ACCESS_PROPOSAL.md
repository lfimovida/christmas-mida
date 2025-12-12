# PROCESSOS Page Access Control - Solution Proposal

## Overview
Extend access to the PROCESSOS page (currently only accessible to CreditManager and CEO) to include:
1. **Consultants** - Can see only their own processos
2. **Roles that can sell credits** (TeamDirector/DE, JuniorDistrictDirector/DDJ, Coordinator, etc.) - Can see their own processos + their team's processos

## Current State

### Access Control
- **Current roles with access**: `CreditManager`, `CEO`
- **Location**: `ProcessManagementController::checkAccess()` method
- **Current behavior**: Shows all funding proposals (business_sector_id = 2)

### Team Visibility Pattern (from Performance Analysis)
The codebase already has a pattern for team visibility:
- `User::getTeamMembers()` - Returns team members based on role hierarchy
- `User::getAllSubordinates()` - Returns all subordinates recursively
- Used in `PerformanceAnalysisController` to show team data

### Roles Hierarchy
- **Consultant** - No subordinates
- **TeamDirector (DE)** - Sees their Consultants
- **JuniorDistrictDirector (DDJ)** - Sees their Team Directors + their Consultants
- **Coordinator** - Sees everyone under them
- **NationalCoordinator** - Sees everyone under them
- **CEO** - Sees everything (already has access)

## Proposed Solution

### 1. Access Control Changes

#### Backend (`ProcessManagementController.php`)

**Update `checkAccess()` method:**
```php
private function checkAccess(): void
{
    $user_role = Auth::user()->getRoleNames()->first();
    $allowedRoles = [
        'CreditManager', 
        'CEO',
        'Consultant',
        'TeamDirector',
        'JuniorDistrictDirector',
        'Coordinator',
        'NationalCoordinator',
        'OperationsDirector' // If they should have access
    ];
    
    if (!in_array($user_role, $allowedRoles)) {
        abort(404);
    }
}
```

**Add new method to filter proposals by user role:**
```php
/**
 * Get proposals query filtered by user role and team visibility
 */
private function getFilteredProposalsQuery()
{
    $user = Auth::user();
    $user_role = $user->getRoleNames()->first();
    
    $baseQuery = Proposal::where('business_sector_id', 2);
    
    // CreditManager and CEO see everything
    if (in_array($user_role, ['CreditManager', 'CEO'])) {
        return $baseQuery;
    }
    
    // Consultant sees only their own processos
    if ($user_role === 'Consultant') {
        return $baseQuery->where('creator_id', $user->id);
    }
    
    // Other roles (DE, DDJ, Coordinator, etc.) see their own + team's processos
    $teamMemberIds = $user->getTeamMembers()->pluck('id')->toArray();
    $teamMemberIds[] = $user->id; // Include themselves
    
    return $baseQuery->whereIn('creator_id', $teamMemberIds);
}
```

**Update all methods that query proposals:**
- `index()` - Filter counts by team visibility
- `showByPriority()` - Filter proposals
- `showByStage()` - Filter proposals
- `showByIssuer()` - Filter issuers and proposals
- `showCompleted()` - Filter completed proposals
- `showDetail()` - Check access to individual processo
- `getSideMenuData()` - Filter side menu counts

### 2. Edit Permissions

#### Consultant Limitations
Consultants should have **limited editing capabilities**:

**Allowed:**
- ✅ View their own processos
- ✅ Add process notes/comments
- ✅ Upload documents
- ✅ Update account holder contact info (email, phone)
- ✅ Update some funding details (notes, possibly financing_type)

**Restricted:**
- ❌ Change stage (only CreditManager/CEO can advance stages)
- ❌ Change priority
- ❌ Change pending side
- ❌ Update simulation maps
- ❌ Delete documents (or only delete their own uploaded documents)
- ❌ Create new processos (or allow creation but with restrictions)

#### Team Roles (DE, DDJ, Coordinator) Permissions
These roles should have **more permissions** than consultants but less than CreditManager:

**Allowed:**
- ✅ View their own + team's processos
- ✅ Add process notes/comments
- ✅ Upload documents
- ✅ Update account holder contact info
- ✅ Update funding details
- ✅ Change priority (for their own processos)
- ✅ Change pending side (for their own processos)
- ✅ Possibly change stage (with restrictions - e.g., can't mark as "Escriturado")

**Restricted:**
- ❌ Change stage to final states (Escriturado, Cancelado, Descontinuado) - only CreditManager/CEO
- ❌ Update simulation maps (or allow with restrictions)
- ❌ Create new processos (or allow creation)

### 3. Implementation Details

#### Backend Changes

**1. Update `ProcessManagementController`:**
- Modify `checkAccess()` to allow new roles
- Add `getFilteredProposalsQuery()` helper method
- Update all query methods to use filtered query
- Add permission checks in update methods:
  - `updatePriority()` - Check if user can edit priority
  - `updateStage()` - Check if user can change stage
  - `updateStageFromDetail()` - Check if user can change stage
  - `updatePendingSide()` - Check if user can edit
  - `updateFundingDetails()` - Check if user can edit
  - `updateSimulationMap()` - Check if user can edit
  - `addProcessNote()` - Allow all roles
  - `uploadDocument()` - Allow all roles
  - `deleteDocument()` - Check permissions
  - `updateAccountHolder()` - Allow all roles (or restrict)

**2. Add helper method to check edit permissions:**
```php
/**
 * Check if user can edit a specific proposal
 */
private function canEditProposal($proposal, $action = null): bool
{
    $user = Auth::user();
    $user_role = $user->getRoleNames()->first();
    
    // CreditManager and CEO can edit everything
    if (in_array($user_role, ['CreditManager', 'CEO'])) {
        return true;
    }
    
    // Consultant can only edit their own processos
    if ($user_role === 'Consultant') {
        if ($proposal->creator_id !== $user->id) {
            return false;
        }
        
        // Consultants have limited edit permissions
        $restrictedActions = ['stage', 'priority', 'pending_side', 'simulation_map'];
        if (in_array($action, $restrictedActions)) {
            return false;
        }
        
        return true;
    }
    
    // Team roles can edit their own + team's processos
    $teamMemberIds = $user->getTeamMembers()->pluck('id')->toArray();
    $teamMemberIds[] = $user->id;
    
    if (!in_array($proposal->creator_id, $teamMemberIds)) {
        return false;
    }
    
    // Team roles have some restrictions
    if ($user_role === 'TeamDirector' || $user_role === 'JuniorDistrictDirector' || $user_role === 'Coordinator') {
        // Can't mark as final states
        if ($action === 'stage') {
            // Check in the update method if trying to set final state
        }
        return true;
    }
    
    return false;
}
```

#### Frontend Changes

**1. Update `Detail.jsx`:**
- Add `canEdit` prop from backend indicating what user can edit
- Conditionally disable/hide edit buttons based on permissions
- Show read-only indicators for restricted fields

**2. Update `Index.jsx`:**
- Hide "Criar Novo Processo" button for Consultants (or show with restrictions)
- Filter counts based on user's visibility

**3. Update `ProcessManagementSideMenu.jsx`:**
- Filter issuers and counts based on user's visibility

### 4. Data Flow

**Index Page:**
```
User Role → Filter Query → Count Proposals → Display Counts
```

**Detail Page:**
```
User Role → Check Access → Load Proposal → Check Edit Permissions → Display with Restrictions
```

**Update Actions:**
```
User Action → Check Permission → Update if Allowed → Return Success/Error
```

### 5. Security Considerations

1. **Always verify permissions server-side** - Never trust frontend checks alone
2. **Filter queries at database level** - Don't load data user shouldn't see
3. **Check ownership/team membership** - Verify user can access specific processo
4. **Log restricted actions** - Track when users try to perform unauthorized actions
5. **Validate stage transitions** - Ensure users can't skip stages or set invalid states

### 6. Testing Checklist

- [ ] Consultant can see only their own processos
- [ ] Consultant cannot change stage/priority
- [ ] Consultant can add notes and upload documents
- [ ] TeamDirector can see their team's processos
- [ ] TeamDirector can edit their team's processos (with restrictions)
- [ ] DDJ can see their team's processos
- [ ] Coordinator can see their team's processos
- [ ] CreditManager still sees everything
- [ ] CEO still sees everything
- [ ] Counts on index page are filtered correctly
- [ ] Side menu shows correct filtered data
- [ ] Detail page shows correct edit permissions
- [ ] Unauthorized actions are blocked with proper error messages

## Alternative Approach: Role-Based Permission Matrix

Instead of hardcoding permissions, we could create a permission matrix:

| Action | Consultant | TeamDirector | DDJ | Coordinator | CreditManager | CEO |
|--------|-----------|--------------|-----|-------------|---------------|-----|
| View Own | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| View Team | ❌ | ✅ | ✅ | ✅ | ✅ | ✅ |
| View All | ❌ | ❌ | ❌ | ❌ | ✅ | ✅ |
| Add Notes | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Upload Docs | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Edit Holder Info | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Change Priority | ❌ | ✅* | ✅* | ✅* | ✅ | ✅ |
| Change Stage | ❌ | ⚠️** | ⚠️** | ⚠️** | ✅ | ✅ |
| Change Pending Side | ❌ | ✅* | ✅* | ✅* | ✅ | ✅ |
| Update Simulation | ❌ | ⚠️ | ⚠️ | ⚠️ | ✅ | ✅ |
| Create Processo | ❌ | ⚠️ | ⚠️ | ⚠️ | ✅ | ✅ |

*Only for their own processos
**Cannot set final states (Escriturado, Cancelado, Descontinuado)

## Questions to Clarify

1. **Can Consultants create new processos?** Or should this be restricted to CreditManager only?
2. **Can Consultants delete documents?** Only their own or not at all?
3. **Can Team Directors change stage to final states?** Or should this be CreditManager/CEO only?
4. **Should Consultants be able to change priority?** Even for their own processos?
5. **Should there be a "Create Processo" button for Consultants?** Or should they only create through the website form?
6. **What about OperationsDirector?** Should they have access similar to CreditManager?

## Recommended Implementation Order

1. **Phase 1**: Access Control
   - Update `checkAccess()` method
   - Add `getFilteredProposalsQuery()` method
   - Update all query methods to filter by team visibility
   - Test visibility works correctly

2. **Phase 2**: Edit Permissions
   - Add `canEditProposal()` helper method
   - Update all update methods with permission checks
   - Update frontend to show/hide edit controls
   - Test edit restrictions work correctly

3. **Phase 3**: UI/UX Improvements
   - Add visual indicators for read-only fields
   - Improve error messages for unauthorized actions
   - Add tooltips explaining why certain actions are disabled

## Estimated Impact

- **Backend**: ~200-300 lines of code changes
- **Frontend**: ~100-150 lines of code changes
- **Testing**: ~2-3 hours
- **Total**: ~4-6 hours of development work

