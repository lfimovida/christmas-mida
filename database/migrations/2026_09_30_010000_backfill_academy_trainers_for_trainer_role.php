<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100413 — registo AcademyTrainer para cada utilizador com o papel Trainer.
 *
 * O registo só nascia num GET, quando o formador abria as suas páginas; agora
 * nasce quando o papel é atribuído (User::ensureAcademyTrainerRecord). Esta
 * migração cobre quem já é Formador e nunca abriu essas páginas.
 *
 * Idempotente: só insere para quem ainda não tem registo (user_id é único).
 * Sem chaves estrangeiras nem alterações de esquema: só INSERT, seguro com as
 * tabelas MyISAM do dump de produção.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'roles', 'model_has_roles', 'academy_trainers'] as $table) {
            if (! Schema::hasTable($table)) {
                return;
            }
        }

        $now = now();

        $rows = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->join('users', 'users.id', '=', 'model_has_roles.model_id')
            ->where('roles.name', 'Trainer')
            ->where('model_has_roles.model_type', \App\Models\User::class)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('academy_trainers')
                    ->whereColumn('academy_trainers.user_id', 'users.id');
            })
            ->distinct()
            ->pluck('users.id')
            ->map(fn ($userId) => [
                'user_id' => $userId,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->all();

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('academy_trainers')->insertOrIgnore($chunk);
        }
    }

    public function down(): void
    {
        // Não se sabe que registos esta migração criou e que outros o papel ou
        // as páginas criaram depois; apagar formadores com turmas seria pior.
    }
};
