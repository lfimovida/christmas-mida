<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\Policy;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\ClientBirthdayUpcomingNotification;
use App\Services\Reminders\BirthdayReminderService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-190 — o caso de teste da Margarida (15/07): aprova a proposta de um
 * cliente cujo aniversário é amanhã e o cliente não aparece nos aniversários.
 */
class BirthdayReminderApprovedProposalTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('Consultant', 'web');
        Role::findOrCreate('CEO', 'web');
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);

        $type = EmailNotificationType::updateOrCreate(['key' => 'client_birthday_upcoming'], [
            'name' => 'Aniversário de cliente', 'description' => 'teste', 'category' => 'policies', 'is_active' => true,
        ]);
        EmailNotificationSetting::updateOrCreate(['email_notification_type_id' => $type->id], [
            'is_enabled' => true, 'recipient_type' => 'user_related', 'recipient_roles' => [],
            'recipient_emails' => [], 'user_related_field' => 'email',
            'include_supervisor' => false, 'include_assigned' => false,
        ]);
    }

    private function approveProposalWithBirthDate(string $birthDate, string $nif = '123456789'): Proposal
    {
        $proposal = $this->proposalWithBirthDate($birthDate, $nif);

        $reviewer = tap(User::factory()->create(['can_access_insurance' => true]))->assignRole('CEO');
        $this->actingAs($reviewer)->post(route('proposal.review-insurance-specific-post', ['id' => $proposal->id]), [
            'new_status' => ProposalStatus::where('slug', 'insurance-approved')->value('id'),
            'base_api' => 100, 'complementary_api' => 0, 'number' => (string) random_int(100000, 999999),
            'notes' => 'Aprovada em teste.',
        ])->assertRedirect();
        $this->assertDatabaseHas('policies', ['proposal_id' => $proposal->id]);

        return $proposal;
    }

    /** A proposal (no policy) left in $status, with its policyholder. */
    private function proposalWithBirthDate(string $birthDate, string $nif = '123456789', string $status = 'insurance-pending-validation'): Proposal
    {
        DB::table('policy_statuses')->insertOrIgnore(['name' => 'Ativa', 'slug' => 'active']);
        $insuranceTypeId = DB::table('insurance_types')->where('rv_code', 'RV01')->value('id')
            ?? DB::table('insurance_types')->insertGetId([
                'business_sector_id' => 1, 'name' => 'Vida', 'slug' => 'vida', 'rv_code' => 'RV01',
            ]);
        $splitId = DB::table('payment_splittings')->where('rv_code', 77)->value('id')
            ?? DB::table('payment_splittings')->insertGetId(['name' => 'Mensal', 'order' => 0, 'rv_code' => 77]);
        $genderId = DB::table('genders')->where('name', 'Feminino')->value('id')
            ?? DB::table('genders')->insertGetId(['name' => 'Feminino']);
        foreach ([['insurance-pending-validation', 'Pendente'], ['insurance-approved', 'Aprovada'], ['insurance-refused', 'Recusada'], ['insurance-cancelled', 'Cancelada']] as [$slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 1])->save();
            }
        }

        $this->consultant ??= tap(User::factory()->create(['can_access_insurance' => true]))->assignRole('Consultant');

        $proposal = Proposal::create([
            'business_sector_id' => 1,
            'proposal_status_id' => ProposalStatus::where('slug', $status)->value('id'),
            'creator_id' => $this->consultant->id, 'stage' => 'Novo', 'priority' => 'media',
        ]);
        $detailsId = DB::table('insurance_proposals')->insertGetId([
            'proposal_id' => $proposal->id, 'insurance_type_id' => $insuranceTypeId,
            'policyholder_first_insured' => true, 'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => $splitId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('policyholders')->insert([
            'name' => 'Tomador Teste', 'taxpayer_number' => $nif, 'citizen_card' => '12345678',
            'citizen_card_expiration' => '2030-01-01', 'birth_date' => $birthDate, 'citizenship' => 'Portuguesa',
            'gender_id' => $genderId, 'email' => 'tomador@example.invalid', 'phone_number' => '912345678',
            'address' => 'Rua 1', 'zip_code' => '1000-001', 'marital_status' => 'Solteiro', 'profession' => 'X',
            'weight' => '70', 'height' => '170', 'health_issues' => 'Nenhum',
            'insurance_proposal_id' => $detailsId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $proposal;
    }

    /** A policy imported from the RVS book: no proposal, only the NIF. */
    private function importedPolicy(string $nif): void
    {
        DB::table('policy_statuses')->insertOrIgnore(['name' => 'Ativa', 'slug' => 'active']);
        $this->consultant ??= tap(User::factory()->create(['can_access_insurance' => true]))->assignRole('Consultant');

        (new Policy())->forceFill([
            'number' => 'RV01/' . random_int(100000, 999999), 'start_date' => now(), 'base_api' => 100,
            'complementary_api' => 0, 'taxpayer_number' => $nif,
            'insurance_type_id' => DB::table('insurance_types')->where('rv_code', 'RV01')->value('id'),
            'policy_status_id' => DB::table('policy_statuses')->where('slug', 'active')->value('id'),
            'user_id' => $this->consultant->id,
        ])->save();
    }

    /**
     * O caminho de ponta a ponta: a proposta aprovada cria a apólice, o cliente
     * aparece na página do consultor, e o lembrete do próprio dia sai no dia,
     * uma vez só — a segunda execução do agendador não repete.
     *
     * O lembrete antecipado (7 dias) já tinha passado quando a proposta foi
     * aprovada, e por isso não sai no dia 15: só o do dia 16.
     */
    public function test_an_approved_proposal_with_a_birthday_tomorrow_is_listed_and_reminded_once(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-15 10:00', 'Europe/Lisbon'));
        $this->approveProposalWithBirthDate('1980-07-16');

        $this->actingAs($this->consultant)
            ->get(route('reminders.anniversaries'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Reminders/Anniversaries')
                ->has('clients', 1)
                ->where('clients.0.next_birthday', '2026-07-16')
                ->where('clients.0.owner_user_id', $this->consultant->id));

        Notification::fake();
        $this->artisan('reminders:send-birthdays', ['--date' => '2026-07-15'])->assertSuccessful();
        Notification::assertNothingSentTo($this->consultant);

        $this->artisan('reminders:send-birthdays', ['--date' => '2026-07-16'])->assertSuccessful();
        $this->artisan('reminders:send-birthdays', ['--date' => '2026-07-16'])->assertSuccessful();

        Notification::assertSentToTimes($this->consultant, ClientBirthdayUpcomingNotification::class, 1);
        Notification::assertSentTo(
            $this->consultant,
            ClientBirthdayUpcomingNotification::class,
            fn ($n) => $n->logData()['birthday'] === '2026-07-16' && $n->logData()['lead_days'] === 0,
        );
        $this->assertDatabaseCount('reminder_logs', 1);
    }

    /**
     * O NIF já tinha um tomador de uma proposta anterior (outro teste com o
     * mesmo NIF, ou a data mal escrita da primeira vez): ganhava a data mais
     * antiga e o aniversário de amanhã não aparecia. Ganha o registo mais
     * recente.
     */
    public function test_the_most_recent_birth_date_wins_when_the_nif_was_used_before(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-01 10:00', 'Europe/Lisbon'));
        $this->approveProposalWithBirthDate('1970-01-01');

        Carbon::setTestNow(Carbon::parse('2026-07-15 10:00', 'Europe/Lisbon'));
        $this->approveProposalWithBirthDate('1980-07-16');

        $service = app(BirthdayReminderService::class);

        // Um cliente (o mesmo NIF, o mesmo consultor), com a data nova.
        $this->assertSame(['1980-07-16'], $service->clients()->pluck('birth_date')->all());
        $this->assertSame(['2026-07-16'], $service->upcoming()->pluck('next_birthday')->all());

        Notification::fake();
        $this->artisan('reminders:send-birthdays', ['--date' => '2026-07-16'])->assertSuccessful();
        Notification::assertSentToTimes($this->consultant, ClientBirthdayUpcomingNotification::class, 1);
    }

    /**
     * Uma proposta posterior com o mesmo NIF, abandonada (pendente) ou
     * recusada, com outra data: a apólice ativa continua a usar a data da sua
     * própria proposta.
     */
    public function test_a_later_abandoned_or_refused_proposal_does_not_move_an_active_policys_birthday(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-01 10:00', 'Europe/Lisbon'));
        $this->approveProposalWithBirthDate('1980-07-16');

        Carbon::setTestNow(Carbon::parse('2026-07-10 10:00', 'Europe/Lisbon'));
        $this->proposalWithBirthDate('1975-03-03');
        $this->proposalWithBirthDate('1990-12-24', '123456789', 'insurance-refused');

        Carbon::setTestNow(Carbon::parse('2026-07-15 10:00', 'Europe/Lisbon'));
        $service = app(BirthdayReminderService::class);
        $this->assertSame(['1980-07-16'], $service->clients()->pluck('birth_date')->all());

        Notification::fake();
        $this->artisan('reminders:send-birthdays', ['--date' => '2026-07-16'])->assertSuccessful();
        Notification::assertSentToTimes($this->consultant, ClientBirthdayUpcomingNotification::class, 1);
    }

    /**
     * Apólice importada (só NIF): uma proposta recusada ou cancelada mais
     * recente não conta; conta o tomador válido anterior.
     */
    public function test_an_imported_policy_ignores_refused_and_cancelled_proposals_on_its_nif(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-01 10:00', 'Europe/Lisbon'));
        $this->proposalWithBirthDate('1980-07-16', '987654321');
        Carbon::setTestNow(Carbon::parse('2026-07-10 10:00', 'Europe/Lisbon'));
        $this->proposalWithBirthDate('1975-03-03', '987654321', 'insurance-refused');
        $this->proposalWithBirthDate('1977-04-04', '987654321', 'insurance-cancelled');
        $this->importedPolicy('987654321');

        $this->assertSame(['1980-07-16'], app(BirthdayReminderService::class)->clients()->pluck('birth_date')->all());
    }

    /**
     * O registo mais recente tem uma data ilegível: o cliente não desaparece,
     * vale o registo válido anterior.
     */
    public function test_an_unparsable_newest_date_falls_back_to_the_previous_valid_one(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-01 10:00', 'Europe/Lisbon'));
        $this->proposalWithBirthDate('1980-07-16', '555555555');
        Carbon::setTestNow(Carbon::parse('2026-07-10 10:00', 'Europe/Lisbon'));
        $this->proposalWithBirthDate('desconhecida', '555555555');
        $this->importedPolicy('555555555');

        $service = app(BirthdayReminderService::class);
        $this->assertSame(['1980-07-16'], $service->clients()->pluck('birth_date')->all());
        $this->assertSame(['2026-07-16'], $service->upcoming(null, Carbon::parse('2026-07-15'))->pluck('next_birthday')->all());
    }
}
