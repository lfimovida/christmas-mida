<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-1131 / LF-1137 — linha de auditoria de um apagamento de lead (RGPD).
 *
 * Só escrita (pelo LeadController::destroy); nunca guarda os dados pessoais
 * da lead apagada — só o id, o email MASCARADO, quem apagou e quando — ver a
 * migração de origem para o porquê.
 *
 * Nasceu como `credit_simulation_lead_deletions` (LF-1131), quando só as
 * leads do simulador se apagavam. Com a LF-1137 o apagamento passou a ser do
 * Centro de Leads e a tabela foi renomeada. Nas linhas anteriores à LF-1137
 * o `lead_id` é o id que a lead tinha em `credit_simulation_leads` (guardado
 * em `lead_credit_simulations.legacy_id` nas leads migradas); nas linhas
 * novas é `leads.id`.
 */
class LeadDeletion extends Model
{
    protected $table = 'lead_deletions';

    public $timestamps = false;

    protected $fillable = [
        'lead_id',
        'lead_email_masked',
        'lead_created_at',
        'deleted_by',
        'deleted_by_name',
        'reason',
        'created_at',
        'mida_purged_at',
        'mida_memory_ids',
    ];

    protected $casts = [
        'lead_id' => 'integer',
        'lead_created_at' => 'datetime',
        'created_at' => 'datetime',
        'mida_purged_at' => 'datetime',
        'mida_memory_ids' => 'array',
    ];

    /**
     * LF-100644 — apaga as memórias da Mida guardadas nesta linha (só ids) e só
     * depois limpa a lista: se falhar, o mida:reconcile-erasures repete.
     */
    public function eraseMidaMemories(): void
    {
        $ids = array_map('intval', $this->mida_memory_ids ?? []);
        if ($ids === []) {
            return;
        }

        \App\Services\Mida\MidaPrivateQueries::run(fn () => app(\App\Services\Mida\MidaFragmentStore::class)
            ->mutateMemories($ids, fn () => \Illuminate\Support\Facades\DB::table('mida_memories')->whereIn('id', $ids)->delete()));

        $this->update(['mida_memory_ids' => null]);
    }

    public function deletedBy()
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    /**
     * Máscara do email: guarda o suficiente para cruzar com um pedido de
     * apagamento ("foi esta a lead que apaguei?") sem reter o contacto.
     * maria@example.com → m***a@example.com
     */
    public static function maskEmail(?string $email): ?string
    {
        if (!$email || !str_contains($email, '@')) {
            return $email ? '***' : null;
        }

        [$local, $domain] = explode('@', $email, 2);

        if (mb_strlen($local) <= 2) {
            $maskedLocal = mb_substr($local, 0, 1) . '***';
        } else {
            $maskedLocal = mb_substr($local, 0, 1) . '***' . mb_substr($local, -1);
        }

        return $maskedLocal . '@' . $domain;
    }
}
