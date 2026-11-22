<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AcademyTrainee extends Model
{
    use HasFactory;

    /**
     * Roles that represent a legitimate transition out of the Trainee state.
     * Matches the whitelist enforced in AcademyTraineesController::complete().
     */
    public const POST_TRAINEE_ROLES = ['Consultant', 'TeamDirector', 'JuniorDistrictDirector'];

    protected $fillable = [
        'candidate_id',
        'user_id',
        'class_id',
        'registration_date',
        'training_start_date',
        'training_end_date',
        'status',
    ];

    protected $casts = [
        'registration_date' => 'date',
        'training_start_date' => 'date',
        'training_end_date' => 'date',
    ];

    /**
     * Ensure an AcademyTrainee record exists and is active for this user.
     *
     * Used when the Trainee role is assigned outside the normal
     * AcademyCandidate::register() pipeline (e.g. CEO sets the role manually
     * from /equipa). Idempotent.
     *
     * Behaviour:
     * - Existing trainee already active (registered / in_training) → no-op.
     * - Existing trainee completed / failed → reopened as registered.
     * - No existing trainee → find or create a minimal AcademyCandidate
     *   (by lowercase email), then create the trainee record.
     */
    public static function ensureRecordFor(User $user): self
    {
        $existing = self::where('user_id', $user->id)->first();

        if ($existing) {
            if (in_array($existing->status, ['registered', 'in_training'], true)) {
                return $existing;
            }

            // Reopen a previously closed trainee.
            $existing->update([
                'status' => 'registered',
                'training_end_date' => null,
            ]);

            if ($existing->candidate && $existing->candidate->status !== 'registered') {
                $existing->candidate->update(['status' => 'registered']);
            }

            return $existing;
        }

        $email = Str::lower((string) $user->email);
        $candidate = AcademyCandidate::where('email', $email)->first();

        if (!$candidate) {
            $candidate = AcademyCandidate::create([
                'nome_completo' => $user->name,
                'email'         => $email,
                'contacto'      => $user->phone_number ?: 'por definir',
                'status'        => 'registered',
            ]);
        } elseif ($candidate->status !== 'registered') {
            $candidate->update(['status' => 'registered']);
        }

        $registrationDate = $user->register_date
            ?? ($user->created_at?->format('Y-m-d'))
            ?? Carbon::now()->format('Y-m-d');

        return self::create([
            'candidate_id'      => $candidate->id,
            'user_id'           => $user->id,
            'registration_date' => $registrationDate,
            'status'            => 'registered',
        ]);
    }

    /**
     * LF-100185 — sair da Academia leva os ficheiros do contrato com ele.
     *
     * A linha do contrato desaparece por cascata da base de dados (o formando é
     * apagado, ou o candidato acima dele), mas a cascata não corre eventos de
     * modelo e os ficheiros — contrato assinado e, sobretudo, a cópia do BI/CC —
     * ficavam no disco privado para sempre. Apagar aqui pelo modelo faz correr
     * AcademyConsultantContract::deleting, que limpa o disco.
     */
    protected static function booted(): void
    {
        static::deleting(function (self $trainee) {
            // LF-100203 — os documentos do formando (documents.trainee_id, ON
            // DELETE CASCADE) também pelo modelo: a cascata apagava as linhas e
            // deixava os ficheiros no disco sem nada que os encontrasse. Um
            // ficheiro que o disco recusa apagar trava o apagar do formando
            // (exceção), como em «Eliminar Processo». Primeiro os documentos:
            // se um falhar, o contrato ainda não foi tocado.
            \App\Services\DocumentStorageService::deleteDocumentsOrFail(
                Document::where('trainee_id', $trainee->id)->get()
            );

            AcademyConsultantContract::where('trainee_id', $trainee->id)
                ->get()
                ->each
                ->delete();
        });

        // LF-1161 — `users.academy_contract_id` (o cartão «O Meu Contrato»)
        // segue o estado do registo: a conversão escreve 'completed' por aqui
        // (AcademyTraineeConversionService, markCompletedDueToRoleChange — o
        // StaffController e o BackfillCompletedTrainees), e apagar o formando
        // tira-o. Só quando muda o que a regra lê.
        static::saved(function (self $trainee) {
            if ($trainee->wasRecentlyCreated || $trainee->wasChanged(['status', 'user_id'])) {
                \App\Support\ConsultantContractAccess::refresh($trainee->user_id);
                if ($trainee->wasChanged('user_id')) {
                    \App\Support\ConsultantContractAccess::refresh($trainee->getOriginal('user_id'));
                }
            }
        });
        static::deleted(function (self $trainee) {
            \App\Support\ConsultantContractAccess::refresh($trainee->user_id);
        });
    }

    /**
     * Close the academy record when the user's role is changed away from Trainee
     * to a valid post-Trainee role (Consultant / TeamDirector / JuniorDistrictDirector).
     *
     * Idempotent: already-completed or failed records are left untouched.
     */
    public function markCompletedDueToRoleChange(): bool
    {
        if (in_array($this->status, ['completed', 'failed'], true)) {
            return false;
        }

        $updates = ['status' => 'completed'];
        if (!$this->training_end_date) {
            $updates['training_end_date'] = Carbon::now()->format('Y-m-d');
        }
        $this->update($updates);

        if ($this->candidate && $this->candidate->status !== 'completed') {
            $this->candidate->update(['status' => 'completed']);
        }

        // LF-100185 — a role change from /equipa is a conversion too: the ID copy
        // delivered with the consultant contract has served its purpose and must
        // not stay readable (and later be stamped "expired") until the retention
        // window closes.
        AcademyConsultantContract::where('trainee_id', $this->id)
            ->whereNotNull('id_document_path')
            ->get()
            ->each(fn (AcademyConsultantContract $contract) => app(\App\Services\Academy\AcademyConsultantContractService::class)
                ->purgeIdDocument($contract, AcademyConsultantContract::PURGE_CONVERTED));

        return true;
    }

    public function candidate()
    {
        return $this->belongsTo(AcademyCandidate::class, 'candidate_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function currentClass()
    {
        return $this->belongsTo(AcademyClass::class, 'class_id');
    }

    public function enrollments()
    {
        return $this->hasMany(AcademyClassEnrollment::class, 'trainee_id');
    }

    /** LF-100440 — as turmas em que o formando está (exclui as que deixou). */
    public function activeEnrollments()
    {
        return $this->enrollments()->active();
    }

    public function quizAttempts()
    {
        return $this->hasMany(AcademyQuizAttempt::class, 'trainee_id');
    }

    public function documents()
    {
        return $this->hasMany(Document::class, 'trainee_id');
    }

    public function schedules()
    {
        return $this->hasMany(AcademySchedule::class, 'trainee_id');
    }

    /** LF-100170 — contrato de consultor (minuta → assinado → validado). */
    public function consultantContract()
    {
        return $this->hasOne(AcademyConsultantContract::class, 'trainee_id');
    }
}
