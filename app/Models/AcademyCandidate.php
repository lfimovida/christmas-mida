<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use App\Models\User;
use App\Models\RoleHistory;
use App\Services\UserPasswordService;

class AcademyCandidate extends Model
{
    use HasFactory;

    protected $fillable = [
        'nome_completo',
        'email',
        'contacto',
        'data_nascimento',
        'morada',
        'codigo_postal',
        'nif',
        'numero_cc',
        'validade_cc',
        'telemovel',
        'cargo_pretendido',
        'nome_de',
        'nome_ddj',
        'nome_coordenador',
        'localidade',
        'status',
        'referrer_id',
        'owner_id',
        'recruitment_stage',
    ];

    protected $casts = [
        'data_nascimento' => 'date:Y-m-d',
        'validade_cc' => 'date:Y-m-d',
    ];

    /**
     * LF-100185 — apagar o candidato apaga os formandos pelo MODELO.
     *
     * A migração dos formandos tem onDelete('cascade') sobre o candidato: a
     * base de dados apagaria a linha do formando (e, por cascata, a do
     * contrato) sem correr um único evento de modelo, deixando o contrato
     * assinado e a cópia do BI/CC no disco privado. Apagando aqui, a cadeia
     * AcademyTrainee::deleting → AcademyConsultantContract::deleting limpa os
     * ficheiros antes de a cascata chegar às linhas.
     */
    protected static function booted(): void
    {
        static::deleting(function (self $candidate) {
            AcademyTrainee::where('candidate_id', $candidate->id)
                ->get()
                ->each
                ->delete();

            // LF-319 — os documentos do candidato (currículo do formulário
            // público, CC, certidões) também pelo modelo: a cascata da base de
            // dados apagava só as linhas e deixava os ficheiros no disco privado,
            // sem nada que os encontrasse depois. Em dev (MyISAM) nem as linhas.
            Document::where('candidate_id', $candidate->id)
                ->get()
                ->each(function (Document $document) {
                    \App\Services\DocumentStorageService::deleteFile($document->path);
                    $document->delete();
                });

            // LF-100644 (auditoria run 2, #37) — as notas de entrevista (texto
            // livre sobre a pessoa) e o histórico de emails também aqui: só a
            // FK em cascata as apagava, e em MyISAM não há cascata.
            CandidateNote::where('candidate_id', $candidate->id)->delete();
            AcademyEmailHistory::where('candidate_id', $candidate->id)->delete();
        });
    }

    /**
     * LF-100644 — apagar o candidato e escrever-lhe notas/histórico de emails
     * passam pela mesma tranca (CandidateNote/AcademyEmailHistory::save). Um
     * writer que leu o candidato antes do apagamento volta a confirmar, debaixo
     * da tranca, que ele ainda existe; o apagamento só começa depois de a
     * escrita em curso acabar. Tranca com nome (GET_LOCK) e não transação:
     * candidate_notes é MyISAM.
     */
    public function delete()
    {
        return self::underLock((int) $this->getKey(), fn () => parent::delete());
    }

    /** Corre `$write` só se o candidato ainda existir, debaixo da tranca dele. */
    public static function whileExists(int $id, callable $write): mixed
    {
        return self::underLock($id, function () use ($id, $write) {
            if (! self::query()->whereKey($id)->exists()) {
                throw (new \Illuminate\Database\Eloquent\ModelNotFoundException)->setModel(self::class, [$id]);
            }

            return $write();
        });
    }

    private static function underLock(int $id, callable $callback): mixed
    {
        $db = \Illuminate\Support\Facades\DB::connection();
        $name = 'academy-candidate:'.substr(hash('sha256', $db->getDatabaseName()), 0, 16).':'.$id;
        if ((int) ($db->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$name])->acquired ?? 0) !== 1) {
            throw new \RuntimeException('O candidato está ocupado; tente novamente.');
        }
        try {
            return $callback();
        } finally {
            $db->select('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    /**
     * Pre-formando recruitment funnel (only meaningful while status = 'pending').
     * The director tier moves the candidate along these; the academy transition
     * out of 'pending' (register → formando) stays with Academia/CEO.
     */
    public const RECRUITMENT_STAGES = ['novo', 'entrevista', 'documentacao', 'pronto'];

    public function trainee()
    {
        return $this->hasOne(AcademyTrainee::class, 'candidate_id');
    }

    public function documents()
    {
        return $this->hasMany(Document::class, 'candidate_id');
    }

    public function emailHistory()
    {
        return $this->hasMany(AcademyEmailHistory::class, 'candidate_id');
    }

    public function notes()
    {
        return $this->hasMany(CandidateNote::class, 'candidate_id');
    }

    public function referrer()
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    /**
     * The director accountable for this candidate (Package U). Distinct from the
     * referrer, which stays informational.
     */
    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function register()
    {
        // Check if already has a trainee record
        if ($this->trainee) {
            throw new \Exception('Este candidato já foi inscrito.');
        }

        // Check if user with this email already exists
        $existingUser = User::where('email', Str::lower($this->email))->first();
        $isNewUser = false;

        if ($existingUser) {
            // User already exists - check if they're already a trainee
            $existingTrainee = AcademyTrainee::where('user_id', $existingUser->id)->first();
            if ($existingTrainee) {
                throw new \Exception('Já existe um formando com este email.');
            }

            // Link existing user to this candidate as trainee
            $user = $existingUser;
            $user->assignRole('Trainee');
        } else {
            // Create new user with random password; store email in lowercase for consistency (no duplicate emails with different case)
            $user = User::create([
                'name' => $this->nome_completo,
                'email' => Str::lower($this->email),
                'password' => Str::random(32), // hashed cast handles hashing automatically
                'register_date' => now(),
            ]);
            $user->assignRole('Trainee');
            $isNewUser = true;
        }

        $trainee = AcademyTrainee::create([
            'candidate_id' => $this->id,
            'user_id' => $user->id,
            'registration_date' => now(),
            'status' => 'registered',
        ]);

        $this->update(['status' => 'registered']);

        // Close any existing open RoleHistory entry (for existing users switching to Trainee)
        $existingRH = RoleHistory::where('user_id', $user->id)->whereNull('end_date')->first();
        if ($existingRH) {
            $existingRH->update(['end_date' => now()->format('Y-m-d')]);
        }

        // Create RoleHistory entry for Trainee role
        RoleHistory::create([
            'user_id'            => $user->id,
            'role_name'          => 'Trainee',
            'start_date'         => now()->format('Y-m-d'),
            'end_date'           => null,
            'changed_by_user_id' => Auth::id(),
            'notes'              => 'Inscrito na Academia.',
        ]);

        // Send trainee registered notification
        try {
            \App\Services\EmailNotificationService::send('trainee_registered', [
                'trainee_id' => $trainee->id,
                'candidate_id' => $this->id,
                'user_name' => $user->name,
                'user_email' => $user->email,
            ], null, $user->email);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send trainee registered notification: ' . $e->getMessage());
        }

        // Send set password email to new trainee
        if ($isNewUser) {
            UserPasswordService::sendSetPasswordEmail($user, true);
        }

        return $trainee;
    }

    public function reject()
    {
        $this->update(['status' => 'rejected']);
    }
}
