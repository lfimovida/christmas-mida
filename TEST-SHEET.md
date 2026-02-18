## 🧪 WALLET FEATURES TEST SHEET

### Login Credentials
- **URL**: http://localhost:8000/iniciar-sessao
- **Email**: informatica@lfimovida.pt
- **Password**: Kp7#xM2qLf

---

## TEST 1: Check Default Threshold Settings (Admin)

### URL: http://localhost:8000/admin/definicoes-comissoes

### Steps:
1. **Login** at http://localhost:8000/iniciar-sessao
2. **Navigate** to **Admin → Definições de Comissões**
   - Direct URL: http://localhost:8000/admin/definicoes-comissoes
3. **Find** the wallet unlock threshold settings
4. **Note** the default values:
   - Consultant: €20,000
   - TeamDirector: €55,000

### Expected:
- ✅ Default thresholds should be visible and configurable
- ✅ These are the values that will be overridden by custom per-user thresholds

---

## TEST 2: Role History - Inline Editing (NEW FEATURE)

### URL: http://localhost:8000/equipa

### Steps:
1. **Navigate** to http://localhost:8000/equipa (Staff/Team management)
2. **Edit** any user (e.g., Ana Vieira, ID: 12)
   - Direct edit URL: http://localhost:8000/equipa/12/editar
3. **Scroll down** to find **"Histórico de Cargos"** section

### Expected - Read-Only View:
- ✅ Table showing user's role history
- ✅ Columns: Cargo (Role), Data Início (Start Date), Data Fim (End Date), Notas (Notes), Ações (Actions)
- ✅ Current role shows "Atual" (Current) in green instead of end date
- ✅ Past roles show their end dates
- ✅ Edit (pencil) and Delete (trash) icons in Actions column

### Test A: Add New Role History Entry
4. **Click** "Adicionar" button with Plus icon at the top of the section
5. **Fill in** the inline form:
   - Role: Select from dropdown
   - Start Date: Pick a date
   - End Date: (optional) Pick a date
   - Notes: (optional) Add any notes
6. **Click** green checkmark to save OR red X to cancel

### Expected After Adding:
- ✅ New row appears with blue background while editing
- ✅ Save creates the new entry and refreshes the table
- ✅ Cancel discards changes and removes the new row
- ✅ Success message appears after save
- ✅ New entry appears in the table

### Test B: Edit Existing Role History Entry
7. **Click** pencil icon on any existing role history entry
8. **Modify** any fields (role, dates, notes)
9. **Click** green checkmark to save OR red X to cancel

### Expected After Editing:
- ✅ Row shows yellow background while editing
- ✅ Fields become editable dropdowns/inputs
- ✅ Save updates the entry
- ✅ Cancel reverts changes
- ✅ Success message appears after save

### Test C: Delete Role History Entry
10. **Click** trash icon on any role history entry
11. **Confirm** deletion in the browser confirm dialog

### Expected After Deleting:
- ✅ Confirmation dialog appears
- ✅ Entry is removed from the table after confirmation
- ✅ Success message appears

### Test D: Automatic Role Change Tracking
12. **Change** the user's role to a different role (in the main form)
13. **Save** the form
14. **Reopen** the edit page
15. **Check** "Histórico de Cargos" section

### Expected After Role Change:
- ✅ Previous role now has an end date (today)
- ✅ New role appears with start date (today) and "Atual" status
- ✅ Automatic tracking still works alongside manual editing

---

## TEST 3: Wallet Threshold History Tracking (NEW FEATURE)

### URL: http://localhost:8000/equipa/12/editar

### Steps:
1. **Edit** a Consultant or Team Director (e.g., Ana Vieira, ID: 12)
   - Direct URL: http://localhost:8000/equipa/12/editar
2. **Find** field: **"Limite Personalizado de API para Desbloqueio"**
3. **Note** current value (if any)

### Expected - Initial State:
- ✅ Field visible only for Consultant/TeamDirector roles
- ✅ Shows hint: "Padrão: €20.000" (or €55.000 for TeamDirector)
- ✅ History icon (clock) appears next to the field (if there's history)

### Test A: View Threshold Change History
4. **Look** for the History icon (clock) next to the threshold field
5. **Click** the History icon

### Expected - History Popover:
- ✅ Popover opens showing "Histórico de Alterações"
- ✅ If no history exists: Shows "Sem histórico de alterações"
- ✅ If history exists:
  - Each entry shows: Old Value → New Value
  - Shows who made the change ("Alterado por [name]")
  - Shows date/time in format: dd/MM/yyyy às HH:mm
  - Values formatted as currency: €XX.XXX,XX
  - NULL values shown as "Sem limite"
- ✅ Click outside or X button closes the popover

### Test B: Create Threshold Change History
6. **Change** the threshold value (e.g., from 30000 to 35000)
7. **Save** the form
8. **Reopen** the edit page
9. **Click** the History icon again

### Expected After Change:
- ✅ New history entry appears at the top
- ✅ Shows: €30.000,00 → €35.000,00
- ✅ Shows your name as the person who made the change
- ✅ Shows today's date and time
- ✅ Previous history (if any) appears below

### Test C: Clear Threshold (Set to NULL)
10. **Clear** the threshold field (leave it empty)
11. **Save** the form
12. **Reopen** and check history

### Expected:
- ✅ History shows: €35.000,00 → Sem limite
- ✅ History icon still visible and functional

### Test D: Set Threshold from NULL
13. **Set** a new threshold value (e.g., 40000)
14. **Save** and check history

### Expected:
- ✅ History shows: Sem limite → €40.000,00

### Quick DB Check:
```sql
SELECT * FROM wallet_threshold_history WHERE user_id = 12 ORDER BY created_at DESC;
```
Should show all changes with old_value, new_value, changed_by_user_id, created_at

---

## TEST 4: Set Custom Threshold (Per-User Override)

### URL: http://localhost:8000/equipa/12/editar

### Steps:
1. **Edit** a Consultant (e.g., Ana Vieira, ID: 12)
   - Direct URL: http://localhost:8000/equipa/12/editar
2. **Find** field: **"Valor de Desbloqueio de Carteira Pessoal"**
3. **Enter** `30000` (€30,000)
4. **Save** the form

### Expected:
- ✅ Field visible only for Consultant/TeamDirector roles
- ✅ Shows hint: "Padrão: €20.000,00" (or €55.000,00 for TeamDirector)
- ✅ Saves successfully
- ✅ Value persists on reload

### Test with Different Roles:
5. **Edit** a user with a different role (e.g., CEO, Coordinator)
6. **Check** if custom threshold field appears

### Expected:
- ✅ Field should NOT appear for roles other than Consultant/TeamDirector

### Quick DB Check:
```sql
SELECT id, name, wallet_personal_unlock_threshold FROM users WHERE id = 12;
```
Should show: `30000`

---

## TEST 5: Wallet Value in Commission Details

### URL: http://localhost:8000/comissoes/financeira

### Steps:
1. **Navigate** to http://localhost:8000/comissoes/financeira (Commissions Financial page)
2. **Click** to view any commission details (eye icon or "Ver" button)
3. **Look** for wallet display between "Total API" and "Rappel"

### Expected:
- ✅ Green Wallet icon visible
- ✅ Label: "Valor em Carteira"
- ✅ Formatted currency value (e.g., "€12.345,67")
- ✅ Positioned correctly in the financial summary

---

## TEST 6: Wallet Value in PDF Receipt

### Steps:
1. **While viewing** commission details (from TEST 4)
2. **Click** PDF download button
3. **Check** header section

### Expected:
- ✅ "Valor em Carteira" appears in green color (#22C55E)
- ✅ Positioned after "Carteira Gerada do Consultor"
- ✅ Value matches web view
- ✅ PDF layout not broken

---

## TEST 7: Threshold Override Logic

### Verify the custom threshold actually overrides the default:

1. **User**: Ana Vieira (custom threshold: €30,000, default: €20,000)
2. **Check wallet unlock logic**:
   - If wallet value = €25,000 → NOT unlocked (below custom €30k)
   - If wallet value = €35,000 → UNLOCKED (above custom €30k)

### Scenarios:
- **Scenario A**: User has €25,000 in wallet
  - Expected: NOT unlocked (even though €25k > default €20k)
  - Custom threshold overrides default
  
- **Scenario B**: User has €35,000 in wallet
  - Expected: UNLOCKED (above custom €30k)

### Quick Check:
```sql
SELECT id, name, wallet_unlocked, wallet_personal_unlock_threshold 
FROM users WHERE id = 12;
```

---

## QUICK CHECKLIST

### Admin & Configuration:
- [ ] Default thresholds visible in admin settings
- [ ] Commission settings page accessible

### Role History (NEW - EDITABLE):
- [ ] Role history section appears on staff edit page
- [ ] Shows all historical roles with dates and notes
- [ ] Current role marked as "Atual" in green
- [ ] Past roles show end dates
- [ ] "Adicionar" button opens new inline form (blue background)
- [ ] Can add new role history entries manually
- [ ] Edit icon (pencil) makes row editable (yellow background)
- [ ] Can edit existing role history entries
- [ ] Delete icon (trash) removes entries with confirmation
- [ ] Save (checkmark) and Cancel (X) buttons work correctly
- [ ] Success messages appear after save
- [ ] Automatic tracking still works when role changes in main form
- [ ] Old role gets end_date when role changes
- [ ] New entry created with current date

### Wallet Threshold History (NEW):
- [ ] History icon (clock) appears next to threshold field
- [ ] History icon only visible when there's history to show
- [ ] Click icon opens popover with history
- [ ] Popover shows old → new value transitions
- [ ] Values formatted as currency (€XX.XXX,XX)
- [ ] NULL values shown as "Sem limite"
- [ ] Shows who made each change
- [ ] Shows date/time of each change (dd/MM/yyyy às HH:mm)
- [ ] Click outside or X button closes popover
- [ ] New changes are tracked automatically
- [ ] History entries ordered newest first

### Custom Threshold:
- [ ] Custom threshold field appears for Consultant/TeamDirector
- [ ] Field does NOT appear for other roles
- [ ] Shows correct default value hint
- [ ] Custom value saves and persists
- [ ] Can leave field empty (NULL = use default)

### Wallet Display:
- [ ] Wallet value shows in commission details (web)
- [ ] Green wallet icon and label present
- [ ] Value formatted as currency
- [ ] Wallet value shows in PDF (green color)
- [ ] PDF layout correct

### Threshold Logic:
- [ ] Custom threshold overrides default correctly
- [ ] NULL custom threshold uses default
- [ ] Wallet unlocks at correct threshold

---

## NOTES

```
[Record any issues, observations, or unexpected behavior here]
```

---
