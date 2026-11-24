<?php

namespace Tests\Feature\Mida;

use App\Models\Lead;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100991 (ronda de qualidade 23): «leads sem contacto há mais de uma
 * semana» era filtrado de cabeça pelo modelo sobre as 15 leads mais
 * recentes; a CEO recebeu uma lead de há 3 dias como «há mais de uma semana».
 */
class MidaListLeadsNoContactTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
        Mail::fake();
    }

    private function lead(User $owner, string $name, int $createdDaysAgo, ?int $contactedDaysAgo): Lead
    {
        $lead = Lead::create(['name' => $name, 'owner_id' => $owner->id, 'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        // Datas escritas à mão: o modelo não as deixa no create.
        DB::table('leads')->where('id', $lead->id)->update([
            'created_at' => now()->subDays($createdDaysAgo),
            'updated_at' => now()->subMinutes($createdDaysAgo),
            'last_contacted_at' => $contactedDaysAgo === null ? null : now()->subDays($contactedDaysAgo),
        ]);

        return $lead;
    }

    /** @return list<string> */
    private function names(array $result): array
    {
        $this->assertTrue($result['ok'] ?? false, json_encode($result));
        $data = json_decode($result['content'], true);

        return array_map(fn ($row) => $row['name'], $data['leads']);
    }

    public function test_no_contact_days_keeps_only_leads_without_contact_since_the_cutoff_oldest_first(): void
    {
        $me = $this->staff('Consultant', 'leads-me@synthetic.test');
        $other = $this->staff('Consultant', 'leads-other@synthetic.test');

        $this->lead($me, 'NEW_3D_NEVER', 3, null);          // criada há 3 dias: NÃO
        $this->lead($me, 'OLD_20D_NEVER', 20, null);        // nunca contactada, criada há 20 dias: sim
        $this->lead($me, 'OLD_30D_CONTACT_10D', 30, 10);    // último contacto há 10 dias: sim
        $this->lead($me, 'OLD_30D_CONTACT_2D', 30, 2);      // contactada há 2 dias: NÃO
        $this->lead($other, 'OTHER_OLD_NEVER', 40, null);   // de outra pessoa: fora do âmbito

        $registry = app(MidaToolRegistry::class);
        $stale = $registry->execute('list_leads', ['no_contact_days' => 7], $me);
        $this->assertSame(['OLD_20D_NEVER', 'OLD_30D_CONTACT_10D'], $this->names($stale));
        $this->assertSame(2, json_decode($stale['content'], true)['total_matching']);

        // Sem o filtro, as quatro do próprio continuam a sair (ordem de main: updated_at).
        $all = $this->names($registry->execute('list_leads', [], $me));
        $this->assertEqualsCanonicalizing(['NEW_3D_NEVER', 'OLD_20D_NEVER', 'OLD_30D_CONTACT_10D', 'OLD_30D_CONTACT_2D'], $all);
        $this->assertSame('NEW_3D_NEVER', $all[0]);

        // Os limites: 0 conta como 1 dia; 1000 como 365.
        $this->assertSame(['OLD_20D_NEVER', 'OLD_30D_CONTACT_10D', 'NEW_3D_NEVER', 'OLD_30D_CONTACT_2D'], $this->names($registry->execute('list_leads', ['no_contact_days' => 0], $me)));
        $this->assertSame([], $this->names($registry->execute('list_leads', ['no_contact_days' => 1000], $me)));
    }

    public function test_the_filter_is_in_the_tool_definition_for_the_model(): void
    {
        $user = $this->staff('Consultant', 'leads-def@synthetic.test');
        $def = collect(app(MidaToolRegistry::class)->definitionsForUser($user))
            ->firstWhere('function.name', 'list_leads')['function'];
        $this->assertArrayHasKey('no_contact_days', $def['parameters']['properties']);
        $this->assertStringContainsString('no_contact_days', $def['description']);
    }
}
