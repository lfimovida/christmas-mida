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
        'mida_memory_review_ids',
    ];

    protected $casts = [
        'lead_id' => 'integer',
        'lead_created_at' => 'datetime',
        'created_at' => 'datetime',
        'mida_purged_at' => 'datetime',
        'mida_memory_ids' => 'array',
        'mida_memory_review_ids' => 'array',
    ];

    /**
     * LF-100644 — o que identifica a memória que foi escolhida para apagar:
     * dona, chave e texto, num HMAC com a chave da app (o ledger não guarda o
     * texto, nem um hash dele que se adivinhe a partir de um telefone).
     */
    public static function memoryFingerprint(object $memory): string
    {
        return hash_hmac('sha256', $memory->user_id."\0".$memory->key."\0".$memory->value, (string) config('app.key'));
    }

    /**
     * LF-100644 — apaga as memórias da Mida guardadas nesta linha (id => HMAC)
     * e só depois limpa a lista: se falhar, o mida:reconcile-erasures repete.
     *
     * O id sozinho não prova nada: entre a escolha e o retry, o remember pode
     * ter posto outra preferência na mesma linha. Debaixo da tranca da dona (a
     * mesma do remember/forget), só sai a memória que ainda é a escolhida; a que
     * mudou fica, sem ser revogada, em mida_memory_review_ids — o texto
     * escolhido já não existe, e o novo não é desta lead.
     */
    public function eraseMidaMemories(): void
    {
        $selected = $this->mida_memory_ids ?? [];
        if ($selected === []) {
            return;
        }

        $store = app(\App\Services\Mida\MidaFragmentStore::class);
        $superseded = \App\Services\Mida\MidaPrivateQueries::run(function () use ($store, $selected): array {
            $superseded = [];
            $owners = \Illuminate\Support\Facades\DB::table('mida_memories')->whereIn('id', array_keys($selected))->pluck('user_id')->unique();
            foreach ($owners as $ownerId) {
                $erase = function () use ($store, $selected, $ownerId, &$superseded): void {
                    $same = [];
                    foreach (\Illuminate\Support\Facades\DB::table('mida_memories')->where('user_id', $ownerId)->whereIn('id', array_keys($selected))->get(['id', 'user_id', 'key', 'value']) as $row) {
                        if (hash_equals((string) $selected[$row->id], self::memoryFingerprint($row))) {
                            $same[] = (int) $row->id;
                        } else {
                            $superseded[] = (int) $row->id;
                        }
                    }
                    if ($same !== []) {
                        $store->mutateMemories($same, fn () => \Illuminate\Support\Facades\DB::table('mida_memories')->whereIn('id', $same)->delete());
                    }
                };
                // Sem dona não há remember que mude a linha entretanto.
                ($owner = User::find($ownerId)) ? $store->memoryTool([], $owner, $erase) : $erase();
            }

            return $superseded;
        });

        $review = array_values(array_unique(array_merge($this->mida_memory_review_ids ?? [], $superseded)));
        $this->update(['mida_memory_ids' => null, 'mida_memory_review_ids' => $review ?: null]);
        if ($superseded !== []) {
            \Illuminate\Support\Facades\Log::warning('LF-100644: memórias da Mida mudaram antes do apagamento; ficam para confirmação', ['lead_id' => $this->lead_id, 'memory_ids' => $superseded]);
        }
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
