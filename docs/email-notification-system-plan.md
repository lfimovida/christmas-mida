# Email & Notification System - Game Plan

## Current State Analysis

### Existing Emails Currently Sent

1. **Contact Form Email** (`ContactMail`)
   - Trigger: When someone submits contact form on "Sobre Nós" page
   - Recipient: Configured email from `config('mail.contact.contact')`
   - Status: ✅ Working

2. **Recruitment Form Email** (`RecrutamentoMail`)
   - Trigger: When someone submits recruitment form
   - Recipient: Configured email from `config('mail.contact.recruitment')`
   - Status: ✅ Working

3. **Password Reset Email** (`CustomResetPasswordNotification`)
   - Trigger: When user requests password reset
   - Recipient: User who requested reset
   - Status: ✅ Working (Laravel default)

4. **Email Verification** (Laravel default)
   - Trigger: When new user registers
   - Recipient: New user
   - Status: ✅ Working (Laravel default)

### Missing Email Opportunities Identified

1. **New Lead/Simulation** ⚠️ **HIGH PRIORITY**
   - Trigger: When a public simulation is created with `wants_contact = true` or has email/phone
   - Should notify: Sales team, Marketing, or assigned consultants
   - Location: `SimulateController::saveSimulation()`

2. **New Funding Proposal (Public Form)**
   - Trigger: When `FinanciamentoController::store()` creates a new proposal
   - Should notify: CreditManager, AdministrativeCoordinator, creator (if exists)
   - Location: `FinanciamentoController::store()`

3. **New Funding Proposal (Internal)**
   - Trigger: When `ProcessManagementController::store()` creates a new proposal
   - Should notify: CreditManager, creator, supervisor
   - Location: `ProcessManagementController::store()`

4. **Funding Status Change**
   - Trigger: When `ProcessManagementController::updateStage()` changes stage
   - Should notify: Creator, CreditManager, assigned users
   - Location: `ProcessManagementController::updateStage()`

5. **Proposal Status Change (Insurance)**
   - Trigger: When `ProposalsController::reviewInsuranceProposalPost()` changes status
   - Should notify: Creator, AdministrativeCoordinator, relevant roles
   - Location: `ProposalsController::reviewInsuranceProposalPost()`

6. **Proposal Status Change (Funding)**
   - Trigger: When `ProposalsController::reviewFundingProposalPost()` changes status
   - Should notify: Creator, CreditManager, relevant roles
   - Location: `ProposalsController::reviewFundingProposalPost()`

7. **New Insurance Proposal Created**
   - Trigger: When `InsuranceProposalEmissionController::storeProposalInformationOnDatabase()` creates proposal
   - Should notify: Creator, AdministrativeCoordinator, supervisor
   - Location: `InsuranceProposalEmissionController::storeProposalInformationOnDatabase()`

8. **Policy Created**
   - Trigger: When insurance proposal is approved and Policy is created
   - Should notify: Creator, FinancialDirector, AdministrativeCoordinator
   - Location: `ProposalsController::reviewInsuranceProposalPost()`

9. **Funding Created**
   - Trigger: When funding proposal is deeded and Funding is created
   - Should notify: Creator, CreditManager, FinancialDirector
   - Location: `ProposalsController::reviewFundingProposalPost()`

10. **Commission Generated**
    - Trigger: When commissions are generated for a user
    - Should notify: User, FinancialDirector, OperationsDirector
    - Location: `CommissionToDBConverter` or commission generation process

11. **New User Registered**
    - Trigger: When new staff member is registered
    - Should notify: OperationsDirector, supervisor, HR
    - Location: `RegisteredUserController` or `StaffController`

---

## Proposed Solution: Centralized Email & Notification System

### Architecture Overview

We'll build a comprehensive system that:
1. **Centralizes email management** - CEO can control all email types from one place
2. **Supports multiple recipient types** - Roles, specific emails, or user-related (e.g., creator)
3. **Extends to in-app notifications** - Same system powers both emails and in-app notifications
4. **Is flexible and extensible** - Easy to add new email types in the future

### Database Schema

#### 1. `email_notification_types` Table
Stores all available email/notification types:

```sql
- id
- key (unique identifier, e.g., 'new_lead', 'proposal_status_change')
- name (display name, e.g., 'New Lead Created')
- description
- category (e.g., 'leads', 'proposals', 'financing', 'system')
- is_active (default: true)
- created_at, updated_at
```

#### 2. `email_notification_settings` Table
Stores configuration for each email type:

```sql
- id
- email_notification_type_id (foreign key)
- is_enabled (CEO can toggle on/off)
- recipient_type (enum: 'roles', 'emails', 'user_related', 'mixed')
- recipient_roles (JSON array of role names)
- recipient_emails (JSON array of email addresses)
- user_related_field (e.g., 'creator_id', 'user_id', 'assigned_to_id')
- created_at, updated_at
```

#### 3. `notifications` Table (Laravel default, but we'll use it)
For in-app notifications:

```sql
- id
- type (e.g., 'App\Notifications\ProposalStatusChanged')
- notifiable_type, notifiable_id (polymorphic)
- data (JSON)
- read_at
- created_at, updated_at
```

#### 4. `notification_preferences` Table (Optional - for user-level preferences)
Allows users to opt-out of certain notifications:

```sql
- id
- user_id
- email_notification_type_id
- email_enabled (boolean)
- in_app_enabled (boolean)
- created_at, updated_at
```

### Implementation Plan

#### Phase 1: Database & Models ✅
1. Create migrations for new tables
2. Create models: `EmailNotificationType`, `EmailNotificationSetting`
3. Create seeder to populate initial email types

#### Phase 2: Service Layer ✅
1. Create `EmailNotificationService` class
   - Method: `send($typeKey, $data, $relatedModel = null)`
   - Handles: Checking if enabled, determining recipients, sending emails
2. Create `NotificationService` class (for in-app notifications)
   - Method: `notify($typeKey, $data, $users)`
   - Creates database notifications

#### Phase 3: Notification Classes ✅
1. Create base `App\Notifications\BaseNotification` class
2. Create specific notification classes for each email type:
   - `NewLeadNotification`
   - `ProposalStatusChangedNotification`
   - `FundingStatusChangedNotification`
   - `NewProposalNotification`
   - `PolicyCreatedNotification`
   - `FundingCreatedNotification`
   - `CommissionGeneratedNotification`
   - etc.

#### Phase 4: Integration Points ✅
1. Add email sending to all identified trigger points
2. Replace existing hardcoded emails with service calls
3. Add in-app notifications alongside emails

#### Phase 5: Admin Interface ✅
1. Create CEO-only "Email Settings" page (`/admin/email-settings`)
2. List all email types with:
   - Enable/disable toggle
   - Recipient configuration (roles, emails, user-related)
   - Preview of email template
   - Test email button
3. Create "Notifications" page for users to view in-app notifications

#### Phase 6: Email Templates ✅
1. Create Blade templates for each email type
2. Use consistent design/layout
3. Include action buttons, relevant data

---

## Detailed Email Types List

### Leads & Simulations
- **new_lead_created**: When public simulation with contact info is created
- **lead_wants_contact**: When simulation has `wants_contact = true`

### Proposals
- **new_insurance_proposal**: When insurance proposal is created
- **new_funding_proposal**: When funding proposal is created (public or internal)
- **proposal_status_changed**: When proposal status changes
- **proposal_approved**: When proposal is approved
- **proposal_rejected**: When proposal is rejected

### Financing
- **funding_stage_changed**: When financing stage changes
- **funding_created**: When funding is deeded and Funding record created
- **funding_cancelled**: When financing is cancelled

### Policies
- **policy_created**: When policy is created from approved proposal
- **policy_status_changed**: When policy status changes

### Commissions
- **commission_generated**: When commissions are generated for a user
- **commission_status_changed**: When commission status changes

### System
- **new_user_registered**: When new staff member is registered
- **user_role_changed**: When user role changes

### Existing (to be migrated)
- **contact_form_submitted**: Contact form submission
- **recruitment_form_submitted**: Recruitment form submission

---

## Recipient Configuration Examples

### Example 1: New Lead
- **Recipient Type**: Mixed
- **Roles**: `['MarketingDirector', 'OperationsDirector']`
- **Emails**: `['leads@company.com']`
- **User Related**: None

### Example 2: Proposal Status Change
- **Recipient Type**: User Related + Roles
- **Roles**: `['AdministrativeCoordinator']`
- **User Related Field**: `creator_id` (proposal creator)
- **Additional Emails**: None

### Example 3: Funding Status Change
- **Recipient Type**: User Related + Roles
- **Roles**: `['CreditManager']`
- **User Related Field**: `creator_id` (proposal creator)
- **Additional Emails**: None

### Example 4: Commission Generated
- **Recipient Type**: User Related + Roles
- **Roles**: `['FinancialDirector']`
- **User Related Field**: `user_id` (commission owner)
- **Additional Emails**: None

---

## Technical Implementation Details

### EmailNotificationService Usage

```php
// In controller
use App\Services\EmailNotificationService;

public function store(Request $request) {
    // ... create proposal ...
    
    EmailNotificationService::send('new_funding_proposal', [
        'proposal' => $proposal,
        'client_name' => $accountHolder->name,
        'requested_capital' => $fundingProposal->requested_capital,
    ], $proposal);
    
    // ... rest of code ...
}
```

### Service Implementation Logic

1. Check if email type exists and is enabled
2. Load settings for the email type
3. Determine recipients:
   - If `recipient_type` includes 'roles': Get all users with those roles
   - If `recipient_type` includes 'emails': Add those emails
   - If `recipient_type` includes 'user_related': Get user from related model
4. Deduplicate recipients
5. Send email to each recipient
6. Create in-app notifications for each recipient

### Notification Classes

Each notification class extends Laravel's `Notification` class and implements:
- `via($notifiable)`: Returns `['mail', 'database']`
- `toMail($notifiable)`: Returns `MailMessage` with template
- `toArray($notifiable)`: Returns data for database notification

---

## Admin Interface Mockup

### Email Settings Page (`/admin/email-settings`)

```
┌─────────────────────────────────────────────────────────┐
│ Email & Notification Settings                          │
├─────────────────────────────────────────────────────────┤
│                                                         │
│ [Search emails...]                                      │
│                                                         │
│ ┌───────────────────────────────────────────────────┐  │
│ │ New Lead Created                          [✓] ON │  │
│ │ When a public simulation with contact info is... │  │
│ │                                                 │  │
│ │ Recipients:                                     │  │
│ │ ☑ Send to Roles:                               │  │
│ │    [MarketingDirector ▼] [OperationsDirector ▼]│  │
│ │ ☑ Send to Specific Emails:                     │  │
│ │    [leads@company.com] [+ Add Email]            │  │
│ │ ☐ Send to User Related:                        │  │
│ │                                                 │  │
│ │ [Preview Email] [Send Test Email]              │  │
│ └───────────────────────────────────────────────────┘  │
│                                                         │
│ ┌───────────────────────────────────────────────────┐  │
│ │ Proposal Status Changed                    [ ] OFF │  │
│ │ When a proposal status changes...                 │  │
│ │                                                 │  │
│ │ Recipients:                                     │  │
│ │ ☑ Send to Roles:                               │  │
│ │    [AdministrativeCoordinator ▼]                │  │
│ │ ☐ Send to Specific Emails:                     │  │
│ │ ☑ Send to User Related:                        │  │
│ │    Field: [creator_id ▼]                       │  │
│ │                                                 │  │
│ │ [Preview Email] [Send Test Email]              │  │
│ └───────────────────────────────────────────────────┘  │
│                                                         │
│ ... (more email types)                                  │
│                                                         │
│ [Save All Changes]                                      │
└─────────────────────────────────────────────────────────┘
```

### Notifications Page (`/notifications`)

```
┌─────────────────────────────────────────────────────────┐
│ Notifications                                    [Mark all as read] │
├─────────────────────────────────────────────────────────┤
│                                                         │
│ 🔔 New Lead Created                                    │
│    João Silva submitted a simulation for VP            │
│    2 hours ago                                         │
│                                                         │
│ 📋 Proposal Status Changed                             │
│    Proposal #LFS.12.001 status changed to Approved     │
│    5 hours ago                                         │
│                                                         │
│ 💰 Commission Generated                                │
│    Your commission for December 2024 is ready          │
│    1 day ago                                           │
│                                                         │
└─────────────────────────────────────────────────────────┘
```

---

## Migration Strategy

### Step 1: Create Infrastructure (Non-Breaking)
- Create tables, models, services
- Don't change existing email behavior yet

### Step 2: Migrate Existing Emails
- Create notification types for contact/recruitment forms
- Update controllers to use service
- Test thoroughly

### Step 3: Add New Email Types
- Add one email type at a time
- Test each thoroughly before moving to next

### Step 4: Add In-App Notifications
- Once emails are working, add database notifications
- Create UI for viewing notifications

### Step 5: Add Admin Interface
- Create settings page
- Allow CEO to configure recipients

---

## Benefits

1. **Centralized Control**: CEO can manage all emails from one place
2. **Flexible Recipients**: Support roles, emails, or user-related recipients
3. **Extensible**: Easy to add new email types
4. **Consistent**: All emails use same templates and styling
5. **Dual Channel**: Emails + in-app notifications
6. **User Preferences**: Users can opt-out of specific notifications (future)
7. **Audit Trail**: Track what emails were sent and when
8. **Testing**: Easy to test emails before enabling

---

## Future Enhancements

1. **Email Templates Editor**: Allow CEO to edit email templates from admin
2. **Email Scheduling**: Schedule emails to be sent at specific times
3. **Email Analytics**: Track open rates, click rates (requires email service integration)
4. **User Preferences**: Allow users to customize which notifications they receive
5. **SMS Notifications**: Extend system to support SMS
6. **Webhook Support**: Send notifications to external systems
7. **Notification Groups**: Group related notifications together
8. **Digest Emails**: Send daily/weekly digest instead of individual emails

---

## Questions to Consider

1. Should we use Laravel's built-in notification system or build custom?
   - **Recommendation**: Use Laravel's notification system (already partially in use)

2. Should notifications be queued?
   - **Recommendation**: Yes, use Laravel queues for better performance

3. Should we support email templates customization from admin?
   - **Recommendation**: Start with fixed templates, add customization later

4. Should we track email delivery status?
   - **Recommendation**: Log email sends, add delivery tracking later if needed

5. Should we support multiple languages for emails?
   - **Recommendation**: Start with Portuguese, add multi-language later

---

## Estimated Timeline

- **Phase 1-2**: 2-3 days (Database, Models, Services)
- **Phase 3**: 3-4 days (Notification Classes)
- **Phase 4**: 2-3 days (Integration)
- **Phase 5**: 3-4 days (Admin Interface)
- **Phase 6**: 2 days (Email Templates)

**Total**: ~12-16 days of development

---

## Next Steps

1. Review this plan
2. Approve approach and scope
3. Start with Phase 1 (Database & Models)
4. Iterate and test each phase
5. Deploy incrementally





