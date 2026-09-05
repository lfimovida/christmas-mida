<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-1137 — a migração de dados que leva `credit_simulation_leads` para o
 * Centro de Leads.
 *
 * Classe à parte, como CreditProcessNumberingMigrationTest: a migração cria e
 * remove tabelas, e DDL faz commit implícito da transação do RefreshDatabase
 * — o rollback habitual não limpa, por isso o tearDown limpa à mão o que o
 * teste criou.
 */
class CreditSimulationLeadsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const LEGACY_MORPH = 'App\\Models\\CreditSimulationLead';

    /** @var array<int> */
    private array $userIds = [];

    protected function tearDown(): void
    {
        DB::table('lead_activities')->whereIn('lead_id', Lead::where('source', 'simulador_credito')->select('id'))->delete();
        DB::table('lead_credit_simulations')->delete();
        DB::table('leads')->where('source', 'simulador_credito')->delete();
        DB::table('marketing_consents')->where('source', 'simulator')->delete();
        DB::table('notifications')->where('type', 'like', '%CreditSimulation%')->delete();
        if ($this->userIds) {
            DB::table('users')->whereIn('id', $this->userIds)->delete();
        }
        Schema::dropIfExists('credit_simulation_lead_assignments');
        Schema::dropIfExists('credit_simulation_leads');

        parent::tearDown();
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_09_05_100100_move_credit_simulation_leads_into_lead_centre.php');
    }

    private function makeUser(): User
    {
        $user = User::factory()->create();
        $this->userIds[] = $user->id;

        return $user;
    }

    /** Recria as tabelas antigas (vazias) — é o que o down() da migração faz. */
    private function recreateLegacyTables(): void
    {
        $this->migration()->down();
        $this->assertTrue(Schema::hasTable('credit_simulation_leads'));
    }

    private function insertLegacyLead(array $overrides = []): int
    {
        return DB::table('credit_simulation_leads')->insertGetId(array_merge([
            'name' => 'Maria Antiga',
            'email' => 'maria.antiga@example.com',
            'phone' => '912 345 678',
            'data_consent' => 1,
            'privacy_consent' => 1,
            'marketing_consent' => 1,
            'request_email' => 1,
            'request_call' => 0,
            'loan_amount' => 150000,
            'acquisition_value' => 175000,
            'term_years' => 25,
            'birth_date_1' => '1988-01-15',
            'birth_date_2' => null,
            'created_at' => '2026-08-30 10:00:00',
            'updated_at' => '2026-08-31 11:00:00',
        ], $overrides));
    }

    public function test_existing_simulator_leads_move_into_the_lead_centre_once(): void
    {
        $this->recreateLegacyTables();

        $superGc = $this->makeUser();
        $consultant = $this->makeUser();

        $unassigned = $this->insertLegacyLead();
        $assigned = $this->insertLegacyLead([
            'name' => null,
            'email' => null,
            'phone' => '+351 966 000 111',
            'marketing_consent' => 0,
            'request_email' => 0,
            'request_call' => 1,
            'assigned_user_id' => $consultant->id,
            'assigned_by' => $superGc->id,
            'assigned_at' => '2026-09-01 09:30:00',
        ]);

        DB::table('credit_simulation_lead_assignments')->insert([
            'lead_id' => $assigned,
            'from_user_id' => null,
            'from_user_name' => null,
            'to_user_id' => $consultant->id,
            'to_user_name' => $consultant->name,
            'assigned_by' => $superGc->id,
            'assigned_by_name' => $superGc->name,
            'created_at' => '2026-09-01 09:30:00',
        ]);

        // O registo canónico de marketing e uma notificação interna apontam
        // para o modelo antigo — têm de passar a apontar para a Lead.
        DB::table('marketing_consents')->insert([
            'email' => 'maria.antiga@example.com',
            'name' => 'Maria Antiga',
            'source' => 'simulator',
            'consented' => 1,
            'consented_at' => '2026-08-30 10:00:00',
            'consent_text' => 'Aceito receber comunicações comerciais.',
            'consentable_type' => self::LEGACY_MORPH,
            'consentable_id' => $unassigned,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $notificationId = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $notificationId,
            'type' => 'App\\Notifications\\NewCreditSimulationLeadNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $superGc->id,
            'data' => json_encode([
                'type' => 'new_credit_simulation_lead',
                'data' => ['lead_id' => $unassigned, 'lead_name' => 'Maria Antiga'],
                'related_model_type' => self::LEGACY_MORPH,
                'related_model_id' => $unassigned,
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->migration()->up();

        // As tabelas antigas desapareceram; nada ficou por migrar.
        $this->assertFalse(Schema::hasTable('credit_simulation_leads'));
        $this->assertFalse(Schema::hasTable('credit_simulation_lead_assignments'));
        $this->assertSame(2, Lead::where('source', 'simulador_credito')->count());

        $maria = Lead::with('creditSimulation')->where('email', 'maria.antiga@example.com')->firstOrFail();
        $this->assertSame('Maria Antiga', $maria->name);
        $this->assertSame('+351912345678', $maria->phone);
        $this->assertSame('912345678', $maria->phone_normalized);
        $this->assertSame('financiamento', $maria->interest);
        $this->assertSame('pool', $maria->pool_state);
        $this->assertNull($maria->assigned_consultant_id);
        $this->assertSame('2026-08-30 10:00:00', $maria->created_at->format('Y-m-d H:i:s'));
        $this->assertSame($unassigned, $maria->creditSimulation->legacy_id);
        $this->assertSame(150000.0, (float) $maria->creditSimulation->loan_amount);
        $this->assertSame(25, $maria->creditSimulation->term_years);
        $this->assertSame('1988-01-15', $maria->creditSimulation->birth_date_1->format('Y-m-d'));
        $this->assertTrue($maria->creditSimulation->marketing_consent);
        $this->assertTrue($maria->creditSimulation->request_email);
        $this->assertFalse($maria->creditSimulation->request_call);
        $this->assertDatabaseHas('lead_activities', ['lead_id' => $maria->id, 'event' => 'created']);

        $phoneOnly = Lead::with('creditSimulation')->where('phone_normalized', '966000111')->firstOrFail();
        $this->assertNull($phoneOnly->name);
        $this->assertNull($phoneOnly->email);
        $this->assertSame($consultant->id, $phoneOnly->assigned_consultant_id);
        $this->assertSame('distributed', $phoneOnly->pool_state);
        $this->assertSame('2026-09-01 09:30:00', $phoneOnly->distributed_at->format('Y-m-d H:i:s'));
        $this->assertTrue($phoneOnly->creditSimulation->request_call);
        // O histórico de atribuições passou para a cronologia.
        $this->assertDatabaseHas('lead_activities', [
            'lead_id' => $phoneOnly->id,
            'event' => 'assigned',
            'author_id' => $superGc->id,
        ]);

        // O consentimento e a notificação apontam agora para a Lead.
        $this->assertDatabaseHas('marketing_consents', [
            'email' => 'maria.antiga@example.com',
            'consentable_type' => Lead::class,
            'consentable_id' => $maria->id,
        ]);
        $notification = json_decode(DB::table('notifications')->where('id', $notificationId)->value('data'), true);
        $this->assertSame(Lead::class, $notification['related_model_type']);
        $this->assertSame($maria->id, (int) $notification['related_model_id']);

        // O aviso «lead atribuída» lê o destinatário da coluna da Lead.
        $type = EmailNotificationType::where('key', 'credit_simulation_lead_assigned')->first();
        if ($type) {
            $this->assertSame('assigned_consultant_id', EmailNotificationSetting::where('email_notification_type_id', $type->id)->value('user_related_field'));
        }

        // IDEMPOTENTE: sem tabela antiga não faz nada …
        $this->migration()->up();
        $this->assertSame(2, Lead::where('source', 'simulador_credito')->count());

        // … e uma linha antiga que já tenha par (mesmo id) é ignorada.
        $this->recreateLegacyTables();
        DB::table('credit_simulation_leads')->insert(array_merge([
            'id' => $unassigned,
            'name' => 'Maria Antiga',
            'email' => 'maria.antiga@example.com',
            'phone' => '912345678',
            'loan_amount' => 150000,
            'term_years' => 25,
            'birth_date_1' => '1988-01-15',
            'created_at' => '2026-08-30 10:00:00',
            'updated_at' => '2026-08-31 11:00:00',
        ]));
        $this->migration()->up();

        $this->assertSame(2, Lead::where('source', 'simulador_credito')->count());
        $this->assertSame(1, DB::table('lead_credit_simulations')->where('legacy_id', $unassigned)->count());
        $this->assertFalse(Schema::hasTable('credit_simulation_leads'));
    }

    /** Sem a tabela antiga (instalação nova) a migração é um no-op. */
    public function test_the_migration_is_a_no_op_without_the_legacy_table(): void
    {
        $this->assertFalse(Schema::hasTable('credit_simulation_leads'));

        $this->migration()->up();

        $this->assertSame(0, Lead::where('source', 'simulador_credito')->count());
    }

    /**
     * Revisão #286 — histórico de atribuições cujos utilizadores já foram
     * apagados (as FKs antigas põem os ids a NULL, os nomes desnormalizados
     * ficam): a lead migra para o centro (sem responsável → pool), a
     * cronologia guarda o nome e a migração não rebenta.
     */
    public function test_assignment_history_survives_deleted_users(): void
    {
        $this->recreateLegacyTables();
        $legacy = $this->insertLegacyLead([
            'assigned_user_id' => null,
            'assigned_by' => null,
            'assigned_at' => '2026-09-01 09:30:00',
        ]);
        DB::table('credit_simulation_lead_assignments')->insert([
            'lead_id' => $legacy,
            'from_user_id' => null,
            'from_user_name' => null,
            'to_user_id' => null,
            'to_user_name' => 'Consultor Apagado',
            'assigned_by' => null,
            'assigned_by_name' => 'Super GC Apagada',
            'created_at' => '2026-09-01 09:30:00',
        ]);

        $this->migration()->up();

        $lead = Lead::where('email', 'maria.antiga@example.com')->firstOrFail();
        $this->assertNull($lead->assigned_consultant_id);
        $this->assertSame('pool', $lead->pool_state);
        $this->assertDatabaseHas('lead_activities', [
            'lead_id' => $lead->id,
            'event' => 'assigned',
            'author_id' => null,
            'note' => 'Atribuída por Super GC Apagada.',
        ]);
        $this->assertFalse(Schema::hasTable('credit_simulation_leads'));
    }
}
