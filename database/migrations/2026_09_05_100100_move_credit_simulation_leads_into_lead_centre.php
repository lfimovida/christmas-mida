<?php

use App\Models\Lead;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1137 — migração de dados: cada linha de `credit_simulation_leads` passa a
 * ser uma lead do Centro de Leads (origem `simulador_credito`) com a sua
 * simulação em `lead_credit_simulations`. Nada se perde:
 *
 *   - contactos, consentimentos, pedidos e inputs → leads + lead_credit_simulations;
 *   - a atribuição (assigned_user_id) → assigned_consultant_id, em estado
 *     «distribuída» (foi a Super GC que a entregou);
 *   - o histórico de atribuições (credit_simulation_lead_assignments) → a
 *     cronologia da lead (lead_activities, evento `assigned`), com os nomes
 *     desnormalizados que já lá estavam;
 *   - o registo canónico de marketing (marketing_consents) e as notificações
 *     internas (notifications) que apontavam para o modelo antigo passam a
 *     apontar para a Lead — é isso que mantém o apagamento RGPD completo;
 *   - o aviso «lead atribuída» passa a ler o destinatário de
 *     assigned_consultant_id (a coluna da Lead).
 *
 * IDEMPOTENTE: cada linha antiga só é copiada se ainda não houver uma
 * simulação com o seu `legacy_id`; as tabelas antigas só desaparecem depois
 * de TODAS as linhas terem par. Correr duas vezes não duplica nada; uma
 * falha a meio retoma de onde ficou.
 *
 * Sem `down()` de dados: a tabela antiga é removida no fim (deixar dados
 * pessoais numa tabela que nada lê seria um apagamento RGPD a fingir). Os
 * ids antigos ficam em `legacy_id`.
 */
return new class extends Migration
{
    private const LEGACY_MORPH = 'App\\Models\\CreditSimulationLead';

    public function up(): void
    {
        $this->repointAssignmentNotificationField();

        if (! Schema::hasTable('credit_simulation_leads')) {
            return;
        }

        $this->migrateRows();

        $missing = DB::table('credit_simulation_leads')
            ->whereNotIn('id', DB::table('lead_credit_simulations')->whereNotNull('legacy_id')->select('legacy_id'))
            ->count();

        if ($missing > 0) {
            throw new RuntimeException("LF-1137: {$missing} lead(s) do simulador ficaram por migrar — nada foi removido.");
        }

        Schema::dropIfExists('credit_simulation_lead_assignments');
        Schema::dropIfExists('credit_simulation_leads');
    }

    public function down(): void
    {
        // Migração de dados sem retorno (ver docblock): as leads ficam no
        // Centro de Leads. As duas tabelas antigas são recriadas VAZIAS, com o
        // esquema final que tinham, só para que os `down()` das migrações
        // anteriores (LF-264 / LF-1131 / LF-100171) continuem a correr num
        // `migrate:rollback` completo (LF-100114).
        if (! Schema::hasTable('credit_simulation_leads')) {
            Schema::create('credit_simulation_leads', function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->string('email')->nullable();
                $table->string('phone')->nullable();
                $table->boolean('data_consent')->default(false);
                $table->boolean('privacy_consent')->default(false);
                $table->boolean('marketing_consent')->default(false);
                $table->boolean('request_email')->default(false);
                $table->boolean('request_call')->default(false);
                $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('assigned_at')->nullable();
                $table->decimal('loan_amount', 12, 2);
                $table->decimal('acquisition_value', 12, 2)->nullable();
                $table->unsignedSmallInteger('term_years');
                $table->date('birth_date_1');
                $table->date('birth_date_2')->nullable();
                $table->timestamps();
                $table->index('email');
                $table->index(['email', 'phone', 'created_at'], 'csl_dedupe_idx');
                $table->index('assigned_user_id', 'csl_assigned_user_idx');
            });
        }

        if (! Schema::hasTable('credit_simulation_lead_assignments')) {
            Schema::create('credit_simulation_lead_assignments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('lead_id');
                $table->foreignId('from_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('from_user_name')->nullable();
                $table->foreignId('to_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('to_user_name')->nullable();
                $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('assigned_by_name')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index('lead_id');
                $table->index('created_at');
            });
        }
    }

    private function migrateRows(): void
    {
        $hasAssignments = Schema::hasTable('credit_simulation_lead_assignments');
        $hasConsents = Schema::hasTable('marketing_consents');
        $hasNotifications = Schema::hasTable('notifications');

        DB::table('credit_simulation_leads')->orderBy('id')->chunkById(200, function ($rows) use ($hasAssignments, $hasConsents, $hasNotifications) {
            foreach ($rows as $row) {
                $already = DB::table('lead_credit_simulations')->where('legacy_id', $row->id)->exists();
                if ($already) {
                    continue;
                }

                DB::transaction(function () use ($row, $hasAssignments, $hasConsents, $hasNotifications) {
                    $this->migrateRow($row, $hasAssignments, $hasConsents, $hasNotifications);
                });
            }
        });
    }

    private function migrateRow(object $row, bool $hasAssignments, bool $hasConsents, bool $hasNotifications): void
    {
        $assignedId = $row->assigned_user_id ?? null;
        $now = now();

        $leadId = DB::table('leads')->insertGetId([
            'source' => 'simulador_credito',
            'name' => $row->name !== null && trim((string) $row->name) !== '' ? $row->name : null,
            'email' => $row->email,
            'phone' => $row->phone !== null ? (Lead::normaliseE164($row->phone) ?? $row->phone) : null,
            'phone_normalized' => Lead::normalisePhone($row->phone),
            'interest' => 'financiamento',
            'status' => 'novo',
            // Sem responsável → no centro, para qualquer consultor a apanhar
            // (a regra de todas as capturas públicas). Com responsável → já
            // distribuída pela Super GC.
            'pool_state' => $assignedId ? 'distributed' : 'pool',
            'assigned_consultant_id' => $assignedId,
            'distributed_at' => $assignedId ? ($row->assigned_at ?? $row->updated_at) : null,
            'created_at' => $row->created_at ?? $now,
            'updated_at' => $row->updated_at ?? $now,
        ]);

        DB::table('lead_credit_simulations')->insert([
            'lead_id' => $leadId,
            'loan_amount' => $row->loan_amount,
            'acquisition_value' => $row->acquisition_value,
            'term_years' => $row->term_years,
            'birth_date_1' => $row->birth_date_1,
            'birth_date_2' => $row->birth_date_2,
            'data_consent' => (bool) $row->data_consent,
            'privacy_consent' => (bool) $row->privacy_consent,
            'marketing_consent' => (bool) $row->marketing_consent,
            'request_email' => (bool) ($row->request_email ?? false),
            'request_call' => (bool) ($row->request_call ?? false),
            'submission_count' => 1,
            'last_submitted_at' => $row->updated_at ?? $row->created_at ?? $now,
            'legacy_id' => $row->id,
            'created_at' => $row->created_at ?? $now,
            'updated_at' => $row->updated_at ?? $now,
        ]);

        DB::table('lead_activities')->insert([
            'lead_id' => $leadId,
            'author_id' => null,
            'event' => 'created',
            'note' => 'Lead captada automaticamente (Simulador de Crédito).',
            'meta' => json_encode(['source' => 'simulador_credito', 'legacy_id' => $row->id]),
            'created_at' => $row->created_at ?? $now,
            'updated_at' => $row->created_at ?? $now,
        ]);

        if ($hasAssignments) {
            $history = DB::table('credit_simulation_lead_assignments')
                ->where('lead_id', $row->id)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            foreach ($history as $entry) {
                DB::table('lead_activities')->insert([
                    'lead_id' => $leadId,
                    'author_id' => $entry->assigned_by,
                    'event' => 'assigned',
                    'note' => $entry->assigned_by_name ? 'Atribuída por ' . $entry->assigned_by_name . '.' : null,
                    'meta' => json_encode([
                        'from_id' => $entry->from_user_id,
                        'from' => $entry->from_user_name,
                        'to_id' => $entry->to_user_id,
                        'to' => $entry->to_user_name,
                        'legacy_assignment_id' => $entry->id,
                    ]),
                    'created_at' => $entry->created_at ?? $now,
                    'updated_at' => $entry->created_at ?? $now,
                ]);
            }
        }

        if ($hasConsents) {
            DB::table('marketing_consents')
                ->where('consentable_type', self::LEGACY_MORPH)
                ->where('consentable_id', $row->id)
                ->update([
                    'consentable_type' => Lead::class,
                    'consentable_id' => $leadId,
                ]);
        }

        if ($hasNotifications) {
            DB::table('notifications')
                ->where('data->related_model_type', self::LEGACY_MORPH)
                ->where('data->related_model_id', $row->id)
                ->update([
                    'data->related_model_type' => Lead::class,
                    'data->related_model_id' => $leadId,
                ]);
        }
    }

    /**
     * O aviso «Lead do Simulador Atribuída» lia o destinatário de
     * `assigned_user_id` (coluna da tabela antiga); na Lead chama-se
     * `assigned_consultant_id`. Sem isto o email deixava de ter destinatário.
     */
    private function repointAssignmentNotificationField(): void
    {
        if (! Schema::hasTable('email_notification_types') || ! Schema::hasTable('email_notification_settings')) {
            return;
        }

        $typeId = DB::table('email_notification_types')->where('key', 'credit_simulation_lead_assigned')->value('id');
        if (! $typeId) {
            return;
        }

        DB::table('email_notification_settings')
            ->where('email_notification_type_id', $typeId)
            ->where('user_related_field', 'assigned_user_id')
            ->update(['user_related_field' => 'assigned_consultant_id']);
    }
};
