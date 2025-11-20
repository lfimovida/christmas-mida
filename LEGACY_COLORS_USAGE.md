# 📊 Legacy Classes Usage Analysis

## ✅ Classes IN USE (should be kept)

| Class | Occurrences | Files | Status |
|-------|-------------|-------|--------|
| `lf-blue` | 594 | 118 files | ✅ **HEAVILY USED** |
| `lf-orange` | 245 | 77 files | ✅ **HEAVILY USED** |
| `lf-light-blue` | 47 | 31 files | ✅ **HEAVILY USED** |
| `lf-yellow` | 0 | 0 files | ✅ **MIGRATED** → `warning` |
| `lf-black` | 0 | 0 files | ✅ **MIGRATED** → `neutral-900` |
| `lf-gray` | 0 | 0 files | ✅ **MIGRATED** → `neutral-100` |
| `lf-white` | 0 | 0 files | ✅ **MIGRATED** → `white` |
| `lf-blue-hover` | 0 | 0 files | ✅ **MIGRATED** → `primary-hover` |
| `lf-background-blue` | 0 | 0 files | ✅ **MIGRATED** → `neutral-100` |
| `lf-orange-light` | 0 | 0 files | ✅ **MIGRATED** → `accent-light` |
| `lf-light-gray` | 0 | 0 files | ✅ **MIGRATED** → `neutral-50` |
| `lf-red` | 0 | 0 files | ✅ **MIGRATED** → `error` |
| `lf-green` | 0 | 0 files | ✅ **MIGRATED** → `success` |

## 📝 Summary

### Total Legacy Classes: 14
- **3 classes still in use** ✅
- **11 classes migrated to semantic colors** ✅ (`lf-red`, `lf-blue-soft`, `lf-light-gray`, `lf-orange-light`, `lf-background-blue`, `lf-blue-hover`, `lf-white`, `lf-yellow`, `lf-black`, `lf-gray`, `lf-green`)

### Recommendations:

1. **Keep all classes**:
   - All are being used in the code
   - Removal would break existing functionality

2. **Most used classes** (priority for future migration):
   - `lf-blue` (594 occurrences in 118 files)
   - `lf-orange` (245 occurrences in 77 files)
   - `lf-light-blue` (47 occurrences in 31 files)
