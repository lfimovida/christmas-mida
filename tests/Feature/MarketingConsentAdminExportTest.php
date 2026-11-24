<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\MarketingConsent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1141 — o CSV do registo de consentimentos de marketing, a partir de
 * Admin → Consentimentos de Marketing: só CEO / SuperAdmin, com os filtros da
 * página, as colunas do cartão, sem fórmulas e com cada exportação no log.
 */
class MarketingConsentAdminExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'SuperAdmin', 'MarketingDirector', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function consent(string $email, array $overrides = []): MarketingConsent
    {
        return MarketingConsent::createQuietly(array_merge([
            'email' => $email,
            'name' => 'Nome ' . $email,
            'source' => MarketingConsent::SOURCE_CONTACT,
            'consented' => true,
            'consented_at' => now()->subDays(3),
            'consent_text' => MarketingConsent::CONSENT_TEXT,
            'ip_address' => '198.51.100.7',
            'user_agent' => 'UA-NUNCA-SAI',
        ], $overrides));
    }

    /** @return array<int, array<int, string>> header + rows */
    private function rows($response): array
    {
        $body = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body, 'BOM: o Excel abre em UTF-8');
        $lines = array_values(array_filter(explode("\n", substr($body, 3)), fn ($l) => $l !== ''));

        return array_map(fn ($l) => str_getcsv($l, ';'), $lines);
    }

    private function byEmail(array $rows): array
    {
        $out = [];
        foreach (array_slice($rows, 1) as $r) {
            $out[$r[1]] = $r;
        }

        return $out;
    }

    public function test_ceo_exports_every_column_with_the_double_optin_evidence_and_no_user_agent(): void
    {
        $confirmed = $this->consent('ativo@example.test', [
            'name' => 'João Conceição', 'source' => MarketingConsent::SOURCE_FINANCING,
            'confirmed_at' => now()->subDays(2), 'confirmed_ip' => '203.0.113.9', 'token' => 'TOKEN-NUNCA-SAI',
        ]);
        $this->consent('retirado@example.test', [
            'confirmed_at' => now()->subDays(2), 'confirmed_ip' => '203.0.113.10', 'withdrawn_at' => now()->subDay(),
        ]);
        $this->consent('pendente@example.test');
        $this->consent('recusou@example.test', ['consented' => false, 'consented_at' => null]);

        $response = $this->actingAs($this->user('CEO'))->get(route('admin.marketing-consents.export'));
        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));

        $rows = $this->rows($response);
        $this->assertSame(['Nome', 'Email', 'Telefone', 'Origem', 'Data', 'Estado', 'Retirado em', 'Confirmado em (double opt-in)', 'IP da confirmação', 'Nota'], $rows[0]); // LF-1819: + Nota
        $byEmail = $this->byEmail($rows);
        $this->assertCount(4, $byEmail);

        $a = $byEmail['ativo@example.test'];
        $this->assertSame('João Conceição', $a[0], 'acentos intactos');
        $this->assertSame('Financiamento', $a[3]);
        $this->assertSame($confirmed->consented_at->format('Y-m-d H:i:s'), $a[4]);
        $this->assertSame('Ativo', $a[5]);
        $this->assertSame('', $a[6]);
        $this->assertSame($confirmed->confirmed_at->format('Y-m-d H:i:s'), $a[7]);
        $this->assertSame('203.0.113.9', $a[8]);

        $this->assertSame('Retirado', $byEmail['retirado@example.test'][5]);
        $this->assertNotSame('', $byEmail['retirado@example.test'][6], 'a data em que foi retirado');
        $this->assertSame('Por confirmar', $byEmail['pendente@example.test'][5]);
        $this->assertSame('', $byEmail['pendente@example.test'][8], 'sem confirmação, sem IP');
        $this->assertSame('Recusado', $byEmail['recusou@example.test'][5]);
        $this->assertNotSame('', $byEmail['recusou@example.test'][4], 'uma recusa tem a data do registo');

        $csv = $response->streamedContent();
        $this->assertStringNotContainsString('UA-NUNCA-SAI', $csv);
        $this->assertStringNotContainsString('TOKEN-NUNCA-SAI', $csv);
    }

    public function test_the_active_filter_exports_only_active_consents_and_search_narrows(): void
    {
        $this->consent('ativo@example.test', ['confirmed_at' => now(), 'confirmed_ip' => '203.0.113.9']);
        $this->consent('outro-ativo@example.test', ['confirmed_at' => now(), 'confirmed_ip' => '203.0.113.9']);
        $this->consent('pendente@example.test');
        $this->consent('retirado@example.test', ['confirmed_at' => now(), 'withdrawn_at' => now()]);
        $ceo = $this->user('CEO');

        // Âncora: sem filtro saem as quatro.
        $this->assertCount(4, $this->byEmail($this->rows($this->actingAs($ceo)->get(route('admin.marketing-consents.export')))));

        $active = $this->byEmail($this->rows($this->actingAs($ceo)->get(route('admin.marketing-consents.export', ['status' => 'active']))));
        $this->assertSame(['ativo@example.test', 'outro-ativo@example.test'], collect(array_keys($active))->sort()->values()->all());

        $searched = $this->byEmail($this->rows($this->actingAs($ceo)->get(route('admin.marketing-consents.export', ['status' => 'active', 'search' => 'outro']))));
        $this->assertSame(['outro-ativo@example.test'], array_keys($searched));
    }

    public function test_phone_comes_from_the_origin_record_or_else_from_the_lead_with_that_email(): void
    {
        $origin = Lead::create(['source' => 'pessoal', 'name' => 'Origem', 'email' => 'origem@example.test', 'phone' => '+351912000111', 'interest' => 'seguro', 'status' => 'novo']);
        $this->consent('origem@example.test', ['consentable_type' => $origin->getMorphClass(), 'consentable_id' => $origin->id]);
        // LF-100723: a lead já existia quando o consentimento foi dado.
        Lead::create(['source' => 'pessoal', 'name' => 'Pelo email', 'email' => 'contacto@example.test', 'phone' => '936000222', 'interest' => 'seguro', 'status' => 'novo'])
            ->forceFill(['created_at' => now()->subDays(4)])->saveQuietly();
        $this->consent('contacto@example.test');
        // Uma lead criada DEPOIS do consentimento com o mesmo email (um
        // formulário público de quem sabe o email) nunca dá o telefone.
        $this->consent('depois@example.test');
        Lead::create(['source' => 'centro_lf', 'name' => 'Depois', 'email' => 'depois@example.test', 'phone' => '939000333', 'interest' => 'seguro', 'status' => 'novo']);
        $this->consent('sem-telefone@example.test');
        // Um tipo de origem sem telefone (ou que já não existe) não parte a exportação.
        $this->consent('tipo-antigo@example.test', ['consentable_type' => 'App\\Models\\JaNaoExiste', 'consentable_id' => 99]);

        $byEmail = $this->byEmail($this->rows($this->actingAs($this->user('SuperAdmin'))->get(route('admin.marketing-consents.export'))));
        $this->assertSame("'+351912000111", $byEmail['origem@example.test'][2], 'o + do telefone leva a plica (CsvValue), não vira fórmula');
        $this->assertSame("'+351936000222", $byEmail['contacto@example.test'][2], 'o da lead com esse email (normalizado pela lead)');
        $this->assertSame('', $byEmail['sem-telefone@example.test'][2]);
        $this->assertSame('', $byEmail['depois@example.test'][2], 'lead posterior ao consentimento');
        $this->assertSame('', $byEmail['tipo-antigo@example.test'][2]);
    }

    public function test_formula_cells_are_neutralised(): void
    {
        $this->consent('evil@example.test', ['name' => "=cmd|' /C calc'!A1"]);

        $byEmail = $this->byEmail($this->rows($this->actingAs($this->user('CEO'))->get(route('admin.marketing-consents.export'))));
        $this->assertSame("'=cmd|' /C calc'!A1", $byEmail['evil@example.test'][0]);
    }

    public function test_who_cannot_export_gets_nothing_by_url(): void
    {
        $this->consent('alguem@example.test');

        // Âncora: o CEO exporta.
        $this->actingAs($this->user('CEO'))->get(route('admin.marketing-consents.export'))->assertOk();

        // O Diretor de Marketing vê a página mas não exporta (decisão em aberto do LF-1131).
        $md = $this->user('MarketingDirector');
        $this->actingAs($md)->get(route('admin.marketing-consents.index'))->assertOk();
        $this->actingAs($md)->get(route('admin.marketing-consents.export'))->assertForbidden();

        // Quem nem vê a página é mandado embora pelo middleware, sem ficheiro.
        $consultant = $this->actingAs($this->user('Consultant'))->get(route('admin.marketing-consents.export'));
        $consultant->assertRedirect();
        $this->assertStringNotContainsString('alguem@example.test', (string) $consultant->getContent());

        auth()->logout();
        $this->get(route('admin.marketing-consents.export'))->assertRedirect(route('login'));
    }

    public function test_the_page_offers_the_button_only_to_who_can_export(): void
    {
        $this->actingAs($this->user('CEO'))->get(route('admin.marketing-consents.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Admin/MarketingConsents')->where('can.export', true));
        $this->actingAs($this->user('SuperAdmin'))->get(route('admin.marketing-consents.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.export', true));
        $this->actingAs($this->user('MarketingDirector'))->get(route('admin.marketing-consents.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.export', false));
    }

    public function test_each_export_is_logged_without_the_search_term(): void
    {
        $this->consent('alguem@example.test');
        $ceo = $this->user('CEO');
        Log::spy();

        $this->actingAs($ceo)->get(route('admin.marketing-consents.export', ['search' => 'alguem@example.test', 'status' => 'pending']))->assertOk();

        Log::shouldHaveReceived('info')->withArgs(function ($message, $context = []) use ($ceo) {
            return str_contains($message, 'LF-1141')
                && $context['user_id'] === $ceo->id
                && $context['status'] === 'pending'
                && $context['search_length'] === mb_strlen('alguem@example.test')
                && $context['rows'] === 1
                && ! str_contains(json_encode($context), 'alguem@example.test');
        })->once();
    }
}
