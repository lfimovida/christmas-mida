# CC Document Upload Implementation - Game Plan

## Overview
Implement secure CC (Cartão de Cidadão) document upload per titular during proposal creation, with proper storage, access control, and display in proposal/credit/policy detail pages.

## Current State Analysis

### Existing Infrastructure
- **Documents Table**: Already has `proposal_id`, `account_holder_id`, `document_type` fields
- **File Storage**: Uses Laravel's `public` disk (`storage/app/public/documents`)
- **Document Upload**: Already implemented for funding proposals (AccountHolder)
- **Access Control**: Role-based access control exists (Consultant, CreditManager, CEO, etc.)

### Gaps Identified
1. Documents table only links to `AccountHolder`, not `Policyholder` or `InsuredPerson`
2. Files stored in public directory (security concern for sensitive documents)
3. No specific CC document type handling
4. No secure access endpoints for sensitive documents
5. No file organization structure (all files in flat `documents/` folder)

## Implementation Plan

### Phase 1: Database Schema Updates

#### 1.1 Extend Documents Table
**Migration**: `add_titular_fields_to_documents_table.php`
- Add `policyholder_id` (nullable, foreign key to `policyholders`)
- Add `insured_person_id` (nullable, foreign key to `insured_people`)
- Add `is_sensitive` boolean (default: false) - flag for CC and other sensitive docs
- Add `encrypted` boolean (default: false) - for future encryption support
- Add index on `is_sensitive` for query performance
- Ensure only ONE titular field is set per document (add constraint or validation)

**Rationale**: 
- Insurance proposals use Policyholder/InsuredPerson, Funding uses AccountHolder
- Need to distinguish sensitive documents for special handling
- Future-proof for encryption if needed

#### 1.2 Update Document Model
- Add relationships: `policyholder()`, `insuredPerson()`
- Add scope: `sensitive()` to filter sensitive documents
- Add method: `getTitular()` to return the associated titular regardless of type
- Add validation: ensure only one titular type is set

### Phase 2: Secure Storage Strategy

#### 2.1 Create Private Storage Disk
**Config**: `config/filesystems.php`
- Add new disk `private` pointing to `storage/app/private`
- This disk will NOT be publicly accessible via URL
- Only accessible through authenticated controller endpoints

#### 2.2 File Organization Structure
**Structure**: `storage/app/private/proposals/{proposal_id}/titulars/{titular_type}/{titular_id}/cc/`
- Example: `storage/app/private/proposals/123/titulars/policyholder/45/cc/cc_front_20250115.pdf`
- Benefits:
  - Clear organization by proposal and titular
  - Easy to locate files
  - Supports future expansion (other document types)
  - Easy to archive/delete entire proposals

#### 2.3 Storage Service
**New Class**: `app/Services/DocumentStorageService.php`
- `storeCCDocument($file, $proposal, $titular, $side)` - stores CC document
- `getCCDocumentPath($proposal, $titular, $side)` - generates path
- `deleteCCDocument($document)` - deletes file and record
- `getCCDocumentStream($document)` - returns file stream for download
- Handles file naming: `cc_{front|back}_{timestamp}.{ext}`

### Phase 3: Upload Implementation

#### 3.1 Frontend: CC Upload Component
**New Component**: `resources/js/Components/Proposals/CCUploader.jsx`
- Upload component for CC front and back
- Shows preview of uploaded files
- Validates file type (PDF, JPG, PNG, JPEG)
- Validates file size (max 5MB per file)
- Shows which titular the upload is for
- Displays upload progress
- Allows removal before submission

#### 3.2 Backend: Upload Endpoint
**Controller**: `InsuranceProposalEmissionController` / `FundingProposalEmissionController`
- **Route**: `POST /proposal/upload-cc`
- **Validation**:
  - File required, mimes: pdf,jpg,jpeg,png, max:5120 (5MB)
  - `proposal_session_id` or `proposal_id` (if editing)
  - `titular_type`: 'policyholder' | 'insured_person' | 'account_holder'
  - `titular_id`: ID of the titular
  - `side`: 'front' | 'back'
- **Storage**: Uses `DocumentStorageService` to store in private disk
- **Response**: Returns document metadata (id, name, path, size)

#### 3.3 Integration into Proposal Flow
**Insurance Proposals**:
- Add CC upload step after all titular information is collected
- Step: "Upload CC Documents"
- Show list of all titulars (Policyholder + InsuredPeople)
- For each titular, require front and back CC upload
- Store uploads in session until final submission
- On final submission (`storeProposalInformationOnDatabase`), link documents to titulars

**Funding Proposals**:
- Similar flow for AccountHolders
- Add CC upload step after account holders are added
- Require CC for each AccountHolder

**Note**: Documents stored in session temporarily, then persisted to DB on proposal submission

### Phase 4: Access Control & Security

#### 4.1 Secure Document Access Endpoint
**Controller**: `DocumentsController` or new `SecureDocumentsController`
- **Route**: `GET /documents/{id}/view` (authenticated, authorized)
- **Authorization**:
  - User must have access to the proposal (same rules as proposal access)
  - Log access attempts (audit trail)
- **Response**: Stream file with appropriate headers
- **Headers**: 
  - `Content-Type`: based on file extension
  - `Content-Disposition`: `inline` for viewing, `attachment` for download
  - `X-Content-Type-Options`: `nosniff`
  - `Cache-Control`: `private, no-cache`

#### 4.2 Access Control Middleware
**New Middleware**: `app/Http/Middleware/CanAccessDocument.php`
- Checks if user can access the document's proposal
- Uses same logic as proposal access control
- Returns 403 if unauthorized

#### 4.3 Document Access Logging
**New Model**: `DocumentAccessLog` (optional but recommended)
- Track who accessed sensitive documents and when
- Fields: `document_id`, `user_id`, `accessed_at`, `ip_address`
- Useful for compliance and auditing

### Phase 5: Display in Detail Pages

#### 5.1 Proposal Detail Pages
**Insurance Proposal Review** (`ReviewInsuranceProposal.jsx`):
- Add "CC Documents" section
- Show CC documents grouped by titular
- Display front/back indicators
- Show download/view buttons
- Only show if user has access

**Funding Proposal Review** (`ReviewFundingProposal.jsx`):
- Similar implementation for AccountHolders

**Process Management Detail** (`ProcessManagement/Detail.jsx`):
- Already has document display, extend to show CC documents
- Group CC documents separately from other documents
- Mark as sensitive with visual indicator

#### 5.2 Policy Detail Pages
**Policy Detail** (if exists):
- Show CC documents from the original proposal
- Link back to proposal for full context

#### 5.3 Credit Detail Pages
**Credit Detail** (if exists):
- Show CC documents from the funding proposal
- Similar to policy detail implementation

### Phase 6: UI/UX Considerations

#### 6.1 Visual Indicators
- Use lock icon or "Sensitive" badge for CC documents
- Different color scheme for sensitive documents
- Clear labeling: "CC Front", "CC Back"
- Show titular name associated with each document

#### 6.2 Upload Experience
- Clear instructions: "Upload front and back of CC"
- Drag-and-drop support
- Image preview before upload
- Progress indicators
- Error messages for failed uploads
- Success confirmation

#### 6.3 Viewing Experience
- Inline PDF viewer (if PDF)
- Image viewer with zoom (if image)
- Download option always available
- Clear indication of document type and titular

### Phase 7: Validation & Error Handling

#### 7.1 Upload Validation
- File type: PDF, JPG, PNG, JPEG only
- File size: Max 5MB per file
- Required: Front AND back for each titular
- Duplicate check: Prevent uploading same file twice

#### 7.2 Error Handling
- Clear error messages for validation failures
- Handle storage failures gracefully
- Transaction rollback if proposal creation fails
- Cleanup orphaned files if proposal creation fails

### Phase 8: Migration & Data Integrity

#### 8.1 Migration Strategy
- Create migration for schema changes
- No data migration needed (new feature)
- Test migration rollback

#### 8.2 Data Integrity
- Foreign key constraints ensure data integrity
- Cascade delete: If titular deleted, documents deleted
- Cascade delete: If proposal deleted, all documents deleted
- File cleanup on delete (use model events)

## Security Considerations

### 1. File Storage
- ✅ Store in private disk (not publicly accessible)
- ✅ Access only through authenticated endpoints
- ✅ Proper file permissions (600 or 640)
- ⚠️ Consider encryption at rest (future enhancement)

### 2. Access Control
- ✅ Role-based access (same as proposals)
- ✅ User can only access documents for proposals they can view
- ✅ Audit logging for sensitive document access
- ✅ Rate limiting on download endpoints

### 3. File Validation
- ✅ File type validation (whitelist approach)
- ✅ File size limits
- ✅ Virus scanning (consider for production)
- ✅ File content validation (verify it's actually an image/PDF)

### 4. Data Protection
- ✅ GDPR compliance considerations
- ✅ Right to deletion (implement document deletion)
- ✅ Data retention policies (consider)
- ✅ Secure file deletion (overwrite before delete)

## Technical Decisions

### Decision 1: Storage Location
**Chosen**: Private disk (`storage/app/private`)
**Rationale**: 
- CC documents are sensitive and should not be publicly accessible
- Private disk requires authentication to access
- Can be easily moved to S3 or other cloud storage later

### Decision 2: File Organization
**Chosen**: Hierarchical structure by proposal/titular
**Rationale**:
- Easy to locate files
- Supports bulk operations (delete all proposal files)
- Clear audit trail
- Scalable for future document types

### Decision 3: Session vs Database Storage
**Chosen**: Session during upload, database on submission
**Rationale**:
- Allows user to upload, review, and remove before final submission
- Prevents orphaned database records
- Matches existing proposal flow pattern

### Decision 4: One Document Type Per Titular
**Chosen**: Separate records for front/back
**Rationale**:
- Simpler data model
- Easier to handle partial uploads
- Clearer audit trail
- Easier to replace individual sides

## Testing Checklist

### Unit Tests
- [ ] DocumentStorageService: store, retrieve, delete
- [ ] Document model: relationships, scopes
- [ ] File path generation
- [ ] Validation rules

### Integration Tests
- [ ] Upload CC during proposal creation
- [ ] View CC documents in proposal detail
- [ ] Access control enforcement
- [ ] File cleanup on proposal deletion
- [ ] File cleanup on titular deletion

### Manual Testing
- [ ] Upload flow for insurance proposals
- [ ] Upload flow for funding proposals
- [ ] View documents as different user roles
- [ ] Download/view documents
- [ ] Error handling (invalid files, network errors)
- [ ] File organization verification

## Implementation Order

1. **Database Schema** (Phase 1) - Foundation
2. **Storage Service** (Phase 2) - Core functionality
3. **Upload Backend** (Phase 3.2) - API endpoints
4. **Upload Frontend** (Phase 3.1) - User interface
5. **Access Control** (Phase 4) - Security
6. **Display** (Phase 5) - User experience
7. **Polish** (Phase 6-8) - Refinement

## Future Enhancements

1. **Encryption at Rest**: Encrypt sensitive documents before storage
2. **Watermarking**: Add watermarks to downloaded CC documents
3. **OCR**: Extract text from CC documents for auto-fill
4. **Expiration Tracking**: Track CC expiration dates
5. **Bulk Operations**: Upload multiple CCs at once
6. **Cloud Storage**: Move to S3 or similar for scalability
7. **Document Versioning**: Track document changes over time

## Decisions Made

1. **File Size Limit**: 5MB is sufficient ✓
2. **Required Upload**: Optional for now (can be made mandatory later) ✓
3. **Editing**: Users can replace CC documents after proposal submission ✓
4. **Encryption**: Implement encryption at rest from the start (as secure as possible) ✓
5. **Access Logging**: Basic audit sufficient for now ✓
6. **Policy/Credit Pages**: Already exist, will integrate there ✓
7. **Multiple CCs**: Only one CC per titular (front + back = one CC document set) ✓

## Estimated Effort

- **Database Changes**: 2-3 hours
- **Storage Service**: 4-6 hours
- **Upload Backend**: 6-8 hours
- **Upload Frontend**: 8-10 hours
- **Access Control**: 4-6 hours
- **Display Integration**: 6-8 hours
- **Testing & Polish**: 6-8 hours

**Total**: ~40-50 hours

---

## Review Checklist

Please review and confirm:
- [ ] Storage strategy (private disk) is acceptable
- [ ] File organization structure makes sense
- [ ] Access control approach aligns with security requirements
- [ ] UI/UX approach is acceptable
- [ ] Implementation order is logical
- [ ] Questions above are answered
- [ ] Any additional requirements or constraints

