<?php

namespace Tests\Feature\Mida;

use App\Services\Mida\MidaNavigation;
use App\Services\Mida\MidaSystemPrompt;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;

/**
 * LF-100271 (validação de 29/09 na 39523dcfb): o mapa da plataforma no prompt
 * da Mida indicava /propostas/rever — que não existe — a todos os perfis, e
 * «abre o simulador de crédito» ia para /processos por não haver destino.
 */
class MidaPlatformMapTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    /** @return list<string> os caminhos que o mapa indica, com {id} normalizado */
    private function mapPaths(string $map): array
    {
        preg_match_all('#(?<![\w/])/[a-z][a-z0-9\-/{}]*#', $map, $m);

        return array_values(array_unique(array_map(fn ($p) => rtrim($p, '/'), $m[0])));
    }

    /** @return list<string> URIs GET registadas, com os parâmetros reduzidos a {} */
    private function getRoutes(): array
    {
        $uris = [];
        foreach (Route::getRoutes() as $route) {
            if (in_array('GET', $route->methods(), true)) {
                $uris[] = '/' . ltrim(preg_replace('/\{[^}]+\}/', '{}', $route->uri()), '/');
            }
        }

        return $uris;
    }

    /** O mapa de um papel, com ou sem a área de seguros. */
    private function mapFor(string $role, bool $insurance = true): string
    {
        $user = MidaEvalGrader::fakeUser($role);
        $user->forceFill(['can_access_insurance' => $insurance]);

        return MidaSystemPrompt::platformMap($user);
    }

    public function test_every_path_in_every_role_map_is_a_real_get_route(): void
    {
        $this->assertContains('/comissoes', $this->mapPaths($this->mapFor('Consultant')));
        $this->assertContains('/proposta/revisao', $this->mapPaths($this->mapFor('Consultant')));

        $routes = $this->getRoutes();
        foreach ([...MidaEvalGrader::ALL_ROLES, 'CreditTeamManager', '3D Designer'] as $role) {
            foreach ([true, false] as $insurance) {
                foreach ($this->mapPaths($this->mapFor($role, $insurance)) as $path) {
                    $this->assertContains(preg_replace('/\{[^}]+\}/', '{}', $path), $routes, "O mapa do {$role} indica {$path}, que não é uma rota GET.");
                }
            }
        }
    }

    /**
     * LF-100271 — o mapa é por papel: só os caminhos que o papel abre. A âncora
     * de cada ausência é outro papel que tem o caminho.
     */
    public function test_each_role_map_only_lists_what_the_role_opens(): void
    {
        $has = fn (string $role, string $path, bool $insurance = true) => in_array($path, $this->mapPaths($this->mapFor($role, $insurance)), true);

        // Bloqueados ao Coordenador Nacional (NationalCoordinatorBlockedRoutes).
        foreach (['/ranking', '/documentos', '/calendario'] as $path) {
            $this->assertTrue($has('Consultant', $path), $path);
            $this->assertFalse($has('NationalCoordinator', $path), $path);
        }
        // /painel/* segue DashboardAccess::ROUTE_ROLES.
        $this->assertTrue($has('FinancialDirector', '/painel/pagamentos'));
        $this->assertFalse($has('Consultant', '/painel/pagamentos'));
        $this->assertTrue($has('NationalCoordinator', '/painel/carteiras'));
        $this->assertFalse($has('Consultant', '/painel/carteiras'));
        $this->assertTrue($has('TeamDirector', '/painel/equipa'));
        $this->assertFalse($has('Consultant', '/painel/equipa'));
        // /equipa segue StaffManagementAccess; /academia o `role:` da rota.
        $this->assertTrue($has('TeamDirector', '/equipa'));
        $this->assertFalse($has('Consultant', '/equipa'));
        $this->assertTrue($has('CEO', '/academia'));
        $this->assertFalse($has('Consultant', '/academia'));
        // Processos: ProcessManagementAccess; seguros: can_access_insurance.
        $this->assertTrue($has('Consultant', '/processos'));
        $this->assertFalse($has('MarketingDirector', '/processos'));
        $this->assertFalse($has('Consultant', '/simulacoes', false));
        $this->assertFalse($has('Consultant', '/lembretes/apolices-em-risco', false));
        // O atalho do /painel não verifica a área de seguros; o mapa verifica.
        $this->assertTrue($has('MarketingDirector', '/lembretes/apolices-em-risco'));
        $this->assertFalse($has('MarketingDirector', '/lembretes/apolices-em-risco', false));
        // Comissões: a financeira para quem tem o cartão financeiro.
        $this->assertTrue($has('CEO', '/comissoes/financeira'));
        $this->assertFalse($has('CEO', '/comissoes'));
        $this->assertFalse($has('MarketingDirector', '/comissoes'));
        // O 3D Designer só tem a página inicial, o perfil e o manual (LF-1437).
        $this->assertSame(['/manual'], $this->mapPaths($this->mapFor('3D Designer')));
        // Academia: documentos e calendário da própria academia.
        $this->assertTrue($has('Trainee', '/academia/meus-documentos'));
        $this->assertFalse($has('Trainee', '/documentos'));
    }

    /**
     * A prova ao contrário, na rota: uma conta real de cada papel abre cada
     * caminho do SEU mapa sem 403, 404 nem ser mandada embora.
     */
    public function test_every_path_in_a_role_map_opens_for_that_role(): void
    {
        foreach ([...MidaEvalGrader::ALL_ROLES, 'CreditTeamManager', '3D Designer'] as $role) {
            \Spatie\Permission\Models\Role::findOrCreate($role, 'web');
        }
        // As páginas de seguros leem os setores de negócio; sem eles davam 500.
        $this->seed(\Database\Seeders\BusinessSectorSeeder::class);
        $opened = 0;
        foreach (['Consultant', 'NationalCoordinator', 'FinancialDirector', 'TeamDirector', 'MarketingDirector', 'Trainee', 'CEO', 'CreditTeamManager', '3D Designer'] as $role) {
            $user = \App\Models\User::factory()->create(['can_access_insurance' => true, 'email_verified_at' => now()]);
            $user->assignRole($role);
            if ($role === 'Trainee') {
                // Um formando a sério tem ficha na Academia; sem ela as páginas
                // dele mandam-no para casa («Não é formando»).
                $candidate = \App\Models\AcademyCandidate::create([
                    'nome_completo' => $user->name, 'email' => $user->email, 'contacto' => '910000000', 'status' => 'registered',
                ]);
                \App\Models\AcademyTrainee::create([
                    'candidate_id' => $candidate->id, 'user_id' => $user->id, 'status' => 'registered', 'registration_date' => now()->toDateString(),
                ]);
            }
            foreach ($this->mapPaths(MidaSystemPrompt::platformMap($user)) as $path) {
                if (str_contains($path, '{')) {
                    continue;
                }
                $response = $this->actingAs($user)->get($path);
                $status = $response->getStatusCode();
                $this->assertLessThan(400, $status, "{$role} → {$path} deu {$status}.");
                if ($response->isRedirect()) {
                    $target = parse_url((string) $response->headers->get('Location'), PHP_URL_PATH) ?: '/';
                    $this->assertNotContains($target, ['/', '/pagina-inicial', '/iniciar-sessao'], "{$role} → {$path} foi mandado para {$target}.");
                }
                $opened++;
            }
        }
        $this->assertGreaterThan(70, $opened);
    }

    public function test_review_proposals_is_only_in_the_map_of_roles_the_route_admits(): void
    {
        $prompt = fn (string $role, bool $insurance = true) => MidaSystemPrompt::build(
            tap(MidaEvalGrader::fakeUser($role), fn ($u) => $u->forceFill(['can_access_insurance' => $insurance])),
            [],
            '',
        );

        $this->assertStringContainsString('/proposta/revisao', $prompt('Consultant'));
        $this->assertStringContainsString('/proposta/revisao', $prompt('Coordinator'));
        // LF-1503 — o Coordenador Nacional voltou a «Rever Propostas».
        $this->assertStringContainsString('/proposta/revisao', $prompt('NationalCoordinator'));
        $this->assertStringNotContainsString('/proposta/revisao', $prompt('OperationsDirector'));
        $this->assertStringNotContainsString('/proposta/revisao', $prompt('Consultant', false));
        $this->assertStringNotContainsString('/propostas/rever', $prompt('Consultant'));

        // /apolices redirige para a mesma página (PolicyController): também não
        // pode chegar a quem a rota recusa. A âncora é o Consultant.
        $alias = '#(?<![\w-])/apolices(?![\w/-])#';
        $this->assertMatchesRegularExpression($alias, $prompt('Consultant'));
        $this->assertMatchesRegularExpression($alias, $prompt('NationalCoordinator'));
        $this->assertDoesNotMatchRegularExpression($alias, $prompt('OperationsDirector'));
        $this->assertDoesNotMatchRegularExpression($alias, $prompt('Consultant', false));
    }

    /**
     * LF-1403 — quem entra nas duas listas tem um só cartão «Rever» (separadores
     * Seguros e Crédito); a Mida descreve-o assim só a esses perfis, pela mesma
     * condição que o cartão (ReviewProposalsAccess + ProcessManagementAccess).
     */
    public function test_the_unified_review_card_is_described_only_to_who_has_both_lists(): void
    {
        $unified = 'cartão «Rever» na página inicial';

        $this->assertStringContainsString($unified, $this->mapFor('Consultant'));
        $this->assertStringContainsString($unified, $this->mapFor('TeamDirector'));
        $this->assertStringContainsString($unified, $this->mapFor('NationalCoordinator'));
        // Só /processos, sem a revisão de seguros: continua «Processos de Crédito».
        $this->assertStringNotContainsString($unified, $this->mapFor('OperationsDirector'));
        $this->assertStringNotContainsString($unified, $this->mapFor('CreditManager'));
        // Conta só-crédito: não entra em /proposta/revisao.
        $this->assertStringNotContainsString($unified, $this->mapFor('Consultant', false));
        $this->assertStringNotContainsString('/proposta/revisao', $this->mapFor('Consultant', false));
    }

    public function test_the_credit_simulator_is_a_destination_of_its_own(): void
    {
        $navigation = app(MidaNavigation::class);
        $this->assertSame(['destination' => 'processes'], $navigation->explicitCommand('abre os processos de crédito'));
        $this->assertSame(['destination' => 'credit_simulator'], $navigation->explicitCommand('abre o simulador de crédito'));
        $this->assertSame(['destination' => 'credit_simulator'], $navigation->explicitCommand('Mida, abre o simulador de crédito habitação, por favor'));
        // «o simulador» sozinho também pode ser o de seguros: fica para o modelo.
        $this->assertNull($navigation->explicitCommand('abre o simulador'));

        $user = MidaEvalGrader::fakeUser('MarketingDirector');
        $user->forceFill(['email_verified_at' => now()]);
        $result = $navigation->resolve(['destination' => 'credit_simulator'], $user);
        $this->assertSame('/simulador-credito', $result['navigation']['url'] ?? null);

        // LF-100154 — a rota passou a mandar para /verificar-email quem não tem
        // o email confirmado (antes: 402 de 407 contas em dev, todas marcadas
        // como verificadas pela migração). A Mida acompanha a plataforma.
        $unverified = MidaEvalGrader::fakeUser('Consultant');
        $unverified->forceFill(['email_verified_at' => null]);
        $this->assertFalse($navigation->resolve(['destination' => 'credit_simulator'], $unverified)['ok']);
    }

    /**
     * A premissa da decisão acima, medida na rota e não lida no código: desde a
     * LF-100154 uma conta sem email confirmado é mandada para /verificar-email
     * em /leads e /simulador-credito, e a Mida recusa os dois destinos; com o
     * email confirmado, rota e Mida abrem.
     */
    public function test_the_verified_middleware_stops_an_unconfirmed_account_and_mida_follows(): void
    {
        // O LeadController consulta outros papéis pelo nome: têm de existir.
        foreach ([...MidaEvalGrader::ALL_ROLES, 'CreditTeamManager'] as $role) {
            \Spatie\Permission\Models\Role::findOrCreate($role, 'web');
        }
        $user = \App\Models\User::factory()->create(['email_verified_at' => null]);
        $user->assignRole('Consultant');
        $this->assertFalse($user->hasVerifiedEmail());

        $navigation = app(MidaNavigation::class);
        foreach (['credit-simulator.internal' => 'credit_simulator', 'leads.index' => 'leads'] as $route => $destination) {
            $this->actingAs($user)->get(route($route))->assertRedirect(route('verification.notice'));
            $this->assertFalse($navigation->resolve(['destination' => $destination], $user)['ok'], $destination);
        }

        $user->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($user)->get(route('credit-simulator.internal'))->assertOk();
        $this->actingAs($user)->get(route('leads.index'))->assertOk();
        $this->assertTrue($navigation->resolve(['destination' => 'leads'], $user)['ok']);
    }

    /**
     * LF-100271 — «Comissões» só aparece no /painel como atalho GANHO pelo uso
     * (ShortcutService). Quando a plataforma o oferece a alguém sem o cartão, a
     * Mida oferece também; sem o histórico, não.
     */
    public function test_an_earned_dashboard_shortcut_offers_commissions(): void
    {
        foreach ([...MidaEvalGrader::ALL_ROLES, 'CreditTeamManager'] as $role) {
            \Spatie\Permission\Models\Role::findOrCreate($role, 'web');
        }
        $navigation = app(MidaNavigation::class);
        $user = \App\Models\User::factory()->create(['can_access_insurance' => true]);
        $user->assignRole('MarketingDirector');

        $this->assertFalse($navigation->resolve(['destination' => 'commissions'], $user)['ok']);
        $this->assertNotContains('/comissoes', $this->mapPaths(MidaSystemPrompt::platformMap($user)));

        \Illuminate\Support\Facades\DB::table('feature_visits')->insert([
            'user_id' => $user->id, 'feature_key' => 'commissions', 'day' => now()->subDay()->toDateString(), 'visits' => 3,
        ]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertContains('commissions', app(\App\Services\FeatureUsage\ShortcutService::class)->topKeys($user));

        $this->assertSame('/comissoes', $navigation->resolve(['destination' => 'commissions'], $user)['navigation']['url'] ?? null);
        $this->assertContains('/comissoes', $this->mapPaths(MidaSystemPrompt::platformMap($user)));

        // Quem nunca vê o «Navegar por objetivo» (o /painel redirige-o) não ganha
        // atalhos, mesmo com visitas: a Coordenação Administrativa que abriu a
        // lista de apólices em risco por uma notificação não a tem no painel.
        $admin = \App\Models\User::factory()->create(['can_access_insurance' => true]);
        $admin->assignRole('AdministrativeCoordinator');
        \Illuminate\Support\Facades\DB::table('feature_visits')->insert([
            ['user_id' => $admin->id, 'feature_key' => 'at-risk', 'day' => now()->subDay()->toDateString(), 'visits' => 5],
            ['user_id' => $admin->id, 'feature_key' => 'commissions', 'day' => now()->subDay()->toDateString(), 'visits' => 5],
        ]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertContains('at-risk', app(\App\Services\FeatureUsage\ShortcutService::class)->topKeys($admin));
        $this->assertFalse($navigation->resolve(['destination' => 'at_risk_policies'], $admin)['ok']);
        $this->assertFalse($navigation->resolve(['destination' => 'commissions'], $admin)['ok']);
    }

    /**
     * LF-100966 — a caixa de tickets (/tickets) é de todos: sem a linha no mapa a
     * Mida dizia que não havia pedidos de suporte, ou lia notificações como tal.
     */
    public function test_support_tickets_are_in_every_map_and_are_not_notifications(): void
    {
        foreach (['CEO', 'FinancialDirector', 'NationalCoordinator', 'Consultant', 'CreditManager', 'Trainee'] as $role) {
            $map = MidaSystemPrompt::platformMap(MidaEvalGrader::fakeUser($role));
            $this->assertContains('/tickets', $this->mapPaths($map), $role);
            $this->assertStringContainsString('as notificações não são pedidos de suporte', $map, $role);
        }
        $this->assertContains('/tickets', $this->getRoutes());

        // /tickets mostra só os do próprio, a todos; gerir todos é /admin/tickets
        // (role:SuperAdmin|CEO), só no mapa de quem o abre.
        $this->assertContains('/admin/tickets', $this->mapPaths(MidaSystemPrompt::platformMap(MidaEvalGrader::fakeUser('CEO'))));
        foreach (['Consultant', 'CreditManager', 'FinancialDirector'] as $role) {
            $this->assertNotContains('/admin/tickets', $this->mapPaths(MidaSystemPrompt::platformMap(MidaEvalGrader::fakeUser($role))), $role);
        }
    }

    /**
     * LF-1488 — «onde está o meu contrato?»: o cartão «O Meu Contrato» (LF-1161)
     * segue ConsultantContractAccess, por pessoa. A Mida só encaminha a quem o tem.
     */
    public function test_my_contract_is_in_the_map_only_for_who_the_card_is_offered_to(): void
    {
        $mapFor = function (string $role, ?int $contractId): string {
            $user = MidaEvalGrader::fakeUser($role);
            $user->forceFill(['can_access_insurance' => true, 'academy_contract_id' => $contractId]);

            return MidaSystemPrompt::platformMap($user);
        };
        $has = fn (string $map) => in_array('/academia/contrato', $this->mapPaths($map), true);

        // Consultor convertido com o contrato assinado devolvido; e o promovido
        // depois (o cartão segue a flag, não o cargo).
        $this->assertTrue($has($mapFor('Consultant', 7)));
        $this->assertTrue($has($mapFor('Coordinator', 7)));
        $this->assertStringContainsString('O Meu Contrato', $mapFor('Consultant', 7));
        // Sem contrato (consultor que nunca foi formando) e o CEO: sem a linha.
        $this->assertFalse($has($mapFor('Consultant', null)));
        $this->assertFalse($has($mapFor('CEO', null)));
        $this->assertStringNotContainsString('O Meu Contrato', $mapFor('CEO', null));
        // LF-1592 — o formando abre a página (ConsultantContractAccess::allows) e
        // a página inicial dele desenha o cartão (TraineeResponsibilities.jsx):
        // a linha tem de estar no mapa.
        \Spatie\Permission\Models\Role::findOrCreate('Trainee', 'web');
        $trainee = \App\Models\User::factory()->create();
        $trainee->assignRole('Trainee');
        $this->assertTrue(\App\Support\ConsultantContractAccess::allows($trainee));
        $this->assertTrue($has(MidaSystemPrompt::platformMap($trainee)));
        $this->assertStringContainsString('O Meu Contrato', MidaSystemPrompt::platformMap($trainee));

        $this->assertContains('/academia/contrato', $this->getRoutes());
    }

    /**
     * LF-100965 — quem não é formando não tem progresso próprio: o mapa diz-lho,
     * para a Mida não apresentar o painel de acompanhamento dos formandos como
     * «o seu progresso». O formando (role:Trainee em /academia/meu-progresso)
     * não recebe a linha.
     */
    public function test_non_trainee_map_says_the_academy_tracking_cards_are_not_their_own_progress(): void
    {
        foreach (['CEO', 'FinancialDirector', 'NationalCoordinator', 'Consultant', 'CreditManager'] as $role) {
            $map = MidaSystemPrompt::platformMap(MidaEvalGrader::fakeUser($role));
            $this->assertStringContainsString('este perfil não é formando', $map, $role);
            $this->assertStringContainsString('nunca o de quem pergunta', $map, $role);
        }

        \Spatie\Permission\Models\Role::findOrCreate('Trainee', 'web');
        $trainee = \App\Models\User::factory()->create();
        $trainee->assignRole('Trainee');
        $this->assertStringNotContainsString('este perfil não é formando', MidaSystemPrompt::platformMap($trainee));
    }

    /**
     * LF-100973 — ronda 15: a Mida não conhecia o módulo de Imobiliário e
     * mandava a angariação para os processos de crédito.
     */
    public function test_the_real_estate_module_is_in_the_map_of_who_opens_it(): void
    {
        foreach ([...\App\Models\RealEstateProcess::allowedRoles()] as $role) {
            $map = $this->mapFor($role);
            $this->assertContains('/imobiliario/processos', $this->mapPaths($map), $role);
            $this->assertContains('/imobiliario/processos/criar', $this->mapPaths($map), $role);
            // t3z (#1316): «Reenviar pedido ao proprietário» é o do CONTRATO de
            // angariação; o RGPD reenvia-se em «Detalhes do Proprietário».
            $this->assertMatchesRegularExpression('/Detalhes do Proprietário» \(botão «Enviar RGPD»; «Reenviar pedido» se ainda não assinou; «Pedir novo consentimento»/u', $map, $role);
            $this->assertMatchesRegularExpression('/contrato de angariação \(depois do RGPD assinado: «Pedir ao proprietário» \/ «Reenviar pedido ao proprietário»/u', $map, $role);
            $this->assertStringContainsString('cartão CPCV', $map, $role);
            $this->assertStringContainsString('NÃO são os processos de crédito', $map, $role);
        }
        foreach (['Trainee', 'CreditManager', 'MarketingDirector'] as $role) {
            $user = MidaEvalGrader::fakeUser($role);
            $this->assertFalse(\App\Http\Controllers\RealEstateProcessController::canOpen($user), $role);
            $this->assertNotContains('/imobiliario/processos', $this->mapPaths($this->mapFor($role)), $role);
        }
        foreach (['CEO', 'Consultant', 'Trainee', 'CreditManager'] as $role) {
            $user = MidaEvalGrader::fakeUser($role);
            $this->assertSame(
                \App\Support\HousingManagementAccess::allows($user),
                in_array('/admin/imoveis', $this->mapPaths($this->mapFor($role)), true),
                $role,
            );
            $this->assertContains('/imobiliario', $this->mapPaths($this->mapFor($role)), $role);
        }
        foreach (['/imobiliario', '/imobiliario/processos', '/imobiliario/processos/criar', '/admin/imoveis'] as $path) {
            $this->assertContains($path, $this->getRoutes(), $path);
        }
    }

    /**
     * LF-1944 (Francisco, DEV 23/11): ao Agente Imobiliário sem a área de seguros a Mida oferecia os
     * simuladores de seguros (404 para ele; /simular só lhe mostra o crédito) e nomeava /processos,
     * que ele não abre. O mapa segue o que a plataforma oferece ao papel.
     */
    public function test_insurance_simulators_are_only_offered_with_the_insurance_area(): void
    {
        foreach (['RealEstateAgent', 'Consultant', 'CEO'] as $role) {
            $without = $this->mapFor($role, false);
            $this->assertStringNotContainsString('simuladores Vida Pleno', $without, $role);
            $this->assertNotContains('/simular', $this->mapPaths($without), $role);
            $this->assertNotContains('/simulacoes', $this->mapPaths($without), $role);

            $with = $this->mapFor($role, true);
            $this->assertStringContainsString('Seguros → /simular, /simulacoes (simuladores Vida Pleno', $with, $role);
        }
    }

    public function test_the_real_estate_line_names_processos_only_to_who_opens_it(): void
    {
        $agent = MidaEvalGrader::fakeUser('RealEstateAgent');
        $this->assertFalse(\App\Support\ProcessManagementAccess::allows($agent), 'premise: the agent has no /processos');
        $this->assertTrue(\App\Http\Controllers\RealEstateProcessController::canOpen($agent), 'premise: the agent opens /imobiliario/processos');
        foreach ([true, false] as $insurance) {
            $map = $this->mapFor('RealEstateAgent', $insurance);
            $this->assertNotContains('/processos', $this->mapPaths($map));
            $this->assertNotContains('/processos/detalhe/{numero}', $this->mapPaths($map));
            $this->assertStringContainsString('NÃO são os processos de crédito)', $map);
        }

        $both = array_values(array_filter([...\App\Models\RealEstateProcess::allowedRoles()],
            fn ($role) => \App\Support\ProcessManagementAccess::allows(MidaEvalGrader::fakeUser($role))));
        $this->assertNotEmpty($both, 'premise: some role opens both');
        foreach ($both as $role) {
            $this->assertStringContainsString('NÃO são os processos de crédito de /processos)', $this->mapFor($role), $role);
        }
    }

    /**
     * LF-100969 — ronda 14: «como ponho a Mida a gravar uma reunião do Teams»
     * dava «não encontrei no manual» à CEO. Os passos vão na linha das
     * reuniões, e só para quem as abre (MidaMeetingAccess).
     */
    public function test_the_meeting_steps_are_only_in_the_map_of_who_opens_meetings(): void
    {
        $this->assertTrue(\App\Support\MidaMeetingAccess::allows(MidaEvalGrader::fakeUser('CEO')));
        $ceo = $this->mapFor('CEO');
        $this->assertStringContainsString('Para a Mida gravar uma reunião', $ceo);
        $this->assertStringContainsString('colar o link https da reunião', $ceo);
        $this->assertStringContainsString('declaração do organizador', $ceo);
        foreach (['Consultant', 'CreditManager', 'FinancialDirector', 'Trainee'] as $role) {
            $this->assertFalse(\App\Support\MidaMeetingAccess::allows(MidaEvalGrader::fakeUser($role)), $role);
            $map = $this->mapFor($role);
            $this->assertStringNotContainsString('Para a Mida gravar uma reunião', $map, $role);
            $this->assertNotContains('/mida/reunioes', $this->mapPaths($map), $role);
        }
    }
}
