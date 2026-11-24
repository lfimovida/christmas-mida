<?php

namespace Tests\Feature;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Tests\TestCase;

/**
 * LF-100159 — a rede de segurança da superfície de escrita.
 *
 * O LF-100158 (escalada de privilégios no `POST /registar`) passou despercebido
 * porque o `create()` estava protegido, o `store()` não, e **nada na lista de
 * rotas dava esse sinal**: a autorização vivia toda dentro do controlador, onde
 * nem uma revisão de PR nem o CI a conseguem ver.
 *
 * Este teste torna essa repetição impossível em silêncio. Percorre TODAS as
 * rotas que escrevem (POST/PUT/PATCH/DELETE) atrás de `auth` e exige, para cada
 * uma, uma de três coisas:
 *
 *   1. middleware de autorização a sério — `role:`, `can:` ou um dos
 *      `*Access` da aplicação;
 *   2. uma declaração `authz:<guarda>` (App\Http\Middleware\AuthorizedInController)
 *      a dizer que a verificação depende do recurso e vive no controlador — e
 *      nesse caso o segundo teste confirma ESTATICAMENTE que o método
 *      encaminhado invoca mesmo essa guarda;
 *   3. uma entrada na lista de exceções abaixo, com justificação numa linha.
 *
 * Uma rota nova que escreve e não tenha nenhuma das três faz a suite falhar.
 *
 * Nota deliberada: `authz:` NÃO autoriza nada em runtime. O que este teste
 * garante é que a declaração corresponde ao código — um `store()` que perca a
 * guarda que o `create()` tem (a forma exata do LF-100158) fica vermelho.
 */
class WriteRouteAuthorizationTest extends TestCase
{
    private const WRITE_VERBS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * Rotas que escrevem e que ficam MESMO abertas a qualquer utilizador
     * autenticado. Uma linha de justificação por rota — esta lista é para ser
     * lida por uma pessoa, não para crescer sozinha.
     *
     * Chave: "MÉTODO uri" exatamente como aparece em `php artisan route:list`.
     */
    private const AUTHENTICATED_ONLY = [
        // --- a própria conta do utilizador ---
        'PATCH perfil' => 'O próprio perfil: ProfileController::update escreve apenas em $request->user().',
        'DELETE perfil' => 'Recusa sempre (LF-100432, decisão de 30/09): devolve «contacte a administração» e não escreve nada.',
        'PUT password' => 'A própria password: exige a password atual (regra current_password).',
        'POST confirmar-password' => 'Confirmação da password do próprio, revalidada contra o guard web.',
        'POST email/notificacao-verificacao' => 'Reenvio do email de verificação ao próprio; throttle:6,1 na rota.',
        'POST sair' => 'Terminar a própria sessão. Não há nada a autorizar.',

        // --- notificações do próprio ---
        'POST notificacoes/marcar-todas' => 'Só as notificações do próprio: $user->unreadNotifications.',
        'POST notificacoes/{id}/marcar-lida' => 'Só as notificações do próprio: $user->notifications()->findOrFail().',

        // --- ferramentas abertas a todos os perfis internos, por decisão de produto ---
        'POST analise-performance/pessoal/post' => 'Análise de performance PESSOAL: toda a escrita é chaveada por Auth::user(); não há alvo a autorizar.',
        'POST simulador-credito/simular' => 'LF-264: o simulador interno é para todos os perfis autenticados, como o manual. Sem captura de lead; throttle por utilizador.',
        'POST leads' => 'Criar uma lead é o trabalho normal de qualquer consultor(a). O único campo sensível — o responsável — é validado contra a estrutura de quem cria (validateAssignee).',
        'POST tickets' => 'LF-100391: qualquer utilizador abre um ticket para si próprio (user_id = o autenticado), sem alvo; throttle por utilizador.',
        'POST visitas-guiadas/{key}' => 'LF-1553: o progresso do próprio nas visitas guiadas (user_id = o autenticado); GuidedTours::record devolve 404 à visita que a função não recebe.',
        'POST web-api/mida/conversations' => 'Abrir uma conversa Mida para si próprio: user_id = Auth::id(), sem alvo externo.',
        'POST api/mock-mode/disable' => 'Desliga o modo simulado da PRÓPRIA sessão (Session::forget); não há alvo nem privilégio a ganhar.',

        // Simuladores internos de seguros. Mesma decisão de produto do
        // `simulador-credito/simular`: simular é o trabalho de quem tem acesso
        // à área de seguros (`insurance.access`), não há alvo nem registo de
        // outra pessoa — a resposta é o preço, e é gravada como simulação de
        // quem a pediu. Entraram nesta lista na revisão adversarial de 06/09,
        // quando `insurance.access` deixou de contar como camada de
        // autorização (é uma entitlement, não um "quem pode").
        'POST simular/vida-pleno' => 'Simulador interno; sem alvo, a simulação fica de quem a pede.',
        'POST simular/vida-habitacao' => 'Simulador interno; sem alvo, a simulação fica de quem a pede.',
        'POST simular/saude' => 'Simulador interno; sem alvo, a simulação fica de quem a pede.',
        'POST simular/acidentes-pessoais' => 'Simulador interno; sem alvo, a simulação fica de quem a pede.',

        // --- ferramentas DEV (404 em produção) ---
        // O simulador de pop-ups grava na sessão do próprio «por quem» e «em que
        // data» a homepage se desenha; o portão é SÓ o ambiente (abort_if
        // production no controlador e no HomepageController::devSim), sem cargo.
        // ATENÇÃO: «por quem» é um utilizador-alvo — fora de produção qualquer
        // autenticado vê os pop-ups (clientes) de outra pessoa. Anterior a este
        // PR; fica registado aqui tal como é, a fechar num cartão próprio.
        'POST dev/popups' => 'DEV-only (404 em produção), SEM cargo: permite ver a homepage de outro utilizador — por fechar.',
        'DELETE dev/popups' => 'DEV-only (404 em produção): limpa só a sessão do próprio.',

        // --- assistente de emissão de propostas ---
        // Os passos do assistente escrevem no RASCUNHO que o utilizador tem na
        // sessão. O âmbito é a própria sessão (EnsureProposalSessionExists +
        // CleanProposalSteps), não um registo de outra pessoa: não há id de
        // alvo no pedido. Emitir propostas é o trabalho de qualquer perfil
        // comercial, por isso não há cargo a exigir. Estão listados um a um de
        // propósito: um passo novo do assistente tem de ser acrescentado aqui
        // por decisão de alguém, não herdado por um wildcard.
        'POST proposta/sector-de-negocio-post' => 'Passo do assistente; escreve no rascunho da própria sessão.',
        'POST proposta/rascunhos' => 'LF-324: grava a sessão do assistente do próprio na sua conta (user_id = o autenticado); não há id de alvo, continuar um rascunho só atualiza um que é dele.',
        'POST proposta/upload-cc' => 'CC carregado para o rascunho em sessão (disco privado), ainda sem proposta.',
        'DELETE proposta/delete-cc' => 'Remove o CC do rascunho em sessão, ainda sem proposta.',
        'POST proposta/confirmar-cc-titular' => 'LF-1591: o consultor diz se o CC em sessão ainda é do titular cujos dados mudaram (mantém ou remove), ainda sem proposta.',
        'POST proposta/cc-primeiro/ler' => 'LF-1556: o CC do passo da pessoa no rascunho em sessão, ainda sem proposta; a leitura vai só na resposta.',
        'DELETE proposta/cc-primeiro' => 'LF-1556: remove o CC do passo da pessoa do rascunho em sessão, ainda sem proposta.',
        'POST proposta/upload-documento-importante' => 'Documento carregado para o rascunho em sessão.',
        'DELETE proposta/delete-documento-importante' => 'Remove um documento do rascunho em sessão.',
        'POST proposta/seguros/tipo-de-seguro-post' => 'Passo do assistente de seguros; rascunho em sessão.',
        'POST proposta/seguros/pergunta-tomador-post' => 'Passo do assistente de seguros; rascunho em sessão.',
        'POST proposta/seguros/tomador-post' => 'Passo do assistente de seguros; rascunho em sessão.',
        'POST proposta/seguros/primeira-pessoa-segura-post' => 'Passo do assistente de seguros; rascunho em sessão.',
        'POST proposta/seguros/segunda-pessoa-segura-post' => 'Passo do assistente de seguros; rascunho em sessão.',
        'POST proposta/seguros/terceira-pessoa-segura' => 'Passo do assistente de seguros; rascunho em sessão.',
        'POST proposta/seguros/quarta-pessoa-segura-post' => 'Passo do assistente de seguros; rascunho em sessão.',
        'POST proposta/seguros/seguro-de-vida-pleno-step-1-post' => 'Passo do assistente de seguros; rascunho em sessão.',
        'POST proposta/seguros/seguro-de-vida-habitacao-step-1-post' => 'Passo do assistente de seguros; rascunho em sessão.',
        'POST proposta/seguros/seguro-de-saude-e-hospitalizacao-step-1-post' => 'Passo do assistente de seguros; rascunho em sessão.',
        'POST proposta/seguros/seguro-de-saude-e-hospitalizacao-step-2-post' => 'Passo do assistente de seguros; rascunho em sessão.',
        'POST proposta/seguros/seguro-de-acidentes-pessoais-step-1-post' => 'Passo do assistente de seguros; rascunho em sessão.',
        'POST proposta/seguros/submeter' => 'Submete o rascunho da própria sessão como proposta.',
        'POST proposta/seguros/tomador-2' => 'LF-1694: passo 2 do assistente de seguros 2.0 (pergunta + tomador); escreve as chaves clássicas no rascunho da própria sessão, sem id de alvo.',
        'POST proposta/financiamentos/primeiro-titular-post' => 'Passo do assistente de financiamentos; rascunho em sessão.',
        'POST proposta/financiamentos/segundo-titular-post' => 'Passo do assistente de financiamentos; rascunho em sessão.',
        'POST proposta/financiamentos/dados-financiamento-post' => 'Passo do assistente de financiamentos; rascunho em sessão.',
        'POST proposta/financiamentos/emitir-post' => 'Emite o rascunho da própria sessão como processo de crédito.',
    ];

    public function test_every_write_route_behind_auth_declares_its_authorization(): void
    {
        $offenders = [];

        foreach ($this->authenticatedWriteRoutes() as $key => $route) {
            if ($this->authorizationMiddleware($route) !== []) {
                continue;
            }

            if (array_key_exists($key, self::AUTHENTICATED_ONLY)) {
                continue;
            }

            $offenders[] = $key . '  ->  ' . ($route->getActionName() ?: 'Closure');
        }

        $this->assertSame([], $offenders, implode("\n", array_merge(
            ['Estas rotas ESCREVEM e estão apenas atrás de `auth`, sem autorização declarada:', ''],
            $offenders,
            [
                '',
                'Escolhe uma das três, e não a quarta ("está no controlador, confia"):',
                '  1. cargo fixo   -> ->middleware(\'role:CEO|...\') na rota, mantendo a verificação no controlador;',
                '  2. depende do recurso -> ->middleware(\'authz:<guarda>\'), com <guarda> a ser mesmo invocada no método;',
                '  3. aberta a qualquer autenticado -> entrada em WriteRouteAuthorizationTest::AUTHENTICATED_ONLY com justificação.',
            ]
        )));
    }

    public function test_every_authz_declaration_is_backed_by_a_guard_in_the_controller_method(): void
    {
        $broken = [];

        foreach ($this->allRoutes() as $key => $route) {
            foreach ($this->declaredGuards($route) as $guard) {
                $body = $this->methodBody($route);

                if ($body === null) {
                    $broken[] = "{$key}: authz:{$guard} numa rota sem método de controlador legível.";
                    continue;
                }

                // `{$guard}(` e não `{$guard}`: a declaração tem de corresponder
                // a uma CHAMADA. Uma menção solta — um `use`, um nome de
                // variável — não é autorização nenhuma. (Os comentários já
                // saíram em methodBody(); ver lá o porquê.)
                if (!str_contains($body, $guard . '(')) {
                    $broken[] = "{$key}: a rota declara authz:{$guard} mas {$route->getActionName()} não invoca essa guarda.";
                }
            }
        }

        $this->assertSame([], $broken, implode("\n", array_merge(
            ['Declarações `authz:` que já não correspondem ao código:', ''],
            $broken,
            [
                '',
                'Ou a guarda foi renomeada/removida do método — e então a rota ficou sem autorização —',
                'ou a declaração na rota está desatualizada. As duas coisas precisam de decisão humana.',
            ]
        )));
    }

    public function test_the_exception_list_has_no_stale_entries(): void
    {
        $live = array_keys($this->authenticatedWriteRoutes());
        $stale = array_values(array_diff(array_keys(self::AUTHENTICATED_ONLY), $live));

        $this->assertSame([], $stale, implode("\n", array_merge(
            ['Exceções que já não correspondem a nenhuma rota que escreve atrás de `auth`:', ''],
            $stale,
            ['', 'Apaga-as. Uma lista de exceções com entradas mortas deixa de ser lida.']
        )));

        foreach (self::AUTHENTICATED_ONLY as $key => $justification) {
            $this->assertNotSame('', trim($justification), "A exceção {$key} não traz justificação.");
        }

        // Uma exceção para uma rota que entretanto GANHOU autorização é
        // ruído: fica a dizer "esta está aberta a toda a gente" sobre uma rota
        // que já não está. Também tem de sair.
        $redundant = [];
        foreach ($this->authenticatedWriteRoutes() as $key => $route) {
            if (array_key_exists($key, self::AUTHENTICATED_ONLY) && $this->authorizationMiddleware($route) !== []) {
                $redundant[] = $key;
            }
        }

        $this->assertSame([], $redundant, implode("\n", array_merge(
            ['Exceções desnecessárias — estas rotas já declaram autorização:', ''],
            $redundant,
            ['', 'Apaga a entrada; a rota já está coberta pelo middleware.']
        )));
    }

    // ------------------------------------------------------------------

    /** @return array<string, RoutingRoute> */
    private function allRoutes(): array
    {
        $out = [];

        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $verb) {
                if ($verb === 'HEAD') {
                    continue;
                }
                $out[$verb . ' ' . $route->uri()] = $route;
            }
        }

        return $out;
    }

    /** @return array<string, RoutingRoute> */
    private function authenticatedWriteRoutes(): array
    {
        $out = [];

        foreach ($this->allRoutes() as $key => $route) {
            [$verb] = explode(' ', $key, 2);

            if (!in_array($verb, self::WRITE_VERBS, true)) {
                continue;
            }

            if (!$this->requiresAuthentication($route)) {
                continue;
            }

            $out[$key] = $route;
        }

        return $out;
    }

    private function requiresAuthentication(RoutingRoute $route): bool
    {
        foreach ($this->middleware($route) as $middleware) {
            if ($middleware === 'auth' || str_starts_with($middleware, 'auth:')) {
                return true;
            }
            if (str_starts_with($middleware, \Illuminate\Auth\Middleware\Authenticate::class)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function middleware(RoutingRoute $route): array
    {
        return array_values(array_filter(
            $route->gatherMiddleware(),
            fn ($m) => is_string($m)
        ));
    }

    /**
     * Camadas que decidem QUEM pode. Não conta `web`, `verified`, `throttle`,
     * `proposal` (sessão do assistente) nem nada que só prepare o pedido.
     *
     * @return list<string>
     */
    private function authorizationMiddleware(RoutingRoute $route): array
    {
        return array_values(array_filter($this->middleware($route), function (string $m): bool {
            if (str_starts_with($m, 'role:') || str_starts_with($m, 'can:') || str_starts_with($m, 'authz:')) {
                return true;
            }
            // `staff.access` (StaffManagementAccess) decide por CARGO.
            //
            // `insurance.access` (CanAccessInsurance) NÃO: decide pela flag por
            // utilizador `can_access_insurance`, que diz se a pessoa vê a área
            // de seguros — a mesma resposta para toda a gente lá dentro. É uma
            // ENTITLEMENT, como o `verified`, não um "quem pode fazer isto a
            // este registo". Enquanto contava como camada, exemptava 15 rotas
            // de escrita do exercício todo, incluindo `DELETE apolices/{id}`
            // (só CEO) e `DELETE proposta/revisao/proposta/seguros/{id}` (idem)
            // — exatamente as que o cartão existe para tornar visíveis.
            // (Revisão adversarial 06/09.)
            if ($m === 'staff.access') {
                return true;
            }
            if (str_starts_with($m, \App\Http\Middleware\AuthorizedInController::class)) {
                return true;
            }
            if (str_starts_with($m, \App\Http\Middleware\RoleMiddleware::class)) {
                return true;
            }
            // Os middlewares dedicados da aplicação: *ManagementAccess,
            // CanAccessInsurance, EmailSettingsAccess, …
            $class = strtok($m, ':');

            if ($class === \App\Http\Middleware\CanAccessInsurance::class) {
                return false;
            }

            return str_starts_with((string) $class, 'App\\Http\\Middleware\\')
                && str_contains(class_basename((string) $class), 'Access');
        }));
    }

    /** @return list<string> nomes das guardas declaradas com `authz:` */
    private function declaredGuards(RoutingRoute $route): array
    {
        $guards = [];

        foreach ($this->middleware($route) as $m) {
            $prefixes = ['authz:', \App\Http\Middleware\AuthorizedInController::class . ':'];

            foreach ($prefixes as $prefix) {
                if (str_starts_with($m, $prefix)) {
                    foreach (explode(',', substr($m, strlen($prefix))) as $guard) {
                        $guard = trim($guard);
                        if ($guard !== '') {
                            $guards[] = $guard;
                        }
                    }
                }
            }
        }

        return $guards;
    }

    /**
     * O código-fonte do método do controlador encaminhado, SEM comentários, ou
     * null.
     *
     * Os comentários saem de propósito (revisão adversarial 06/09). Sem isto, o
     * modo de falha mais provável do mecanismo passava despercebido: comentar
     * a guarda e deixar a linha lá — `// TODO: repor assertBankManagerProcessScope($proposal)`
     * — mantinha a declaração satisfeita por um texto que não corre. Uma
     * marca que uma linha comentada satisfaz é decoração; esta não pode ser.
     */
    private function methodBody(RoutingRoute $route): ?string
    {
        $uses = $route->getAction('uses');

        if (!is_string($uses) || !str_contains($uses, '@')) {
            return null;
        }

        [$class, $method] = explode('@', $uses, 2);

        if (!class_exists($class) || !method_exists($class, $method)) {
            return null;
        }

        $reflection = new ReflectionMethod($class, $method);
        $file = $reflection->getFileName();

        if ($file === false || !is_readable($file)) {
            return null;
        }

        $lines = file($file);
        $start = $reflection->getStartLine() - 1;
        $length = $reflection->getEndLine() - $start;

        return $this->withoutComments(implode('', array_slice($lines, $start, $length)));
    }

    /** Remove comentários (`//`, `/* *\/`, docblocks) de um excerto de PHP. */
    private function withoutComments(string $source): string
    {
        $out = '';

        foreach (token_get_all('<?php ' . $source) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $out .= $token[1];

                continue;
            }

            $out .= $token;
        }

        return $out;
    }
}
