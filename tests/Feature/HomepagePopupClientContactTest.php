<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Reminders\ClientContactResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100239 — every homepage pop-up identifies the client by policy number, FULL
 * name and phone; a cancelled client's phone stays on "Apólices em Risco".
 *
 * Real Vida sends no phone, so it comes from the in-app policyholder — by the
 * policy's own proposal, or by NIF. The tests assert the props the pop-ups and
 * the page render from.
 */
class HomepagePopupClientContactTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $consultant;
    private array $catalogs;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->ceo = User::factory()->create(['email_verified_at' => now()]);
        $this->ceo->assignRole('CEO');
        $this->consultant = User::factory()->create(['email_verified_at' => now(), 'can_access_insurance' => true]);
        $this->consultant->assignRole('Consultant');

        $sectorId = DB::table('business_sectors')->insertGetId(['name' => 'Seguros', 'slug' => 'seguros']);
        $this->catalogs = [
            'sectorId' => $sectorId,
            'typeId' => DB::table('insurance_types')->insertGetId([
                'business_sector_id' => $sectorId, 'name' => 'Vida', 'slug' => 'vida', 'rv_code' => 'VD',
            ]),
            'statusId' => DB::table('policy_statuses')->insertGetId(['name' => 'Ativa']),
            'splittingId' => DB::table('payment_splittings')->insertGetId(['name' => 'Anual', 'order' => 1]),
            'proposalStatusId' => DB::table('proposal_statuses')->insertGetId([
                'name' => 'Emitida', 'slug' => 'emitida', 'business_sector_id' => $sectorId,
            ]),
        ];
    }

    /** A proposal with one policyholder; returns the proposal id. */
    private function seedPolicyholder(string $name, string $nif, ?string $phone, ?string $birthDate = null): int
    {
        $proposalId = DB::table('proposals')->insertGetId([
            'business_sector_id' => $this->catalogs['sectorId'],
            'proposal_status_id' => $this->catalogs['proposalStatusId'],
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $insuranceProposalId = DB::table('insurance_proposals')->insertGetId([
            'proposal_id' => $proposalId,
            'insurance_type_id' => $this->catalogs['typeId'],
            'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => $this->catalogs['splittingId'],
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('policyholders')->insert([
            'insurance_proposal_id' => $insuranceProposalId,
            'name' => $name,
            'taxpayer_number' => $nif,
            'birth_date' => $birthDate,
            'email' => 'cliente@invalid.example',
            'phone_number' => $phone ?? '',
            'address' => 'Rua de Teste 1',
            'zip_code' => '1000-000',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $proposalId;
    }

    private function seedPolicy(string $number, string $nif, string $holderName, ?int $proposalId = null): int
    {
        return DB::table('policies')->insertGetId([
            'number' => $number,
            'start_date' => now()->subYear()->toDateString(),
            'cancel_date' => null,
            'base_api' => 100, 'complementary_api' => 0,
            'taxpayer_number' => $nif,
            'holder_name' => $holderName,
            'insurance_type_id' => $this->catalogs['typeId'],
            'policy_status_id' => $this->catalogs['statusId'],
            'user_id' => $this->consultant->id,
            'proposal_id' => $proposalId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedReceipt(string $report, string $policyNumber, string $holderName, ?string $nif, ?int $policyId = null): void
    {
        DB::table('rvs_snapshot_receipts')->insert([
            'report' => $report,
            'policy_number' => $policyNumber,
            'policy_id' => $policyId,
            'owner_user_id' => $this->consultant->id,
            'holder_name' => $holderName,
            'taxpayer_number' => $nif,
            'premium_total' => 50,
            'days_overdue' => 30,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The homepage as the consultant would see it, through the DEV simulator. */
    private function homepageProps(?string $date = null): array
    {
        $this->actingAs($this->ceo)->post(route('dev.popups.apply'), array_filter([
            'viewer_user_id' => $this->consultant->id,
            'date' => $date,
        ]));

        return $this->actingAs($this->ceo)->get(route('homepage'))->assertOk()->viewData('page')['props'];
    }

    public function test_a_cancelled_policy_popup_carries_the_full_name_and_the_phone_found_by_nif(): void
    {
        // The proposal was typed with the first name only; Real Vida has it all.
        $this->seedPolicyholder('Ana', '123456789', '912345678');
        $this->seedReceipt('cancelled', 'POL-CANC', 'ANA MARIA DOS SANTOS', '123456789');

        $policy = collect($this->homepageProps()['atRiskPolicies'])->firstWhere('number', 'POL-CANC');

        $this->assertSame(5, $policy['level']);
        $this->assertSame('ANA MARIA DOS SANTOS', $policy['name']);
        $this->assertSame('912345678', $policy['phone']);
    }

    public function test_the_phone_is_found_through_the_policys_own_proposal_when_the_nif_differs(): void
    {
        // The receipt NIF (a company) matches no policyholder; the proposal link does.
        $proposalId = $this->seedPolicyholder('Rui Pedro Costa', '222222222', '934000111');
        $policyId = $this->seedPolicy('POL-CHAIN', '500000000', 'RUI COSTA', $proposalId);
        $this->seedReceipt('pending_cancellation', 'POL-CHAIN', 'RUI COSTA', '500000000', $policyId);

        $policy = collect($this->homepageProps()['atRiskPolicies'])->firstWhere('number', 'POL-CHAIN');

        $this->assertSame('934000111', $policy['phone']);
        // Tie-breaker: more words wins, so the in-app name beats "RUI COSTA".
        $this->assertSame('Rui Pedro Costa', $policy['name']);
    }

    public function test_a_client_unknown_to_the_platform_gets_a_null_phone_and_the_real_vida_name(): void
    {
        $this->seedReceipt('overdue', 'POL-SEM', 'JOAO SEM FICHA', '333333333');

        $policy = collect($this->homepageProps()['atRiskPolicies'])->firstWhere('number', 'POL-SEM');

        $this->assertNull($policy['phone'], 'no invented phone — the pop-up says "Sem contacto registado"');
        $this->assertSame('JOAO SEM FICHA', $policy['name']);
    }

    public function test_a_blank_phone_on_a_newer_record_does_not_hide_an_older_one(): void
    {
        $this->seedPolicyholder('Carla Nunes', '444444444', '961222333');
        DB::table('policyholders')->where('taxpayer_number', '444444444')->update(['updated_at' => now()->subYear()]);
        $this->seedPolicyholder('Carla Nunes', '444444444', null);
        $this->seedReceipt('overdue', 'POL-OLD', 'CARLA NUNES', '444444444');

        $policy = collect($this->homepageProps()['atRiskPolicies'])->firstWhere('number', 'POL-OLD');

        $this->assertSame('961222333', $policy['phone']);
    }

    public function test_name_and_phone_never_come_from_two_different_people(): void
    {
        // The policy's own proposal is Ana's; another record shares the NIF
        // with a longer (company) name and another phone.
        $proposalId = $this->seedPolicyholder('Ana Costa', '666666666', '912000001');
        $this->seedPolicyholder('Construções Costa Unipessoal Lda', '666666666', '219000002');
        $policyId = $this->seedPolicy('POL-MIX', '666666666', 'ANA COSTA', $proposalId);
        $this->seedReceipt('cancelled', 'POL-MIX', 'ANA COSTA', '666666666', $policyId);

        $policy = collect($this->homepageProps()['atRiskPolicies'])->firstWhere('number', 'POL-MIX');

        $this->assertSame('Ana Costa', $policy['name']);
        $this->assertSame('912000001', $policy['phone']);
    }

    public function test_the_birthday_popup_prefers_the_policys_own_proposal_over_the_nif(): void
    {
        // A record with the same NIF and no phone exists; the old lookup took
        // it first and showed "Sem contacto registado".
        $this->seedPolicyholder('Rita Alves', '777777777', null, '1990-03-15');
        $proposalId = $this->seedPolicyholder('Rita Alves', '777777777', '936000003', '1990-03-15');
        DB::table('policyholders')->where('phone_number', '')->update(['updated_at' => now()->addDay()]);
        $this->seedPolicy('POL-BDAY2', '777777777', 'RITA ALVES', $proposalId);

        $client = collect($this->homepageProps('2026-03-15')['birthdaysToday'])->firstWhere('number', 'POL-BDAY2');

        $this->assertNotNull($client, 'pré-condição: o aniversário é na data simulada');
        $this->assertSame('936000003', $client['phone']);
    }

    public function test_the_birthday_popup_never_names_someone_not_born_that_day(): void
    {
        // The birthday is found by the policy NIF (Joana, born 15/03); the
        // policy's own proposal holds someone else, born in July.
        $this->seedPolicyholder('Joana Pereira', '888888888', '911111111', '1980-03-15');
        $proposalId = $this->seedPolicyholder('Miguel Ferreira Pereira', '999999999', '922222222', '1978-07-20');
        $this->seedPolicy('POL-DIV', '888888888', 'JOANA PEREIRA', $proposalId);

        $client = collect($this->homepageProps('2026-03-15')['birthdaysToday'])->firstWhere('number', 'POL-DIV');

        $this->assertNotNull($client, 'pré-condição: o aniversário é na data simulada');
        $this->assertSame('Joana Pereira', $client['name']);
        $this->assertSame('911111111', $client['phone']);
    }

    public function test_the_birthday_popup_shows_the_fuller_real_vida_name_and_the_phone(): void
    {
        $proposalId = $this->seedPolicyholder('Marta', '555555555', '917777777', '1985-03-15');
        $this->seedPolicy('POL-BDAY', '555555555', 'MARTA SOFIA LOPES', $proposalId);

        $client = collect($this->homepageProps('2026-03-15')['birthdaysToday'])->firstWhere('number', 'POL-BDAY');

        $this->assertNotNull($client, 'pré-condição: o aniversário é na data simulada');
        $this->assertSame('MARTA SOFIA LOPES', $client['name']);
        $this->assertSame('917777777', $client['phone']);
    }

    public function test_the_at_risk_page_lists_the_client_phone_on_the_cancelled_report(): void
    {
        $this->seedPolicyholder('Ana Maria dos Santos', '123456789', '912345678');
        $this->seedReceipt('cancelled', 'POL-CANC', 'ANA MARIA DOS SANTOS', '123456789');

        $rows = $this->actingAs($this->consultant)
            ->get(route('reminders.at-risk', ['card' => 'cancelled']))
            ->assertOk()
            ->viewData('page')['props']['policies']['data'];

        $row = collect($rows)->firstWhere('policy_number', 'POL-CANC');
        $this->assertSame('912345678', $row['client_phone']);
    }

    // LF-100240 — «Acede ao processo» opens the pop-up's own policy.

    public function test_a_cancelled_policy_popup_opens_that_policys_page(): void
    {
        $policyId = $this->seedPolicy('POL-OPEN', '888888888', 'LUIS FARIA');
        $this->seedReceipt('cancelled', 'POL-OPEN', 'LUIS FARIA', '888888888', $policyId);

        $policy = collect($this->homepageProps()['atRiskPolicies'])->firstWhere('number', 'POL-OPEN');

        $this->assertSame(5, $policy['level']);
        $this->assertSame(route('proposal.review-policy', ['id' => $policyId, 'tab' => 'recibos']), $policy['process_url']);
    }

    public function test_an_overdue_policy_popup_opens_that_policys_page(): void
    {
        $policyId = $this->seedPolicy('POL-LATE', '888888889', 'LUIS FARIA');
        $this->seedReceipt('overdue', 'POL-LATE', 'LUIS FARIA', '888888889', $policyId);

        $policy = collect($this->homepageProps()['atRiskPolicies'])->firstWhere('number', 'POL-LATE');

        $this->assertSame(route('proposal.review-policy', ['id' => $policyId, 'tab' => 'recibos']), $policy['process_url']);
    }

    public function test_a_policy_only_real_vida_knows_opens_the_list_searched_for_that_number(): void
    {
        $this->seedReceipt('cancelled', '7/163748', 'JOAO SEM FICHA', '333333333');

        $policy = collect($this->homepageProps()['atRiskPolicies'])->firstWhere('number', '7/163748');

        $this->assertSame(route('reminders.at-risk', ['search' => '7/163748']), $policy['process_url']);

        // And that list, as the consultant, holds exactly that policy.
        $rows = $this->actingAs($this->consultant)->get($policy['process_url'])->assertOk()
            ->viewData('page')['props']['policies']['data'];
        $this->assertSame(['7/163748'], collect($rows)->pluck('policy_number')->unique()->values()->all());
    }

    public function test_the_birthday_popup_opens_the_clients_policy(): void
    {
        $proposalId = $this->seedPolicyholder('Marta Lopes', '555555556', '917777778', '1985-03-15');
        $policyId = $this->seedPolicy('POL-BDAY3', '555555556', 'MARTA LOPES', $proposalId);

        $client = collect($this->homepageProps('2026-03-15')['birthdaysToday'])->firstWhere('number', 'POL-BDAY3');

        $this->assertNotNull($client, 'pré-condição: o aniversário é na data simulada');
        $this->assertSame(route('proposal.review-policy', ['id' => $policyId, 'tab' => 'recibos']), $client['process_url']);
    }

    public function test_the_consultant_can_open_the_policy_the_popup_links_to(): void
    {
        $policyId = $this->seedPolicy('POL-MINE', '999999999', 'SARA MOTA');
        $this->seedReceipt('cancelled', 'POL-MINE', 'SARA MOTA', '999999999', $policyId);

        $this->actingAs($this->consultant)
            ->get(route('proposal.review-policy', ['id' => $policyId]))
            ->assertOk();
    }

    public function test_fuller_name_prefers_more_words_and_keeps_the_first_on_a_tie(): void
    {
        $this->assertSame('ANA MARIA SILVA', ClientContactResolver::fullerName('Ana', 'ANA MARIA SILVA'));
        $this->assertSame('Ana Silva', ClientContactResolver::fullerName('Ana Silva', 'ANA SILVA'));
        $this->assertSame('Ana Silva', ClientContactResolver::fullerName(null, '  Ana   Silva '));
        $this->assertNull(ClientContactResolver::fullerName(null, '', '   '));
    }

    /** @return array<string, ?string> number => occasion, for the popup on $date */
    private function birthdayPopupOn(string $date): array
    {
        return collect($this->homepageProps($date)['birthdaysToday'])->pluck('occasion', 'number')->all();
    }

    private function seedBirthday(string $number, string $nif, string $birthDate): void
    {
        $proposalId = $this->seedPolicyholder('Cliente ' . $number, $nif, '91' . substr($nif, 0, 7), $birthDate);
        $this->seedPolicy($number, $nif, 'CLIENTE ' . $number, $proposalId);
    }

    /** LF-1410 — dia normal: só os de hoje, não os dos próximos dias (a lista é que tem 15 dias). */
    public function test_the_birthday_popup_on_a_normal_day_only_has_todays_birthdays(): void
    {
        $this->seedBirthday('POL-QUARTA', '300000001', '1980-03-11'); // quarta 2026-03-11
        $this->seedBirthday('POL-QUINTA', '300000002', '1980-03-12'); // amanhã
        $this->seedBirthday('POL-DEZ-DIAS', '300000003', '1980-03-21');

        $this->assertSame(['POL-QUARTA' => null], $this->birthdayPopupOn('2026-03-11'));
    }

    /** LF-1410 — à sexta, os de sábado e domingo vêm antecipados; segunda não. */
    public function test_the_birthday_popup_on_friday_includes_saturday_and_sunday(): void
    {
        $this->seedBirthday('POL-SEXTA', '300000011', '1980-03-13');
        $this->seedBirthday('POL-SABADO', '300000012', '1980-03-14');
        $this->seedBirthday('POL-DOMINGO', '300000013', '1980-03-15');
        $this->seedBirthday('POL-SEGUNDA', '300000014', '1980-03-16');

        $popup = $this->birthdayPopupOn('2026-03-13');

        $this->assertSame(
            ['POL-DOMINGO', 'POL-SABADO', 'POL-SEXTA'],
            collect($popup)->keys()->sort()->values()->all()
        );
        $this->assertNull($popup['POL-SEXTA']);
        $this->assertSame('sábado', $popup['POL-SABADO']);
        $this->assertSame('domingo', $popup['POL-DOMINGO']);
    }

    /** LF-1410 — no próprio sábado o aniversário desse dia continua a aparecer. */
    public function test_the_birthday_popup_on_the_weekend_day_itself_still_shows_it(): void
    {
        $this->seedBirthday('POL-SABADO2', '300000021', '1980-03-14');

        $this->assertSame(['POL-SABADO2' => null], $this->birthdayPopupOn('2026-03-14'));
    }
}
