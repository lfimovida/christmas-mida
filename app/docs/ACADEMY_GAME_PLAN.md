# Academy Features - Game Plan

## Overview
This document outlines the implementation plan for the Academy (Academia) features based on the requirements and feedback provided.

## Key Decisions & Clarifications

✅ **Keep Simple Public Form** - Existing form (Nome Completo, Email, Contacto) is fine. Formadora contacts candidates to get remaining information  
✅ **Trainees become Users** - When candidates are registered, create User account with "Formando" role for platform access  
✅ **Terminology** - Use "trainee" in code for consistency (Portuguese "formando" in UI)  
✅ **Trainee Schedule Access** - Trainees need access to schedule to see their classes  
✅ **Modules System** - Classes belong to modules, evaluations are per module  
✅ **Quiz System** - Formadores create quizzes with questions (multiple choice, true/false, text), auto-validation for option questions  
✅ **Dual Evaluation** - Per module: quiz-based OR direct grade assignment by formador  
✅ **Documents** - Specific document types for formadora and trainee (see document types below)  
✅ **Diplomas** - Treat as document type (not separate system) - can be uploaded and assigned to trainees  
✅ **New Schedule System** - Separate from existing calendar, links formadores with trainees

## Current State Analysis

### Existing Infrastructure
- ✅ `AcademyDirector` role already exists
- ✅ Document management system exists (but no categories)
- ✅ Email notification system in place (`EmailNotificationService`)
- ✅ User role management via Spatie Permission
- ✅ Basic recruitment form exists (`RecrutamentoController`)
- ✅ Inertia.js frontend (React/Vue)

### Missing Components
- ❌ Academy-specific models (Formando, Formador, Turma, etc.)
- ❌ Document categories for academy
- ❌ Academy-specific routes and controllers
- ❌ Email templates for academy workflow
- ❌ Frontend pages for academy management

---

## Database Schema Design

### 1. Academy Candidates (Candidatos)
**Table: `academy_candidates`**
```sql
- id
- nome_completo
- data_nascimento
- morada
- codigo_postal
- nif
- numero_cc (Cartão de Cidadão completo)
- validade_cc (Data de validade)
- telemovel
- email
- cargo_pretendido (Consultor, Diretor de Equipa, Diretor Distrito Júnior)
- nome_de (optional, can be "SEM DE")
- nome_ddj (required)
- nome_coordenador
- localidade
- status (pending, registered, rejected, in_training, completed)
- created_at
- updated_at
```

### 2. Academy Trainees (Formandos/Trainees)
**Table: `academy_trainees`** (extends candidates when registered)
```sql
- id
- candidate_id (FK to academy_candidates)
- user_id (FK to users, nullable - created when registered)
- turma_id (FK to academy_classes)
- registration_date
- training_start_date
- training_end_date
- status (registered, in_training, completed, failed)
- created_at
- updated_at
```

### 3. Academy Trainers (Formadores)
**Table: `academy_trainers`**
```sql
- id
- user_id (FK to users - formadores are users with specific role/permission)
- specialization (optional)
- is_active
- created_at
- updated_at
```

### 4. Academy Modules
**Table: `academy_modules`**
```sql
- id
- nome
- descricao (nullable)
- ordem (for ordering modules)
- is_active
- created_at
- updated_at
```

### 5. Academy Classes (Turmas)
**Table: `academy_classes`**
```sql
- id
- nome
- module_id (FK to academy_modules - classes belong to modules)
- tipo (consultor, diretor_equipa, diretor_distrito)
- formador_id (FK to academy_trainers)
- start_date
- end_date
- status (scheduled, in_progress, completed, cancelled)
- created_at
- updated_at
```

### 6. Academy Class Enrollments
**Table: `academy_class_enrollments`**
```sql
- id
- class_id (FK to academy_classes)
- trainee_id (FK to academy_trainees)
- enrollment_date
- attendance_count
- absences_count
- status (enrolled, completed, dropped)
- created_at
- updated_at
```

### 7. Academy Quizzes
**Table: `academy_quizzes`**
```sql
- id
- module_id (FK to academy_modules)
- formador_id (FK to academy_trainers - creator)
- titulo
- descricao (nullable)
- tempo_limite (time limit in minutes, nullable)
- pontuacao_maxima
- is_active
- created_at
- updated_at
```

### 8. Academy Quiz Questions
**Table: `academy_quiz_questions`**
```sql
- id
- quiz_id (FK to academy_quizzes)
- pergunta (question text)
- tipo (multiple_choice, true_false, text)
- ordem
- pontuacao (points for this question)
- created_at
- updated_at
```

### 9. Academy Quiz Question Options
**Table: `academy_quiz_question_options`**
```sql
- id
- question_id (FK to academy_quiz_questions)
- opcao (option text)
- is_correct (boolean - for auto-validation)
- ordem
- created_at
- updated_at
```

### 10. Academy Quiz Attempts
**Table: `academy_quiz_attempts`**
```sql
- id
- quiz_id (FK to academy_quizzes)
- trainee_id (FK to academy_trainees)
- enrollment_id (FK to academy_class_enrollments)
- started_at
- completed_at (nullable)
- score (auto-calculated for option questions, nullable for text questions)
- status (in_progress, completed, graded)
- evaluated_by (FK to users - formador who graded, nullable)
- evaluated_at (nullable)
- created_at
- updated_at
```

### 11. Academy Quiz Attempt Answers
**Table: `academy_quiz_attempt_answers`**
```sql
- id
- attempt_id (FK to academy_quiz_attempts)
- question_id (FK to academy_quiz_questions)
- selected_option_id (FK to academy_quiz_question_options, nullable - for multiple choice)
- text_answer (nullable - for text questions)
- is_correct (boolean - auto-validated for option questions, nullable for text)
- pontuacao_obtida (points obtained for this answer)
- created_at
- updated_at
```

### 12. Academy Module Evaluations
**Table: `academy_module_evaluations`**
```sql
- id
- enrollment_id (FK to academy_class_enrollments)
- module_id (FK to academy_modules)
- evaluation_type (quiz, direct_grade)
- quiz_attempt_id (FK to academy_quiz_attempts, nullable - if evaluation_type is quiz)
- grade (direct grade, nullable - if evaluation_type is direct_grade)
- notes (nullable)
- evaluated_by (FK to users - formador)
- evaluation_date
- created_at
- updated_at
```

### 13. Academy Email History
**Table: `academy_email_history`**
```sql
- id
- candidate_id (FK to academy_candidates)
- email_type (1st_email, 2nd_email, refusal, welcome, training_start)
- sent_at
- sent_by (FK to users)
- created_at
- updated_at
```

### 14. Academy Documents (Use existing documents table with extensions)
**Extend `documents` table:**
```sql
- category (nullable string) - Academy categories: Formações, Acompanhamento, Diverso, Campanhas Ativas, Formulários, Documento Orientador, Diplomas
- academy_specific (boolean, default false)
- assigned_role (nullable string - for role-based filtering: Formando, Formador, etc.)
- document_type (nullable string) - For candidate documents: cc_copy, criminal_record, iban_proof, payment_proof, education_certificate, diploma
- candidate_id (FK to academy_candidates, nullable)
- trainee_id (FK to academy_trainees, nullable)
```

**Note:** Use existing `documents` table, don't create separate `academy_documents` table. Diplomas are just documents with category "Diplomas" and document_type "diploma".

---

## Models to Create

1. **AcademyCandidate** (`Models/AcademyCandidate.php`)
   - Relationships: hasMany documents, hasOne trainee, hasMany emailHistory
   - Methods: `register()`, `reject()`, `getStatus()`

2. **AcademyTrainee** (`Models/AcademyTrainee.php`)
   - Relationships: belongsTo candidate, belongsTo user, hasMany enrollments, hasMany quizAttempts, hasMany documents
   - Note: When candidate is registered, a User is created with "Formando" role
   - Trainees can access schedule to see their classes

3. **AcademyTrainer** (`Models/AcademyTrainer.php`)
   - Relationships: belongsTo user, hasMany classes, hasMany quizzes

4. **AcademyModule** (`Models/AcademyModule.php`)
   - Relationships: hasMany classes, hasMany quizzes, hasMany evaluations

5. **AcademyClass** (`Models/AcademyClass.php`)
   - Relationships: belongsTo module, belongsTo trainer, hasMany enrollments, hasMany trainees

6. **AcademyClassEnrollment** (`Models/AcademyClassEnrollment.php`)
   - Relationships: belongsTo class, belongsTo trainee, hasMany evaluations, hasMany quizAttempts

7. **AcademyQuiz** (`Models/AcademyQuiz.php`)
   - Relationships: belongsTo module, belongsTo formador, hasMany questions, hasMany attempts

8. **AcademyQuizQuestion** (`Models/AcademyQuizQuestion.php`)
   - Relationships: belongsTo quiz, hasMany options, hasMany attemptAnswers

9. **AcademyQuizQuestionOption** (`Models/AcademyQuizQuestionOption.php`)
   - Relationships: belongsTo question

10. **AcademyQuizAttempt** (`Models/AcademyQuizAttempt.php`)
    - Relationships: belongsTo quiz, belongsTo trainee, belongsTo enrollment, belongsTo evaluator, hasMany answers

11. **AcademyQuizAttemptAnswer** (`Models/AcademyQuizAttemptAnswer.php`)
    - Relationships: belongsTo attempt, belongsTo question, belongsTo selectedOption

12. **AcademyModuleEvaluation** (`Models/AcademyModuleEvaluation.php`)
    - Relationships: belongsTo enrollment, belongsTo module, belongsTo quizAttempt (nullable), belongsTo evaluator

13. **AcademyEmailHistory** (`Models/AcademyEmailHistory.php`)
    - Relationships: belongsTo candidate, belongsTo sender (user)

**Note:** Use existing `Document` model, extend with academy-specific relationships and scopes

---

## Controllers to Create

1. **AcademyController** - Main dashboard
   - `index()` - Dashboard with stats
   - `dashboard()` - Dashboard data (formandos count, formadores count, formações deste mês)

2. **AcademyCandidatesController**
   - `index()` - List candidates
   - `show($id)` - Candidate details
   - `register($id)` - Register candidate (create user with Formando role, send welcome email)
   - `reject($id)` - Reject candidate (send refusal email)
   - `store()` - Store from expanded public form submission

3. **AcademyModulesController**
   - `index()` - List modules
   - `create()` - Create new module
   - `store()` - Store new module
   - `edit($id)` - Edit module
   - `update($id)` - Update module

4. **AcademyClassesController** (Turmas)
   - `index()` - List classes
   - `show($id)` - Class details with trainees and evaluations per module
   - `create()` - Create new class (assign to module)
   - `store()` - Store new class
   - `edit($id)` - Edit class
   - `update($id)` - Update class

5. **AcademyTraineesController**
   - `index()` - List trainees
   - `show($id)` - Trainee details with evaluations per module and absences

6. **AcademyQuizzesController**
   - `index()` - List quizzes
   - `create()` - Create new quiz (formador creates quiz for a module)
   - `store()` - Store new quiz with questions and options
   - `show($id)` - Quiz details with questions
   - `edit($id)` - Edit quiz
   - `update($id)` - Update quiz
   - `assign($id)` - Assign quiz to trainees/enrollments

7. **AcademyQuizAttemptsController**
   - `start($quizId)` - Trainee starts quiz attempt
   - `submit($attemptId)` - Submit quiz attempt (auto-validate option questions)
   - `grade($attemptId)` - Formador grades text questions and finalizes grade
   - `show($attemptId)` - View quiz attempt results

8. **AcademyModuleEvaluationsController**
   - `store()` - Create evaluation (quiz-based or direct grade)
   - `update($id)` - Update evaluation
   - `createDirectGrade()` - Create direct grade evaluation for a module

9. **AcademyDocumentsController** (extends DocumentsController)
   - `index()` - List academy documents with categories
   - `store()` - Upload document with category, type, and role assignment
   - **Categories:** Formações, Acompanhamento, Diverso, Campanhas Ativas, Formulários, Documento Orientador, Diplomas
   - **Document Types (for candidates):** cc_copy, criminal_record, iban_proof, payment_proof, education_certificate
   - **Document Types (for trainees):** diploma, training_material, evaluation, other
   - **Role Assignment:** Assign to Formando role (trainees) or Formador role (trainers)
   - Trainees can view documents assigned to their role

10. **AcademyScheduleController** (Calendário)
    - `index()` - Schedule view linking formadores with trainees (new system)
    - `create()` - Create schedule entry
    - `store()` - Store schedule entry
    - `update($id)` - Update schedule entry
    - `delete($id)` - Delete schedule entry
    - **Trainee Access:** Trainees can view schedule to see their classes

**Note:** Diplomas are handled through AcademyDocumentsController as documents with category "Diplomas"

---

## Email Workflow

### Email Types to Implement

1. **1st Email (Registration Request)**
   - Trigger: When candidate submits form
   - Recipient: Candidate email
   - Template: `emails.academy.registration-request`

2. **2nd Email (Reminder)**
   - Trigger: Manual or scheduled reminder
   - Recipient: Candidate email
   - Template: `emails.academy.reminder`

3. **Refusal Email**
   - Trigger: When candidate is rejected
   - Recipient: Candidate email
   - Template: `emails.academy.refusal`

4. **Welcome Email**
   - Trigger: When candidate is registered (user created)
   - Recipient: New user email
   - Template: `emails.academy.welcome`

5. **Training Start Email**
   - Trigger: When training start date is set
   - Recipient: Trainee email
   - Template: `emails.academy.training-start`

### Email Notification Types to Add
- `academy_registration_request`
- `academy_reminder`
- `academy_refusal`
- `academy_welcome`
- `academy_training_start`

---

## Routes Structure

```php
Route::middleware(['auth', 'role:AcademyDirector'])->prefix('academia')->group(function () {
    // Dashboard
    Route::get('/', [AcademyController::class, 'index'])->name('academy.index');
    Route::get('/dashboard', [AcademyController::class, 'dashboard'])->name('academy.dashboard');
    
    // Candidates
    Route::get('/candidatos', [AcademyCandidatesController::class, 'index'])->name('academy.candidates.index');
    Route::get('/candidatos/{id}', [AcademyCandidatesController::class, 'show'])->name('academy.candidates.show');
    Route::post('/candidatos/{id}/registar', [AcademyCandidatesController::class, 'register'])->name('academy.candidates.register');
    Route::post('/candidatos/{id}/recusar', [AcademyCandidatesController::class, 'reject'])->name('academy.candidates.reject');
    Route::post('/candidatos/{id}/enviar-email', [AcademyCandidatesController::class, 'sendEmail'])->name('academy.candidates.send-email');
    
    // Modules
    Route::get('/modulos', [AcademyModulesController::class, 'index'])->name('academy.modules.index');
    Route::get('/modulos/criar', [AcademyModulesController::class, 'create'])->name('academy.modules.create');
    Route::post('/modulos', [AcademyModulesController::class, 'store'])->name('academy.modules.store');
    Route::get('/modulos/{id}/editar', [AcademyModulesController::class, 'edit'])->name('academy.modules.edit');
    Route::patch('/modulos/{id}', [AcademyModulesController::class, 'update'])->name('academy.modules.update');
    
    // Classes (Turmas)
    Route::get('/turmas', [AcademyClassesController::class, 'index'])->name('academy.classes.index');
    Route::get('/turmas/criar', [AcademyClassesController::class, 'create'])->name('academy.classes.create');
    Route::post('/turmas', [AcademyClassesController::class, 'store'])->name('academy.classes.store');
    Route::get('/turmas/{id}', [AcademyClassesController::class, 'show'])->name('academy.classes.show');
    Route::get('/turmas/{id}/editar', [AcademyClassesController::class, 'edit'])->name('academy.classes.edit');
    Route::patch('/turmas/{id}', [AcademyClassesController::class, 'update'])->name('academy.classes.update');
    
    // Trainees (Formandos)
    Route::get('/formandos', [AcademyTraineesController::class, 'index'])->name('academy.trainees.index');
    Route::get('/formandos/{id}', [AcademyTraineesController::class, 'show'])->name('academy.trainees.show');
    
    // Quizzes
    Route::get('/quizzes', [AcademyQuizzesController::class, 'index'])->name('academy.quizzes.index');
    Route::get('/quizzes/criar', [AcademyQuizzesController::class, 'create'])->name('academy.quizzes.create');
    Route::post('/quizzes', [AcademyQuizzesController::class, 'store'])->name('academy.quizzes.store');
    Route::get('/quizzes/{id}', [AcademyQuizzesController::class, 'show'])->name('academy.quizzes.show');
    Route::get('/quizzes/{id}/editar', [AcademyQuizzesController::class, 'edit'])->name('academy.quizzes.edit');
    Route::patch('/quizzes/{id}', [AcademyQuizzesController::class, 'update'])->name('academy.quizzes.update');
    Route::post('/quizzes/{id}/atribuir', [AcademyQuizzesController::class, 'assign'])->name('academy.quizzes.assign');
    
    // Quiz Attempts (Formandos can access their own)
    Route::post('/quizzes/{quizId}/iniciar', [AcademyQuizAttemptsController::class, 'start'])->name('academy.quizzes.start');
    Route::post('/tentativas/{attemptId}/submeter', [AcademyQuizAttemptsController::class, 'submit'])->name('academy.quiz-attempts.submit');
    Route::get('/tentativas/{attemptId}', [AcademyQuizAttemptsController::class, 'show'])->name('academy.quiz-attempts.show');
    Route::post('/tentativas/{attemptId}/avaliar', [AcademyQuizAttemptsController::class, 'grade'])->name('academy.quiz-attempts.grade');
    
    // Module Evaluations
    Route::post('/avaliacoes', [AcademyModuleEvaluationsController::class, 'store'])->name('academy.evaluations.store');
    Route::post('/avaliacoes/nota-direta', [AcademyModuleEvaluationsController::class, 'createDirectGrade'])->name('academy.evaluations.direct-grade');
    Route::patch('/avaliacoes/{id}', [AcademyModuleEvaluationsController::class, 'update'])->name('academy.evaluations.update');
    
    // Documents
    Route::get('/documentos', [AcademyDocumentsController::class, 'index'])->name('academy.documents.index');
    Route::post('/documentos', [AcademyDocumentsController::class, 'store'])->name('academy.documents.store');
    Route::get('/documentos/{id}/descarregar', [AcademyDocumentsController::class, 'download'])->name('academy.documents.download');
    
    // Schedule
    Route::get('/calendario', [AcademyScheduleController::class, 'index'])->name('academy.schedule.index');
    Route::post('/calendario', [AcademyScheduleController::class, 'store'])->name('academy.schedule.store');
    Route::patch('/calendario/{id}', [AcademyScheduleController::class, 'update'])->name('academy.schedule.update');
    Route::delete('/calendario/{id}', [AcademyScheduleController::class, 'destroy'])->name('academy.schedule.destroy');
});

// Trainee routes (Formando role)
Route::middleware(['auth', 'role:Formando'])->prefix('academia')->group(function () {
    // Trainees can view their own schedule
    Route::get('/meu-calendario', [AcademyScheduleController::class, 'traineeSchedule'])->name('academy.trainee.schedule');
    
    // Trainees can view their documents
    Route::get('/meus-documentos', [AcademyDocumentsController::class, 'traineeDocuments'])->name('academy.trainee.documents');
    
    // Trainees can view their progress
    Route::get('/meu-progresso', [AcademyTraineesController::class, 'myProgress'])->name('academy.trainee.progress');
    
    // Trainees can take quizzes
    Route::get('/meus-quizzes', [AcademyQuizzesController::class, 'traineeQuizzes'])->name('academy.trainee.quizzes');
});

// Public route for expanded candidate form submission
Route::post('/recrutamento', [AcademyCandidatesController::class, 'store'])->name('academy.candidates.store');
```

---

## Frontend Pages (Inertia.js)

### 1. Dashboard (`resources/js/Pages/Academy/Dashboard.tsx`)
- Stats cards: Number of formandos, formadores, formações deste mês
- Graph: Last formações de consultores and diretores with attendance/absences
- Calendar: Scheduled formações
- Performance: Last turma performance
- Academy objectives

### 2. Candidates (`resources/js/Pages/Academy/Candidates/Index.tsx`)
- List of candidates with filters
- Status badges
- Actions: View details, Register, Contact, Reject

### 3. Candidate Details (`resources/js/Pages/Academy/Candidates/Show.tsx`)
- Full candidate information
- Uploaded documents list
- Email history timeline
- Actions: Register, Reject, Send Email, Contact

### 4. Modules (`resources/js/Pages/Academy/Modules/Index.tsx`)
- List of modules
- Create/edit modules

### 5. Classes/Turmas (`resources/js/Pages/Academy/Classes/Index.tsx`)
- List of classes
- Filter by module, type, status, date

### 6. Class Details (`resources/js/Pages/Academy/Classes/Show.tsx`)
- Class information (shows module)
- List of enrolled trainees
- Evaluation per module for each trainee (quiz or direct grade)
- Absences count per trainee
- Actions: Add evaluation, Update attendance, Assign quiz

### 7. Trainees (`resources/js/Pages/Academy/Trainees/Index.tsx`)
- List of trainees
- Filter by status, class, etc.

### 8. Trainee Details (`resources/js/Pages/Academy/Trainees/Show.tsx`)
- Trainee information
- Evaluation per module (quiz results or direct grades)
- Number of absences
- Class history
- Access to assigned quizzes

### 9. Quizzes (`resources/js/Pages/Academy/Quizzes/Index.tsx`)
- List of quizzes (formadores see their quizzes)
- Filter by module
- Actions: Create, Edit, Assign to trainees

### 10. Quiz Create/Edit (`resources/js/Pages/Academy/Quizzes/Create.tsx` / `Edit.tsx`)
- Quiz details (title, description, time limit, max score)
- Add/edit questions
- For each question: type (multiple choice, true/false, text), points
- For multiple choice: add options, mark correct answer
- Auto-validation for option-based questions

### 11. Quiz Attempt (`resources/js/Pages/Academy/Quizzes/Attempt.tsx`)
- Trainee view to take quiz
- Timer (if time limit set)
- Submit answers
- Auto-validation for option questions
- Formador can review and grade text questions

### 12. Quiz Results (`resources/js/Pages/Academy/Quizzes/Results.tsx`)
- View quiz attempt results
- Show correct/incorrect answers for option questions
- Formador can grade text questions and finalize grade

### 13. Documents (`resources/js/Pages/Academy/Documents/Index.tsx`)
- List of academy documents
- Filter by category:
  - Formações
  - Acompanhamento
  - Diverso
  - Campanhas Ativas
  - Formulários
  - Documento Orientador
  - Diplomas
- Filter by assigned role (formandos)
- Upload new document

### 14. Schedule (`resources/js/Pages/Academy/Schedule/Index.tsx`)
- Calendar view (formadora view)
- Link formadores with trainees
- Schedule formações

### 15. Trainee Schedule (`resources/js/Pages/Academy/Trainee/Schedule.tsx`)
- Trainee view of their classes
- Calendar showing their scheduled formações
- Accessible to trainees (Formando role)

### 16. Trainee Documents (`resources/js/Pages/Academy/Trainee/Documents.tsx`)
- Trainee view of documents assigned to them
- Filter by category
- Download/view documents

### 17. Trainee Progress (`resources/js/Pages/Academy/Trainee/Progress.tsx`)
- Trainee view of their progress
- Evaluations per module
- Quiz results
- Attendance summary

**Note:** Diplomas are shown in Documents page filtered by category "Diplomas"

---

## Implementation Phases

### Phase 1: Foundation (Week 1)
1. ✅ Create database migrations for all academy tables
2. ✅ Create all models with relationships
3. ✅ Create base controllers structure
4. ✅ Set up routes
5. ✅ Create middleware for AcademyDirector access

### Phase 2: Candidates Management (Week 2)
1. ✅ Keep existing simple public form (nome, email, contacto)
2. ✅ Update RecrutamentoController to create AcademyCandidate with basic info
3. ✅ Create candidates list page
4. ✅ Create candidate details page (formadora can edit/add remaining info)
5. ✅ Document upload for candidates (formadora uploads after contacting candidate)
6. ✅ Implement candidate registration (create user with Formando role)
7. ✅ Implement candidate rejection

### Phase 3: Email Workflow (Week 2-3)
1. ✅ Create email templates
2. ✅ Implement email notification types
3. ✅ Implement email sending logic
4. ✅ Email history tracking
5. ✅ Email scheduling/reminders

### Phase 4: Modules, Classes & Training (Week 3-4)
1. ✅ Create modules management
2. ✅ Create classes management (assign to modules)
3. ✅ Enroll trainees to classes
4. ✅ Schedule management (new system)
5. ✅ Attendance tracking
6. ✅ Quiz system (create, assign, take, auto-validate)
7. ✅ Module evaluation system (quiz-based and direct grade)

### Phase 5: Documents & Diplomas (Week 4)
1. ✅ Extend documents system with categories
2. ✅ Role-based document assignment (Formando role)
3. ✅ Academy-specific document categories
4. ✅ Diploma upload functionality (no generation)

### Phase 6: Dashboard & Reporting (Week 5)
1. ✅ Dashboard statistics
2. ✅ Graphs and charts
3. ✅ Performance metrics
4. ✅ Calendar integration

### Phase 7: Testing & Refinement (Week 6)
1. ✅ End-to-end testing
2. ✅ Bug fixes
3. ✅ UI/UX improvements
4. ✅ Documentation

---

## Public Form Integration

### Keep Existing Simple Form
- Current form has: nomeCompleto, email, contacto
- **Keep form as-is** - it's simple and appropriate
- Formadora (trainer) will contact candidates to collect remaining information:
  - Nome do Diretor de Equipa (DE) - optional, can be "SEM DE"
  - Nome do Diretor de Distrito Júnior (DDJ) - required
  - Nome Completo do novo Formando - required
  - Data de Nascimento - required
  - Morada - required
  - Código Postal - required
  - NIF - required
  - Nº Cartão de Cidadão (completo) - required
  - Data de validade do CC - required
  - Número de Telemóvel - required
  - Cargo a desempenhar? (Consultor, Diretor de Equipa, Diretor Distrito Júnior) - required
  - Document uploads (PDF, max 10MB each):
    - Cópia do Cartão de Cidadão (frente e verso)
    - Registo Criminal Atualizado
    - Comprovativo de IBAN com nome
    - Comprovativo do pagamento 50€
    - Certificado de Habilitações Literárias (optional)
- Update `RecrutamentoController::store()` to create `AcademyCandidate` with basic info (nome, email, contacto)
- Form submission creates candidate with status "pending"
- Formadora can then edit candidate record to add remaining information and upload documents

---

## Role Management

### New Roles to Create
- **Formando** - Trainee role
  - When candidate is registered, a User is created with "Formando" role
  - Formandos have access to private platform
  - Can view their own documents, progress, assigned quizzes
  - Can take quizzes assigned to them

### Formadores (Trainers)
- Formadores are existing users (AcademyDirector or users with specific permission)
- Can create quizzes for modules
- Can assign quizzes to trainees
- Can grade quiz attempts (especially text questions)
- Can assign direct grades per module
- Can view and manage their classes

### Role Transitions
- Candidate → Formando (when registered - user created with Formando role)
- Formando → Consultant/TeamDirector/JuniorDistrictDirector (when training completed - role updated)

---

## Key Features Summary

1. **Candidate Management**
   - Simple public form submission (nome, email, contacto)
   - Formadora contacts candidate to collect remaining information
   - Formadora can edit candidate record to add full details
   - Document upload by formadora (CC, criminal record, IBAN, payment proof, education certificate)
   - Email workflow (1st email, 2nd email, refusal, welcome, training start)
   - Registration process (create user account with Formando role)

2. **Training Management**
   - Module creation and management
   - Class (Turma) creation and management (classes belong to modules)
   - Trainee enrollment
   - Attendance tracking
   - **Quiz System:**
     - Formadores create quizzes for modules
     - Add questions (multiple choice, true/false, text)
     - Mark correct answers for option questions (auto-validation)
     - Assign quizzes to trainees
     - Trainees take quizzes
     - Auto-validation for option questions
     - Formadores grade text questions and finalize grades
   - **Module Evaluations:**
     - Per module evaluation (quiz-based or direct grade)
     - Formadores can assign direct grades per module
     - Track evaluations per trainee per module
   - Schedule management (new system)

3. **Document Management**
   - Academy-specific categories: Formações, Acompanhamento, Diverso, Campanhas Ativas, Formulários, Documento Orientador, Diplomas
   - Document types: cc_copy, criminal_record, iban_proof, payment_proof, education_certificate, diploma, training_material, evaluation, other
   - Role-based assignment (Formando role for trainees, Formador role for trainers)
   - Trainees can view documents assigned to their role
   - Diplomas are documents with category "Diplomas" (no separate system)
   - Document upload and organization

4. **Reporting & Analytics**
   - Dashboard with statistics
   - Performance graphs
   - Attendance tracking
   - Training completion rates

5. **Diploma Management**
   - Diplomas are documents with category "Diplomas" and document_type "diploma"
   - Upload diplomas for completed trainees (no generation)
   - Assign to trainee (via role assignment)
   - Trainees can view their diplomas in documents section

---

## Technical Considerations

1. **File Storage**
   - Use Laravel Storage for candidate documents
   - Organize by candidate ID: `academy/candidates/{candidate_id}/documents/`

2. **Email Templates**
   - Use Laravel Mail with Blade templates
   - Support for Portuguese language
   - Include academy branding

3. **Permissions**
   - AcademyDirector role has full access
   - Formadores (users with trainer permission) can:
     - Create quizzes for modules
     - Assign quizzes to trainees
     - Grade quiz attempts
     - Assign direct grades per module
     - View/edit their classes
   - Trainees (users with Formando role) can:
     - Access private platform
     - View their schedule (their classes)
     - View documents assigned to Formando role
     - View their progress and evaluations
     - Take assigned quizzes
     - View quiz results

4. **Data Validation**
   - Validate NIF format
   - Validate CC number format
   - Validate email addresses
   - Validate file uploads (PDF, max 10MB)

5. **Security**
   - Secure file uploads
   - Role-based access control
   - Audit trail for candidate status changes
   - Email history logging

---

## Next Steps

1. Review and approve this game plan
2. Set up development environment
3. Start with Phase 1 (Foundation)
4. Iterate based on feedback

---

## Key Implementation Details

### Quiz System Workflow
1. **Formador creates quiz:**
   - Select module
   - Add title, description, time limit (optional), max score
   - Add questions:
     - Multiple choice: Add options, mark correct answer(s)
     - True/False: Add options (True/False), mark correct
     - Text: Open-ended question (requires manual grading)
   - Save quiz

2. **Formador assigns quiz:**
   - Select quiz
   - Assign to specific trainees or enrollments
   - Set deadline (optional)

3. **Trainee takes quiz:**
   - See assigned quizzes
   - Start quiz (timer starts if time limit set)
   - Answer questions
   - Submit quiz

4. **Auto-validation:**
   - Option-based questions (multiple choice, true/false) are auto-validated
   - Score calculated automatically
   - Text questions marked as "pending grading"

5. **Formador grades:**
   - Review quiz attempts
   - Grade text questions
   - Adjust scores if needed
   - Finalize grade

6. **Module Evaluation:**
   - Evaluation can be based on quiz attempt OR direct grade
   - Formador can assign direct grade per module without quiz
   - Each trainee has one evaluation per module per enrollment

### Trainee User Creation
- When candidate is registered:
  - Create User with email from candidate
  - Assign "Formando" role
  - Set password (can be temporary, user resets on first login)
  - Link User to AcademyTrainee
  - Send welcome email with login credentials
  - Trainee can now access private platform:
    - View their schedule (classes)
    - View their documents
    - View their progress
    - Take assigned quizzes

### Schedule System
- New system (no integration with existing calendar)
- Link formadores with trainees
- Schedule formações (training sessions)
- Calendar view for academy-specific scheduling
- **Trainee Access:** Trainees can view their own schedule to see their classes

