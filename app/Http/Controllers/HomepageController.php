<?php

namespace App\Http\Controllers;

use App\Models\GeneralSetting;
use App\Services\Reminders\BirthdayReminderService;
use App\Services\Reminders\AtRiskPolicyService;
use App\Services\Reminders\ClientContactResolver;
use App\Services\Home\CeoHomeData;
use App\Support\Features;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;


class HomepageController extends Controller
{
    public function __invoke()
    {
        // Simulação DEV dos pop-ups: quem os vê e em que data. Null em produção.
        $sim = $this->devSim();

        // LF-100326/LF-100349 — um colaborador arquivado (Inactive) com a
        // sessão ainda aberta já não chega aqui: o middleware EnsureUserIsActive
        // (grupo web) desliga-o antes, com a mesma frase do login.

        $user_role = self::homepageRole((string) Auth::user()->roles->first()?->name);

        // LF-1687 — Plataforma 2.0, C1: a página inicial 2.0 do CEO (e do
        // SuperAdmin, que usa a página do CEO), só com as duas flags ligadas:
        // a dela e a da banda 2.0, que é quem dá o «Bom dia» (decisão Q3 a).
        // O payload nasce SÓ neste ramo: nenhum outro papel o recebe.
        if ($user_role === self::V2_HOME_ROLE && Features::homeV2Ceo() && Features::platformV2Shell()) {
            return Inertia::render('Home2/Ceo', [
                'userRole' => $user_role,
                'ceoHome' => app(CeoHomeData::class)->for(Auth::user()),
            ]);
        }

        // Get homepage welcome section settings
        $homepageWelcomeSection = [
            'tags' => GeneralSetting::getValue('homepage_welcome_tags', ''),
            'title' => GeneralSetting::getValue('homepage_welcome_title', ''),
            'description' => GeneralSetting::getValue('homepage_welcome_description', ''),
            'image' => GeneralSetting::getValue('homepage_welcome_image', ''),
        ];
        
        // Get homepage news section settings
        $homepageNewsSection = [
            'tags' => GeneralSetting::getValue('homepage_news_tags', ''),
            'title' => GeneralSetting::getValue('homepage_news_title', ''),
            'description' => GeneralSetting::getValue('homepage_news_description', ''),
            'buttonText' => GeneralSetting::getValue('homepage_news_button_text', ''),
            'buttonPdf' => GeneralSetting::getValue('homepage_news_button_pdf', ''),
            'image' => GeneralSetting::getValue('homepage_news_image', ''),
        ];
        
        return Inertia::render('Homepage/' . self::pageFor($user_role), [
            'userRole' => $user_role,
            'homepageWelcomeSection' => $homepageWelcomeSection,
            'homepageNewsSection' => $homepageNewsSection,
            // Pop-ups de prioridade alta — clientes do utilizador que fazem anos
            // HOJE (para o pop-up de aniversário na homepage).
            'birthdaysToday' => $this->birthdaysToday($sim),
            // Pop-ups de prioridade alta — apólices do utilizador em risco de
            // cancelamento por atraso de pagamento (com o nível de gravidade).
            'atRiskPolicies' => $this->atRiskPolicies($sim),
            // Simulador DEV dos pop-ups (nunca em produção) — ver devSimProps().
            'devPopupSim' => $this->devSimProps($sim),
        ]);
    }

    /** LF-1687 — o homepageRole() cuja página inicial 2.0 já existe (Home2/Ceo). */
    public const V2_HOME_ROLE = 'CEO';

    /** A mesma frase que LoginRequest::authenticate() mostra a quem tem Inactive. */
    public const INACTIVE_MESSAGE = \App\Http\Middleware\EnsureUserIsActive::MESSAGE;

    /** Página usada quando o papel não tem Homepage/<Papel>.jsx. */
    public const FALLBACK_PAGE = 'Default';

    /** The role whose homepage (and cards) this user actually sees. */
    public static function homepageRole(string $role): string
    {
        return str_replace(' ', '', $role === 'SuperAdmin' ? 'CEO' : $role);
    }

    /**
     * LF-100326 — a página inicial é Homepage/<Papel>.jsx. Um papel sem esse
     * ficheiro (ou um utilizador sem papel) fazia o Vite manifest rebentar:
     * 500. Agora recebe a página por omissão, sem cartões. Não é o caminho
     * normal: todos os papéis do RolesSeeder têm página, e o
     * HomepagePerRoleTest pára quando um deixa de ter.
     */
    public static function pageFor(string $role): string
    {
        if ($role !== ''
            && preg_match('/^[A-Za-z0-9]+$/', $role)
            && file_exists(resource_path("js/Pages/Homepage/{$role}.jsx"))) {
            return $role;
        }

        return self::FALLBACK_PAGE;
    }

    /**
     * Perfis que veem o pop-up de aniversário — apenas os que têm carteira de
     * clientes própria (o consultor que trata do cliente). Perfis de
     * gestão/administração (CEO, coordenadores, diretores nacionais, etc.) já
     * consultam os aniversários nas suas listas, por isso não recebem o pop-up.
     */
    private const BIRTHDAY_POPUP_ROLES = ['Consultant', 'TeamDirector', 'JuniorDistrictDirector'];

    /**
     * Clientes do utilizador autenticado cujo aniversário é hoje.
     * Reutiliza o BirthdayReminderService (mesma resolução de datas dos lembretes).
     */
    private function birthdaysToday(?array $sim = null): array
    {
        try {
            $role = Auth::user()?->roles->first()?->name;
            // Com simulação DEV ativa o portão de perfil não se aplica: é
            // exatamente o que impede um CEO de ver o pop-up com a sua conta.
            if (!$sim && !in_array($role, self::BIRTHDAY_POPUP_ROLES, true)) {
                return []; // perfis de gestão não veem o pop-up
            }

            $uid = (int) ($sim['viewer_user_id'] ?? Auth::id());
            $from = !empty($sim['date']) ? Carbon::parse($sim['date'])->startOfDay() : null;

            $service = app(BirthdayReminderService::class);
            $today = ($from ?? Carbon::now($service->tz()))->copy()->startOfDay()->format('Y-m-d');
            // LF-1410: o pop-up só tem os aniversários DE HOJE, mais os que caem
            // num dia não útil (fim de semana/feriado) e que a regra dos lembretes
            // antecipa para o último dia útil (observed_date) — por isso à sexta
            // inclui sábado e domingo. A lista de Aniversários mantém os 15 dias.
            // A janela de 7 dias chega para o fim de semana mais um feriado.
            $birthdays = $service
                ->upcoming(7, $from)
                ->filter(fn ($c) => (int) ($c['owner_user_id'] ?? 0) === $uid
                    && (($c['next_birthday'] ?? null) === $today || ($c['observed_date'] ?? null) === $today))
                ->values();

            // Same resolution as the at-risk pop-ups (LF-100239): the policy's
            // own proposal before the NIF, name and phone from one record, and
            // the fuller of that name and Real Vida's. The birthday itself was
            // found NIF-first, so the resolved record is only used when it is
            // the person born that day; otherwise the service's own record.
            $contacts = ClientContactResolver::for(
                $birthdays->pluck('nif'),
                $birthdays->map(fn ($c) => $c['policies'][0]['id'] ?? null),
            );

            return $birthdays
                ->map(function ($c) use ($contacts, $service, $today) {
                    $contact = $contacts->contact($c['nif'] ?? null, $c['policies'][0]['id'] ?? null, $c['holder_name'] ?? null);

                    if ($service->parseBirthDate($contact['birth_date'])?->format('Y-m-d') !== ($c['birth_date'] ?? null)) {
                        $contact = [
                            'name'  => ClientContactResolver::fullerName($c['name'] ?? null, $c['holder_name'] ?? null),
                            'phone' => $c['client_phone'] ?? null,
                        ];
                    }

                    return [
                        // null = faz anos hoje; senão o dia (ex.: «sábado») em que faz.
                        'occasion' => ($c['next_birthday'] ?? null) === $today ? null
                            : Carbon::parse($c['next_birthday'])->locale('pt_PT')->translatedFormat('l'),
                        'name'   => $contact['name'] ?? $c['name'] ?? 'Cliente',
                        'phone'  => $contact['phone'],
                        'number' => $c['policies'][0]['number'] ?? null,
                        // «Acede ao processo» opens this policy directly (LF-100240).
                        'process_url' => self::processUrl($c['policies'][0]['id'] ?? null, $c['policies'][0]['number'] ?? null),
                    ];
                })
                ->all();
        } catch (\Throwable $e) {
            return [];
        }

    }

    /**
     * Perfis que veem os pop-ups de apólice em risco — apenas os que têm carteira
     * própria (o consultor que trata do cliente). Gestão consulta nas listas.
     */
    private const AT_RISK_POPUP_ROLES = ['Consultant', 'TeamDirector', 'JuniorDistrictDirector'];

    /**
     * Apólices do utilizador autenticado em risco de cancelamento, com o nível de
     * gravidade (1..5) que decide o pop-up mostrado:
     *   1 = atraso inicial (< 11 dias)
     *   2 = atraso ≥ 11 dias
     *   3 = atraso ≥ 21 dias
     *   4 = em processo de anulação (2º mês)
     *   5 = apólice cancelada
     */
    private function atRiskPolicies(?array $sim = null): array
    {
        $role = Auth::user()?->roles->first()?->name;
        // Idem: a simulação DEV substitui o portão de perfil e o utilizador.
        if (!$sim && !in_array($role, self::AT_RISK_POPUP_ROLES, true)) {
            return [];
        }

        try {
            $svc = app(AtRiskPolicyService::class);
            $uid = (int) ($sim['viewer_user_id'] ?? Auth::id());
            $byPolicy = [];

            // Percorre do pior estado para o menos grave — a primeira ocorrência
            // de cada apólice fixa o seu nível (não é rebaixada por um recibo menos grave).
            foreach (['cancelled' => 5, 'pending_cancellation' => 4, 'overdue' => null] as $report => $fixedLevel) {
                foreach ($svc->list([$uid], $report) as $row) {
                    $num = $row['policy_number'] ?? null;
                    if ($num === null || isset($byPolicy[$num])) {
                        continue;
                    }
                    $days = (int) ($row['days_overdue'] ?? 0);
                    $level = $fixedLevel ?? ($days >= 21 ? 3 : ($days >= 11 ? 2 : 1));
                    $byPolicy[$num] = [
                        'number' => $num,
                        'name'   => $row['client_name'] ?? 'Cliente',
                        // Real Vida sends no phone; this one comes from the
                        // client's record on the platform, when there is one.
                        'phone'  => $row['client_phone'] ?? null,
                        'days'   => $days,
                        'amount' => $row['amount'] ?? null,
                        'level'  => $level,
                        // Referência MB para o cliente regularizar (LF-100229).
                        'entity'    => $row['entity_mb'] ?? null,
                        'reference' => $row['reference_mb'] ?? null,
                        // «Acede ao processo» opens this policy, not the whole list (LF-100240).
                        'process_url' => self::processUrl($row['policy_id'] ?? null, $num),
                    ];
                }
            }

            return array_values($byPolicy);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Where a pop-up's «Acede ao processo» lands (LF-100240): the policy's own
     * page when the platform knows the policy; otherwise — a policy only Real
     * Vida reports — "Apólices em Risco" already searched for that number, so
     * the consultant still lands on that one client and never on the full list.
     */
    private static function processUrl(int|string|null $policyId, int|string|null $number): ?string
    {
        if ((int) $policyId > 0) {
            // LF-100389 (tabs): «Recibos», with the MB references (Resumo when there are none).
            return route('proposal.review-policy', ['id' => (int) $policyId, 'tab' => 'recibos']);
        }

        $number = trim((string) $number);

        return $number !== '' ? route('reminders.at-risk', ['search' => $number]) : null;
    }

    /**
     * Simulação DEV guardada na sessão, ou null. Nunca ativa em produção, mesmo
     * que a sessão traga a chave: o portão está aqui e não só na rota.
     *
     * A data só afeta os aniversários; as apólices em risco vêm do snapshot da
     * Real Vida (o nível sai do relatório e dos dias de atraso gravados), por
     * isso nenhuma data as faz aparecer — muda-se de consultor.
     */
    private function devSim(): ?array
    {
        // LF-101038 — the same gate as the routes: a session key planted before
        // a role change (or by any other means) never impersonates anyone.
        if (! \App\Http\Controllers\DevPopupSimulatorController::allows(auth()->user())) {
            return null;
        }

        $sim = session(\App\Http\Controllers\DevPopupSimulatorController::SESSION_KEY);
        if (!is_array($sim)) {
            return null;
        }

        // Uma simulação sem nada escolhido é o mesmo que não haver simulação,
        // exceto no portão de perfil — que é metade do que se quer testar.
        return [
            'viewer_user_id' => isset($sim['viewer_user_id']) ? (int) $sim['viewer_user_id'] : null,
            'date'           => $sim['date'] ?? null,
        ];
    }

    /** Props do cartão DEV: existe fora de produção, ativo só quando simulado. */
    private function devSimProps(?array $sim): array
    {
        if (! \App\Http\Controllers\DevPopupSimulatorController::allows(auth()->user())) {
            return ['enabled' => false];
        }

        $viewerId = $sim['viewer_user_id'] ?? null;

        return [
            'enabled'        => true,
            'active'         => $sim !== null,
            'viewer_user_id' => $viewerId,
            'viewer_name'    => $viewerId ? (\App\Models\User::find($viewerId)?->name) : null,
            'date'           => $sim['date'] ?? null,
        ];
    }
}
