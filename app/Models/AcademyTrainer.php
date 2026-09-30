<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyTrainer extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'specialization',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * LF-100413 — o registo de formador de um utilizador, criado se faltar.
     * Chamado quando o papel Trainer é atribuído (User::assignRole/syncRoles)
     * e pela migração de backfill; as páginas do formador só o lêem.
     */
    public static function ensureRecordFor(User $user): self
    {
        return static::firstOrCreate(['user_id' => $user->id], ['is_active' => true]);
    }

    /**
     * People that can be assigned as instructors on a turma: every user with the
     * Trainer or AcademyDirector role. AcademyDirectors get an AcademyTrainer
     * record created on demand (formador_id references this table). Each item is
     * tagged with a `role_label` for the UI.
     */
    public static function selectableInstructors()
    {
        // LF-100412 — só id e nome: a lista vai nas props dos formulários de
        // turma e de calendário, e o registo inteiro levava IBAN, NIF e morada.
        return User::role(['Trainer', 'AcademyDirector'])
            ->orderBy('name')
            ->get(['users.id', 'users.name'])
            ->map(function ($user) {
                $trainer = static::firstOrCreate(
                    ['user_id' => $user->id],
                    ['is_active' => true]
                );
                $trainer->setRelation('user', $user);
                $trainer->role_label = $user->hasRole('AcademyDirector')
                    ? 'Diretor da Academia'
                    : 'Formador';

                return $trainer;
            })
            ->filter(fn ($trainer) => $trainer->is_active)
            ->values();
    }

    public function classes()
    {
        return $this->hasMany(AcademyClass::class, 'formador_id');
    }

    /**
     * Turmas where this trainer is an additional (non-main) trainer.
     */
    public function additionalClasses()
    {
        return $this->belongsToMany(AcademyClass::class, 'academy_class_trainer', 'trainer_id', 'class_id')
            ->withTimestamps();
    }

    public function quizzes()
    {
        return $this->hasMany(AcademyQuiz::class, 'formador_id');
    }

    public function schedules()
    {
        return $this->hasMany(AcademySchedule::class, 'formador_id');
    }
}
