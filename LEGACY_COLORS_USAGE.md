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

## 🔄 Current Mapping (after rebranding)

Based on changes made in `tailwind.config.js`:

- `lf-blue` → `secondary` (blue rgb(0, 164, 223))
- `lf-blue-hover` → `secondary-hover` ✅ **MIGRATED**
- `lf-light-blue` → `secondary-light` (rgb(184, 230, 245))
- `lf-blue-soft` → `primary-soft` ✅ **MIGRATED**
- `lf-background-blue` → `neutral-100` ✅ **MIGRATED**
- `lf-orange` → `accent` (orange rgb(254, 105, 10))
- `lf-orange-light` → `accent-light` ✅ **MIGRATED**
- `lf-yellow` → `warning` ✅ **MIGRATED**
- `lf-black` → `neutral-900` ✅ **MIGRATED**
- `lf-gray` → `neutral-100` ✅ **MIGRATED**
- `lf-light-gray` → `neutral-50` ✅ **MIGRATED**
- `lf-white` → `white` ✅ **MIGRATED**
- `lf-red` → `error` ✅ **MIGRATED**
- `lf-green` → `success` ✅ **MIGRATED**

---

**Last analysis:** 
- 3 classes still in use: `lf-blue` (594 occurrences), `lf-orange` (245 occurrences), `lf-light-blue` (47 occurrences)
- 11 classes migrated: `lf-red` → `error`, `lf-blue-soft` → `primary-soft`, `lf-light-gray` → `neutral-50`, `lf-orange-light` → `accent-light`, `lf-background-blue` → `neutral-100`, `lf-blue-hover` → `primary-hover`, `lf-white` → `white`, `lf-yellow` → `warning`, `lf-black` → `neutral-900`, `lf-gray` → `neutral-100`, `lf-green` → `success`

**Note:** The `lf-blue` class has been updated in `tailwind.config.js` to use `rgb(0, 164, 223)` (secondary color), but it is still widely used in the code (594 occurrences in 118 files). Migration to `secondary` can be done gradually. All colors are now defined in `tailwind.config.js` using RGB values instead of CSS variables.
