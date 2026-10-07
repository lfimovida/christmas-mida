<?php

namespace App\Services\Academy;

use App\Models\AcademyTrainee;
use App\Models\RoleHistory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Conversão formando → cargo pós-Academia (Consultor / DE / DDJ).
 *
 * Era o corpo de AcademyTraineesController::complete() — o passo manual
 * "Concluir Formação". Passa a viver aqui para que a validação da assinatura
 * do contrato (LF-100170) seja quem o chama: é a validação que dá o acesso à
 * plataforma, não um clique à parte.
 *
 * Fecha o registo de formando e o candidato, fecha o RoleHistory aberto (ou
 * cria a entrada Trainee em falta), abre o RoleHistory do novo cargo, grava o
 * código de agente e sincroniza o papel Spatie — tudo numa transação.
 */
class AcademyTraineeConversionService
{
    public function convert(AcademyTrainee $trainee, string $targetRole, string $agentCode, User $actor, ?string $notes = null): void
    {
        if (!in_array($targetRole, AcademyTrainee::POST_TRAINEE_ROLES, true)) {
            throw new \InvalidArgumentException("Cargo de destino inválido: {$targetRole}");
        }

        if (in_array($trainee->status, ['completed', 'failed'], true)) {
            throw new \RuntimeException('Este formando já concluiu ou reprovou a formação.');
        }

        $trainee->loadMissing(['candidate', 'user']);

        if (!$trainee->user) {
            throw new \RuntimeException('O formando não tem utilizador associado.');
        }

        $today = Carbon::now()->format('Y-m-d');
        $notes = $notes ?: 'Transição após conclusão da formação na Academia.';

        DB::transaction(function () use ($trainee, $targetRole, $agentCode, $actor, $today, $notes) {
            // 1. Estado do formando + data de fim
            $trainee->update(['status' => 'completed', 'training_end_date' => $today]);

            // 2. Candidato ligado
            if ($trainee->candidate) {
                $trainee->candidate->update(['status' => 'completed']);
            }

            // 3. Fechar o RoleHistory aberto (ou repor a entrada Trainee em falta)
            $currentRH = RoleHistory::where('user_id', $trainee->user_id)->whereNull('end_date')->first();
            if ($currentRH) {
                $currentRH->update(['end_date' => $today]);
            } else {
                $traineeStartDate = $trainee->training_start_date?->format('Y-m-d')
                    ?? $trainee->registration_date?->format('Y-m-d')
                    ?? $trainee->created_at?->format('Y-m-d')
                    ?? $today;

                RoleHistory::create([
                    'user_id'            => $trainee->user_id,
                    'role_name'          => 'Trainee',
                    'start_date'         => $traineeStartDate,
                    'end_date'           => $today,
                    'changed_by_user_id' => $actor->id,
                    'notes'              => 'Entrada retroativa como formando na Academia.',
                ]);
            }

            // 4. RoleHistory do novo cargo
            RoleHistory::create([
                'user_id'            => $trainee->user_id,
                'role_name'          => $targetRole,
                'start_date'         => $today,
                'end_date'           => null,
                'changed_by_user_id' => $actor->id,
                'notes'              => $notes,
            ]);

            // 5. Código de agente
            $trainee->user->update(['agent_code' => $agentCode]);

            // 6. Papel Spatie — é isto que dá o acesso à plataforma
            $trainee->user->syncRoles([$targetRole]);
        });
    }
}
