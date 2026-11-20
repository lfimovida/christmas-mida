<?php

namespace Tests\Feature;

use App\Models\AgendaEntry;
use App\Models\Lead;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1712 (Plataforma 2.0, AG3) — S1: a tabela agenda_entries e a leitura da
 * própria agenda (GET /agenda/entradas), atrás de PLATFORM_V2_AGENDA_ENABLED.
 */
class AgendaEntriesReadApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'Consultant', 'NationalCoordinator', 'Trainee', 'AcademyDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        config(['features.platform_v2_agenda' => true]);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function entry(User $owner, array $attrs = []): AgendaEntry
    {
        return AgendaEntry::create(array_merge([
            'owner_user_id' => $owner->id,
            'type' => 'reuniao',
            'title' => 'Reunião com o cliente',
            'starts_at' => '2026-11-20 10:00:00',
            'ends_at' => '2026-11-20 11:00:00',
            'subject_type' => 'processo',
            'subject_id' => 0,
            'source' => 'manual',
            'status' => 'confirmada',
            'created_by_user_id' => $owner->id,
            'location' => 'Cartório de Vila Real',
        ], $attrs));
    }

    private function fetch(User $user, array $query = ['de' => '2026-11-01', 'ate' => '2026-11-30'])
    {
        return $this->actingAs($user)->getJson(route('agenda.entries.index', $query));
    }

    public function test_flag_off_answers_404_for_everyone(): void
    {
        config(['features.platform_v2_agenda' => false]);

        $this->fetch($this->userWithRole('CEO'))->assertNotFound();
        $this->fetch($this->userWithRole('Consultant'))->assertNotFound();
    }

    public function test_features_agenda_reads_the_config_flag(): void
    {
        config(['features.platform_v2_agenda' => false]);
        $this->assertFalse(\App\Support\Features::agenda());
        config(['features.platform_v2_agenda' => true]);
        $this->assertTrue(\App\Support\Features::agenda());
    }

    public function test_only_the_requesters_own_entries_are_returned(): void
    {
        $me = $this->userWithRole('Consultant');
        $other = $this->userWithRole('Consultant');
        $mine = $this->entry($me);
        $this->entry($other, ['title' => 'Agenda de outra pessoa']);

        $response = $this->fetch($me, ['de' => '2026-11-01', 'ate' => '2026-11-30', 'owner_user_id' => $other->id])->assertOk();

        $this->assertSame([$mine->id], array_column($response->json('entries'), 'id'));
        $this->assertStringNotContainsString('Agenda de outra pessoa', $response->getContent());
    }

    public function test_an_entry_on_a_visible_process_shows_its_title_and_subject(): void
    {
        $me = $this->userWithRole('Consultant');
        $proposal = Proposal::factory()->credit()->create(['creator_id' => $me->id]);
        $this->entry($me, ['subject_id' => $proposal->id]);

        $row = $this->fetch($me)->assertOk()->json('entries.0');

        $this->assertFalse($row['hidden']);
        $this->assertSame('Reunião com o cliente', $row['title']);
        $this->assertSame('Cartório de Vila Real', $row['location']);
        $this->assertSame(['type' => 'processo', 'id' => $proposal->id], $row['subject']);
    }

    public function test_an_entry_on_a_process_the_owner_can_no_longer_open_keeps_time_but_hides_the_rest(): void
    {
        $me = $this->userWithRole('Consultant');
        $someoneElse = $this->userWithRole('Consultant');
        // The process moved to another consultant after the entry was booked.
        $proposal = Proposal::factory()->credit()->create(['creator_id' => $someoneElse->id, 'assigned_id' => $someoneElse->id]);
        $this->entry($me, ['subject_id' => $proposal->id]);

        $response = $this->fetch($me)->assertOk();
        $row = $response->json('entries.0');

        $this->assertTrue($row['hidden']);
        $this->assertNull($row['title']);
        $this->assertNull($row['location']);
        $this->assertNull($row['subject']);
        $this->assertSame('reuniao', $row['type']);
        $this->assertNotNull($row['starts_at']);
        $this->assertStringNotContainsString('Cartório', $response->getContent());
    }

    public function test_a_role_outside_the_process_pages_never_resolves_a_process_even_if_the_scope_would(): void
    {
        // AcademyDirector is not in ProcessManagementAccess::ROLES: /processos
        // refuses her, so the agenda must not reveal a process title either.
        $director = $this->userWithRole('AcademyDirector');
        $proposal = Proposal::factory()->credit()->create(['creator_id' => $director->id]);
        $this->entry($director, ['subject_id' => $proposal->id]);

        $this->assertTrue($this->fetch($director)->assertOk()->json('entries.0.hidden'));
    }

    public function test_a_lead_the_owner_sees_resolves(): void
    {
        $me = $this->userWithRole('Consultant');
        $lead = Lead::create(['source' => 'pessoal', 'name' => 'Lead Própria', 'phone' => '911111111', 'interest' => 'seguro', 'owner_id' => $me->id]);
        $this->entry($me, ['type' => 'chamada', 'subject_type' => 'lead', 'subject_id' => $lead->id]);

        $row = $this->fetch($me)->assertOk()->json('entries.0');

        $this->assertFalse($row['hidden']);
        $this->assertSame(['type' => 'lead', 'id' => $lead->id], $row['subject']);
    }

    public function test_a_subject_key_outside_the_whitelist_is_hidden_and_never_instantiated(): void
    {
        $me = $this->userWithRole('CEO');
        $this->entry($me, ['subject_type' => 'App\\Models\\User', 'subject_id' => $me->id]);
        $this->entry($me, ['subject_type' => 'apolice', 'subject_id' => 1, 'starts_at' => '2026-11-21 10:00:00', 'ends_at' => null]);

        $rows = $this->fetch($me)->assertOk()->json('entries');

        $this->assertCount(2, $rows);
        $this->assertSame([true, true], array_column($rows, 'hidden'));
        $this->assertNull(AgendaEntry::visibleSubjectsQuery('App\\Models\\User', $me));
    }

    public function test_a_missing_real_estate_process_is_hidden(): void
    {
        $me = $this->userWithRole('CEO');
        $this->entry($me, ['subject_type' => 'imovel', 'subject_id' => 999999]);

        $this->assertTrue($this->fetch($me)->assertOk()->json('entries.0.hidden'));
    }

    /** §8 (André 17/11, LF-1412): uma reunião com colegas sem registo mostra-se a quem a marcou. */
    public function test_a_meeting_without_a_record_shows_its_title_to_its_owner(): void
    {
        $me = $this->userWithRole('Consultant');
        $entry = $this->entry($me, ['type' => 'reuniao', 'subject_type' => null, 'subject_id' => null, 'title' => 'Reunião de equipa']);

        $row = $this->fetch($me)->assertOk()->json('entries.0');

        $this->assertSame($entry->id, $row['id']);
        $this->assertFalse($row['hidden']);
        $this->assertSame('Reunião de equipa', $row['title']);
        $this->assertNull($row['subject']);
    }

    /** Só a reunião pode não ter registo (Q1): outro tipo sem registo fica escondido, nunca aberto. */
    public function test_any_other_type_without_a_record_stays_hidden(): void
    {
        $me = $this->userWithRole('Consultant');
        $this->entry($me, ['type' => 'escritura', 'subject_type' => null, 'subject_id' => null, 'title' => 'Escritura sem registo']);

        $row = $this->fetch($me)->assertOk()->json('entries.0');

        $this->assertTrue($row['hidden']);
        $this->assertNull($row['title']);
        $this->assertNull($row['subject']);
    }

    public function test_range_is_required_ordered_and_capped_at_62_calendar_days(): void
    {
        $me = $this->userWithRole('Consultant');

        $this->fetch($me, [])->assertUnprocessable()->assertJsonValidationErrors(['de', 'ate']);
        $this->fetch($me, ['de' => '2026-11-30', 'ate' => '2026-11-01'])->assertUnprocessable()->assertJsonValidationErrors(['ate']);
        $this->fetch($me, ['de' => '2026-01-01', 'ate' => '2026-03-03'])->assertOk(); // 62 days
        $this->fetch($me, ['de' => '2026-01-01', 'ate' => '2026-03-04'])->assertUnprocessable()->assertJsonValidationErrors(['ate']);
    }

    public function test_the_window_includes_entries_that_started_before_but_end_inside_it(): void
    {
        $me = $this->userWithRole('CEO');
        $spanning = $this->entry($me, ['subject_type' => 'imovel', 'subject_id' => 1, 'starts_at' => '2026-10-31 22:00:00', 'ends_at' => '2026-11-01 09:00:00']);
        $this->entry($me, ['subject_type' => 'imovel', 'subject_id' => 1, 'starts_at' => '2026-10-30 10:00:00', 'ends_at' => '2026-10-30 11:00:00']);
        $this->entry($me, ['subject_type' => 'imovel', 'subject_id' => 1, 'starts_at' => '2026-12-01 00:00:00', 'ends_at' => null]);

        $this->assertSame([$spanning->id], array_column($this->fetch($me)->assertOk()->json('entries'), 'id'));
    }

    public function test_the_national_coordinator_stays_blocked_like_calendario(): void
    {
        $this->fetch($this->userWithRole('NationalCoordinator'))->assertRedirect(route('homepage'));
    }

    /** Revisão do Vitor 20/11: email verificado, como as outras páginas da plataforma (negar). */
    public function test_an_unverified_email_is_refused(): void
    {
        $user = User::factory()->unverified()->create();
        $user->assignRole('Consultant');
        $this->entry($user);

        $this->fetch($user)->assertForbidden();
        $this->actingAs($user)->get(route('agenda.entries.index', ['de' => '2026-11-01', 'ate' => '2026-11-30']))
            ->assertRedirect(route('verification.notice'));
    }

    /** O mesmo papel com o email verificado entra (conceder); o NC continua fora (calendario.ver). */
    public function test_every_role_with_calendario_ver_reads_its_agenda_once_verified(): void
    {
        foreach (['CEO', 'Consultant', 'Trainee', 'AcademyDirector'] as $role) {
            $user = $this->userWithRole($role);
            $this->assertNotNull($user->email_verified_at);
            $this->fetch($user)->assertOk()->assertJsonStructure(['entries']);
        }
        $this->fetch($this->userWithRole('NationalCoordinator'))->assertRedirect(route('homepage'));
    }

    /**
     * Revisão do Vitor 20/11: os dias são de Lisboa também no verão (UTC+1).
     * 23:30 de 14/07 é de 14/07 e 00:30 de 15/07 é de 15/07, e uma hora que
     * chega em UTC (23:30Z de 14/07 = 00:30 de 15/07 em Lisboa) cai em 15/07.
     */
    public function test_day_bounds_are_lisbon_days_in_summer_time(): void
    {
        config(['app.timezone' => 'Europe/Lisbon']);
        $me = $this->userWithRole('CEO');
        $late = $this->entry($me, ['type' => 'reuniao', 'subject_type' => null, 'subject_id' => null, 'starts_at' => '2026-07-14 23:30:00', 'ends_at' => null]);
        $early = $this->entry($me, ['type' => 'reuniao', 'subject_type' => null, 'subject_id' => null, 'starts_at' => '2026-07-15 00:30:00', 'ends_at' => null]);
        $utc = $this->entry($me, ['type' => 'reuniao', 'subject_type' => null, 'subject_id' => null,
            'starts_at' => \Illuminate\Support\Carbon::parse('2026-07-14 23:30:00', 'UTC'), 'ends_at' => null]);

        $day14 = $this->fetch($me, ['de' => '2026-07-14', 'ate' => '2026-07-14'])->assertOk()->json('entries');
        $this->assertSame([$late->id], array_column($day14, 'id'));

        $day15 = $this->fetch($me, ['de' => '2026-07-15', 'ate' => '2026-07-15'])->assertOk()->json('entries');
        $this->assertEqualsCanonicalizing([$early->id, $utc->id], array_column($day15, 'id'));
        $byId = array_column($day15, 'starts_at', 'id');
        $this->assertSame('2026-07-15T00:30:00+01:00', $byId[$utc->id]);
        $this->assertSame('2026-07-15T00:30:00+01:00', $byId[$early->id]);
        $this->assertSame('2026-07-15 00:30:00', \DB::table('agenda_entries')->where('id', $utc->id)->value('starts_at'));
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->getJson(route('agenda.entries.index', ['de' => '2026-11-01', 'ate' => '2026-11-30']))->assertUnauthorized();
    }

    public function test_deleting_the_account_deletes_its_agenda_explicitly(): void
    {
        $me = $this->userWithRole('Consultant');
        $this->entry($me);

        $me->delete();

        $this->assertSame(0, AgendaEntry::count());
    }

    public function test_the_table_has_the_s1_columns_and_down_drops_it(): void
    {
        $this->assertTrue(Schema::hasColumns('agenda_entries', [
            'owner_user_id', 'type', 'title', 'starts_at', 'ends_at', 'all_day', 'subject_type', 'subject_id',
            'source', 'status', 'created_by_user_id', 'confirmed_by_user_id', 'confirmed_at', 'done_at', 'location',
        ]));

        $migration = require database_path('migrations/2026_11_17_120000_create_agenda_entries_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('agenda_entries'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('agenda_entries'));
    }
}
