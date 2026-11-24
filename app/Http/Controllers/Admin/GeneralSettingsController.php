<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GeneralSetting;
use App\Models\Role;
use App\Support\MarketingStudioAccess;
use App\Services\Mida\Browser\MidaBrowser;
use App\Support\MidaDailyLimit;
use App\Support\MidaMeetingAccess;
use App\Support\MidaUploadLimit;
use App\Support\PdeadsRenewal;
use App\Support\ProcessEmailAccess;
use App\Support\VisibilityScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class GeneralSettingsController extends Controller
{
    /**
     * Check if user has CEO access
     */
    private function checkAccess(): void
    {
        $user = auth()->user();
        if (! $user || ! $user->hasRole(['CEO', 'SuperAdmin'])) {
            abort(403, 'Apenas o CEO tem acesso a esta página.');
        }
    }

    /**
     * Display general settings page
     */
    public function index()
    {
        $this->checkAccess();

        $rows = GeneralSetting::all()->keyBy('key');
        $settings = $rows->mapWithKeys(function ($setting) {
            return [$setting->key => [
                'value' => $this->castValue($setting->value, $setting->type),
                'type' => $setting->type,
                'description' => $setting->description,
            ]];
        });

        return Inertia::render('Admin/GeneralSettings', [
            'settings' => $settings,
            'vhEuriborVersion' => GeneralSetting::vhEuriborVersion($rows->get('vh_default_euribor')),
            // Catalogue for the Mida voice picker: value => label + the emotions it accepts.
            'midaVoices' => config('services.mida.speech.voices', []),
            // Cargos da plataforma para o seletor «Quem vê a Mida». Lidos da BD
            // (e não de uma lista fixa) para que um papel novo apareça aqui sem
            // mais um deploy.
            'roles' => Role::orderBy('display_name')->get(['name', 'display_name'])
                ->map(fn ($r) => ['name' => $r->name, 'label' => $r->display_name ?: $r->name])
                ->values(),
            // LF-100309 — «Âmbito de visibilidade por cargo»: os cargos que a
            // definição governa, os valores possíveis e o que está em vigor
            // (já com os valores por omissão por baixo).
            // LF-100454 — «Quem vê a caixa de email»: só os cargos que a regra
            // do email dos processos admite (ProcessEmailAccess::ROLES) e que
            // existem na BD, e a lista em vigor (já com o valor por omissão).
            'processEmailAccess' => [
                'roles' => Role::whereIn('name', ProcessEmailAccess::ROLES)
                    ->orderBy('display_name')->get(['name', 'display_name'])
                    ->map(fn ($r) => ['name' => $r->name, 'label' => $r->display_name ?: $r->name])
                    ->values(),
                'current' => ProcessEmailAccess::visibleRoles(),
            ],
            'midaMeetingsAccess' => [
                'current' => MidaMeetingAccess::roles(),
            ],
            // LF-1558 — Marketing → Estúdio: quem vê, quotas e teto de custo.
            'marketingStudio' => [
                'enabled' => MarketingStudioAccess::enabled(),
                'roles' => MarketingStudioAccess::roles(),
                'monthly_quota' => MarketingStudioAccess::baseQuota(),
                'role_quotas' => (object) MarketingStudioAccess::roleQuotas(),
                'monthly_budget_eur' => MarketingStudioAccess::monthlyBudgetEur(),
            ],
            // LF-100651 — limite diário de mensagens da Mida por pessoa (0 = sem limite).
            'midaDailyLimit' => [
                'current' => MidaDailyLimit::limit(),
                'default' => MidaDailyLimit::DEFAULT_LIMIT,
                'max' => MidaDailyLimit::MAX_LIMIT,
            ],
            // LF-1661 (D3) — ficheiros enviados à Mida por pessoa e por dia (0 = sem limite).
            'midaDailyUploadLimit' => [
                'current' => MidaUploadLimit::dailyLimit(),
                'default' => MidaUploadLimit::DEFAULT_DAILY_LIMIT,
                'max' => MidaUploadLimit::MAX_DAILY_LIMIT,
            ],
            // LF-1676 — sites públicos de seguradoras onde a Mida pode ir buscar os
            // documentos de um produto (lista em vigor, já com o valor por omissão).
            'midaBrowserSites' => [
                'current' => MidaBrowser::siteHosts(),
                'max' => MidaBrowser::MAX_SITES,
            ],
            'visibilityScope' => [
                'roles' => collect(VisibilityScope::ROLES)
                    ->map(fn ($label, $name) => ['name' => $name, 'label' => $label])
                    ->values(),
                'options' => collect(VisibilityScope::VALUES)
                    ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])
                    ->values(),
                'current' => VisibilityScope::settings(),
            ],
        ]);
    }

    /**
     * Update general settings
     */
    public function update(Request $request)
    {
        $this->checkAccess();

        $validated = $request->validate([
            'cc_upload_mandatory' => 'required|boolean',
            'cc_upload_mandatory_funding' => 'required|boolean',
            'vh_default_euribor' => GeneralSetting::VH_EURIBOR_RULE,
            'vh_euribor_version' => 'nullable|string|size:64',
            // LF-1145 — covers of the map's life-insurance quote.
            'life_quote_itp60' => 'required|boolean',
            'life_quote_doencas_graves' => 'required|boolean',
            'life_quote_update_capital' => 'required|boolean',
            'homepage_simulate_url_normal' => 'nullable|string|max:500',
            'homepage_simulate_url_god' => 'nullable|string|max:500',
            'credit_intermediation_civil_liability_policy_number' => 'nullable|string|max:255',
            'credit_intermediation_civil_liability_policy_valid_until' => 'nullable|string|max:255',
            'credit_intermediation_insurance_contracts_number' => 'nullable|string|max:255',
            'credit_intermediation_insurance_contracts_validity_period' => 'nullable|string|max:255',
            'mida_speech_voice' => 'nullable|string|max:120',
            'mida_speech_style' => 'nullable|string|max:60',
            'mida_speech_rate' => 'nullable|string|max:8',
            'mida_visible_roles' => 'nullable|array',
            'mida_visible_roles.*' => 'string|max:120',
            // LF-100454 — quem vê a caixa de email (lista de cargos).
            'process_email_access_roles' => 'nullable|array',
            'process_email_access_roles.*' => 'string|max:120',
            // LF-100512 — quem abre «Reuniões da Mida».
            'mida_meetings_access_roles' => 'nullable|array',
            'mida_meetings_access_roles.*' => 'string|max:120',
            // LF-1558 — Marketing → Estúdio.
            'marketing_studio_roles' => 'nullable|array',
            'marketing_studio_roles.*' => 'string|max:120',
            'marketing_studio_monthly_quota' => 'nullable|integer|min:0|max:10000',
            'marketing_studio_role_quotas' => 'nullable|array',
            'marketing_studio_role_quotas.*' => 'nullable|integer|min:0|max:10000',
            'marketing_studio_monthly_budget_eur' => 'nullable|numeric|min:0|max:100000',
            // LF-100651 — mensagens por pessoa e por dia; 0 = sem limite. Vazio é
            // recusado (não quer dizer «sem limite» por engano).
            'mida_daily_message_limit' => 'sometimes|required|integer|min:0|max:'.MidaDailyLimit::MAX_LIMIT,
            // LF-1661 (D3) — ficheiros por pessoa e por dia; 0 = sem limite.
            'mida_daily_upload_limit' => 'sometimes|required|integer|min:0|max:'.MidaUploadLimit::MAX_DAILY_LIMIT,
            // LF-1676 — um host por linha (validado a seguir, um a um).
            'mida_browser_sites' => 'nullable|string|max:4000',
            // LF-100309 — papel => propria_estrutura | rede_inteira.
            'visibility_scope' => 'nullable|array',
            'visibility_scope.*' => ['string', Rule::in(array_keys(VisibilityScope::VALUES))],
            // LF-1654 — curso PDEADS: validade (meses) e antecedência do aviso (dias).
            'pdeads_course_validity_months' => 'nullable|integer|min:1|max:' . PdeadsRenewal::MAX_VALIDITY_MONTHS,
            'pdeads_renewal_warning_days' => 'nullable|integer|min:1|max:' . PdeadsRenewal::MAX_WARNING_DAYS,
        ], [
            'pdeads_course_validity_months.*' => 'Indique a validade do curso PDEADS em meses (de 1 a ' . PdeadsRenewal::MAX_VALIDITY_MONTHS . ').',
            'pdeads_renewal_warning_days.*' => 'Indique a antecedência do aviso em dias (de 1 a ' . PdeadsRenewal::MAX_WARNING_DAYS . ').',
        ]);

        // LF-1676 — validado antes de qualquer escrita: um host inválido recusa o
        // formulário inteiro com a lista do que está mal.
        $browserSites = null;
        if ($request->exists('mida_browser_sites')) {
            $parsed = MidaBrowser::parseSites((string) ($validated['mida_browser_sites'] ?? ''));
            if ($parsed['invalid'] !== []) {
                throw ValidationException::withMessages([
                    'mida_browser_sites' => 'Endereços inválidos: '.implode(', ', $parsed['invalid']).'. Escreva só o nome do site, um por linha (ex.: www.realvidaseguros.pt), sem https://, caminho, porta nem *.',
                ]);
            }
            if (count($parsed['hosts']) > MidaBrowser::MAX_SITES) {
                throw ValidationException::withMessages([
                    'mida_browser_sites' => 'No máximo '.MidaBrowser::MAX_SITES.' sites.',
                ]);
            }
            $browserSites = $parsed['hosts'];
        }

        // Check before any other form writes: a cached form must not undo an
        // external approval or another editor's housing Euribor change.
        if (isset($validated['vh_default_euribor'])) {
            DB::transaction(function () use ($validated) {
                $row = GeneralSetting::where('key', 'vh_default_euribor')->lockForUpdate()->firstOrFail();
                $version = $validated['vh_euribor_version'] ?? null;
                if (! is_string($version) || ! hash_equals(GeneralSetting::vhEuriborVersion($row), $version)) {
                    throw ValidationException::withMessages([
                        'vh_default_euribor' => 'A Euribor de Vida Habitação foi alterada ou o formulário está desatualizado. Recarregue a página e reveja a alteração. Nada foi guardado.',
                    ]);
                }
                // LF-100579: a refused Euribor change is a message on the form, not a 500 that
                // loses every other field the person changed without saying why.
                if ($row->value !== (string) $validated['vh_default_euribor'] && ! GeneralSetting::vhEuriborWritable()) {
                    throw ValidationException::withMessages([
                        'vh_default_euribor' => 'A Euribor de Vida Habitação não pode ser alterada neste ambiente (a tabela de configurações não suporta a revisão). Reponha o valor anterior para guardar o resto. Nada foi guardado.',
                    ]);
                }
                GeneralSetting::setValue('vh_default_euribor', (string) $validated['vh_default_euribor']);
            });
        }

        // Âmbito de visibilidade por cargo: só os cargos que a definição
        // governa são gravados (uma chave inventada no pedido é ignorada), e o
        // que não vier no pedido mantém o valor em vigor — um formulário antigo
        // em cache não pode alargar nem restringir ninguém por omissão.
        if (is_array($validated['visibility_scope'] ?? null)) {
            $scopes = VisibilityScope::settings();
            foreach (array_keys(VisibilityScope::ROLES) as $role) {
                if (isset($validated['visibility_scope'][$role])) {
                    $scopes[$role] = $validated['visibility_scope'][$role];
                }
            }
            GeneralSetting::updateOrCreate(
                ['key' => VisibilityScope::SETTING_KEY],
                ['value' => json_encode($scopes), 'type' => 'json']
            );
        }

        // Mida's voice: only accept a voice from the catalogue, and only a style that voice knows.
        if (array_key_exists('mida_speech_voice', $validated)) {
            $voices = (array) config('services.mida.speech.voices', []);
            $voice = (string) ($validated['mida_speech_voice'] ?? '');
            if ($voice !== '' && isset($voices[$voice])) {
                GeneralSetting::setValue('mida_speech_voice', $voice);
                $style = (string) ($validated['mida_speech_style'] ?? '');
                $allowed = $voices[$voice]['styles'] ?? [];
                GeneralSetting::setValue('mida_speech_style', in_array($style, $allowed, true) ? $style : '');
            }
        }

        if (array_key_exists('mida_speech_rate', $validated)) {
            $rate = (string) ($validated['mida_speech_rate'] ?? '');
            // '' means "use the voice's own pace"; anything else must be a percentage Azure accepts.
            if ($rate === '' || preg_match('/^[+-]?\d{1,2}%$/', $rate)) {
                GeneralSetting::setValue('mida_speech_rate', $rate);
            }
        }
        // Quem vê a Mida: uma lista de cargos e mais nada. Lista vazia = ninguém,
        // e é gravada como tal — é assim que se desliga. Os cargos só são
        // gravados depois de validados contra a tabela de roles: um nome
        // inventado no pedido não pode criar um cargo fantasma que depois
        // ninguém percebe porque está na lista.
        // Gravado sem guarda de presença de propósito: uma lista vazia é uma
        // escolha ("ninguém"), e é a única forma de a desligar. Com um
        // array_key_exists() à frente, desmarcar o último cargo não gravava nada
        // — a chave desaparece do pedido quando o array vai vazio — e o ecrã
        // dizia "guardado" com a Mida na mesma à vista de toda a gente.
        // O endpoint valida campos obrigatórios, por isso qualquer chamada que
        // chegue aqui é uma submissão completa do formulário, não um patch.
        $known = Role::pluck('name')->all();
        $midaRoles = array_values(array_intersect((array) ($validated['mida_visible_roles'] ?? []), $known));
        GeneralSetting::setValue('mida_visible_roles', $midaRoles);

        // Quem vê a caixa de email (LF-100454): só cargos que existem E que a
        // regra do email admite (ProcessEmailAccess::ROLES) — um nome
        // inventado, ou um cargo fora da gestão de crédito, cai aqui sem erro.
        // Lista vazia = ninguém, e é gravada (o formulário envia JSON, por isso
        // `[]` chega como chave presente). Um pedido SEM a chave (um separador
        // aberto antes do deploy 11) não toca na lista: ao contrário da Mida,
        // aqui a ausência não pode esconder a caixa ao CEO sem ele saber.
        if ($request->exists('process_email_access_roles')) {
            $emailRoles = array_values(array_intersect(
                ProcessEmailAccess::ROLES,
                (array) ($validated['process_email_access_roles'] ?? []),
                $known,
            ));
            GeneralSetting::updateOrCreate(
                ['key' => ProcessEmailAccess::SETTING_KEY],
                ['value' => json_encode($emailRoles), 'type' => 'json']
            );
        }

        // LF-100512 — quem abre «Reuniões da Mida»: a mesma regra (cargos que
        // existem; lista vazia = ninguém). Só gravada quando o pedido a traz —
        // um formulário anterior a este campo não pode tirar o acesso ao CEO.
        // O JSON do Inertia manda `[]` quando se desmarca tudo, por isso a
        // lista vazia continua a chegar e a gravar-se.
        if ($request->exists('mida_meetings_access_roles')) {
            $meetingRoles = array_values(array_intersect((array) ($validated['mida_meetings_access_roles'] ?? []), $known));
            GeneralSetting::updateOrCreate(
                ['key' => \App\Support\MidaMeetingAccess::SETTING_KEY],
                ['value' => json_encode($meetingRoles), 'type' => 'json']
            );
        }

        // LF-1558 — Marketing → Estúdio. Cada chave só é gravada quando o pedido
        // a traz (um formulário anterior a esta secção não mexe em nada); os
        // cargos, como nas outras listas, só os que existem — lista vazia =
        // ninguém. Uma quota por cargo vazia (null) tira a exceção desse cargo.
        if ($request->exists('marketing_studio_roles')) {
            GeneralSetting::updateOrCreate(
                ['key' => MarketingStudioAccess::ROLES_KEY],
                ['value' => json_encode(array_values(array_intersect((array) ($validated['marketing_studio_roles'] ?? []), $known))), 'type' => 'json']
            );
        }
        if ($request->exists('marketing_studio_monthly_quota') && isset($validated['marketing_studio_monthly_quota'])) {
            GeneralSetting::updateOrCreate(
                ['key' => MarketingStudioAccess::QUOTA_KEY],
                ['value' => (string) (int) $validated['marketing_studio_monthly_quota'], 'type' => 'integer']
            );
        }
        if ($request->exists('marketing_studio_role_quotas')) {
            $roleQuotas = [];
            foreach ((array) ($validated['marketing_studio_role_quotas'] ?? []) as $role => $quota) {
                if (in_array($role, $known, true) && $quota !== null) {
                    $roleQuotas[$role] = (int) $quota;
                }
            }
            GeneralSetting::updateOrCreate(
                ['key' => MarketingStudioAccess::ROLE_QUOTAS_KEY],
                ['value' => json_encode((object) $roleQuotas), 'type' => 'json']
            );
        }
        if ($request->exists('marketing_studio_monthly_budget_eur') && isset($validated['marketing_studio_monthly_budget_eur'])) {
            GeneralSetting::updateOrCreate(
                ['key' => MarketingStudioAccess::BUDGET_KEY],
                ['value' => (string) round((float) $validated['marketing_studio_monthly_budget_eur'], 2), 'type' => 'string']
            );
        }
        // LF-100651 — só gravado quando o pedido o traz: um formulário aberto antes
        // deste campo não repõe nem tira o limite.
        if (array_key_exists('mida_daily_message_limit', $validated)) {
            GeneralSetting::updateOrCreate(
                ['key' => MidaDailyLimit::SETTING_KEY],
                ['value' => (string) (int) $validated['mida_daily_message_limit'], 'type' => 'integer']
            );
        }

        if (array_key_exists('mida_daily_upload_limit', $validated)) {
            GeneralSetting::updateOrCreate(
                ['key' => MidaUploadLimit::SETTING_KEY],
                ['value' => (string) (int) $validated['mida_daily_upload_limit'], 'type' => 'integer']
            );
        }

        // Só gravada quando o pedido a traz (um formulário anterior a este campo não
        // a apaga). Vazia = nenhum site: a ferramenta da Mida desaparece.
        if ($browserSites !== null) {
            GeneralSetting::updateOrCreate(
                ['key' => MidaBrowser::SITES_SETTING],
                ['value' => json_encode($browserSites), 'type' => 'json']
            );
        }

        GeneralSetting::setValue('cc_upload_mandatory', $validated['cc_upload_mandatory']);
        GeneralSetting::setValue('cc_upload_mandatory_funding', $validated['cc_upload_mandatory_funding']);

        foreach (['life_quote_itp60', 'life_quote_doencas_graves', 'life_quote_update_capital'] as $lifeKey) {
            GeneralSetting::setValue($lifeKey, (bool) $validated[$lifeKey]);
        }

        // LF-100246 — the Real Vida portal fallback on the Simuladores page. An
        // emptied field arrives as null (ConvertEmptyStringsToNull) and must be
        // saved, or the link could never be removed.
        if (array_key_exists('homepage_simulate_url_normal', $validated)) {
            GeneralSetting::setValue('homepage_simulate_url_normal', $validated['homepage_simulate_url_normal'] ?? '');
        }

        if (isset($validated['homepage_simulate_url_god'])) {
            GeneralSetting::setValue('homepage_simulate_url_god', $validated['homepage_simulate_url_god']);
        }

        foreach ([
            'credit_intermediation_civil_liability_policy_number',
            'credit_intermediation_civil_liability_policy_valid_until',
            'credit_intermediation_insurance_contracts_number',
            'credit_intermediation_insurance_contracts_validity_period',
        ] as $creditKey) {
            if (array_key_exists($creditKey, $validated)) {
                GeneralSetting::setValue($creditKey, (string) ($validated[$creditKey] ?? ''));
            }
        }

        // LF-1654 — só gravados quando o pedido os traz (um separador aberto
        // antes deste campo não os apaga); updateOrCreate porque a linha pode
        // ainda não existir numa base de dados antiga.
        foreach ([PdeadsRenewal::VALIDITY_SETTING, PdeadsRenewal::WARNING_SETTING] as $pdeadsKey) {
            if (isset($validated[$pdeadsKey])) {
                GeneralSetting::updateOrCreate(
                    ['key' => $pdeadsKey],
                    ['value' => (string) (int) $validated[$pdeadsKey], 'type' => 'integer']
                );
            }
        }

        return redirect()->back()->with('success', 'Configurações atualizadas com sucesso.');
    }

    /**
     * Cast value to its proper type
     */
    protected function castValue(?string $value, string $type)
    {
        if ($value === null) {
            return null;
        }

        switch ($type) {
            case 'boolean':
                return $value === 'true' || $value === '1';
            case 'integer':
                return (int) $value;
            case 'json':
                return json_decode($value, true);
            default:
                return $value;
        }
    }
}
