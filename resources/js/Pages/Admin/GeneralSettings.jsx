import { Head, useForm } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import CheckboxInput from "@/Components/CheckboxInput";
import NumberInput from "@/Components/NumberInput";
import TextInput from "@/Components/TextInput";
import { handleToast } from "@/Components/toast";

import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import { announceSpeechSettingsChanged } from "@/Components/Mida/speechToken";

export default function GeneralSettings({ auth, settings, vhEuriborVersion = null, midaVoices = {}, roles = [], visibilityScope = null, processEmailAccess = null, midaMeetingsAccess = null, marketingStudio = null, midaDailyLimit = null, midaBrowserSites = null }) {

    const { data, setData, post, processing, errors } = useForm({
        cc_upload_mandatory: settings?.cc_upload_mandatory?.value ?? true,
        cc_upload_mandatory_funding: settings?.cc_upload_mandatory_funding?.value ?? false,
        vh_default_euribor: settings?.vh_default_euribor?.value ?? '2.217',
        vh_euribor_version: vhEuriborVersion,
        // LF-1145 — coberturas do seguro de vida cotado pelo Mapa de Simulações.
        life_quote_itp60: settings?.life_quote_itp60?.value ?? true,
        life_quote_doencas_graves: settings?.life_quote_doencas_graves?.value ?? true,
        life_quote_update_capital: settings?.life_quote_update_capital?.value ?? true,
        homepage_simulate_url_normal: settings?.homepage_simulate_url_normal?.value ?? 'simulate',
        homepage_simulate_url_god: settings?.homepage_simulate_url_god?.value ?? 'simulate',
        credit_intermediation_civil_liability_policy_number: settings?.credit_intermediation_civil_liability_policy_number?.value ?? '',
        credit_intermediation_civil_liability_policy_valid_until: settings?.credit_intermediation_civil_liability_policy_valid_until?.value ?? '',
        credit_intermediation_insurance_contracts_number: settings?.credit_intermediation_insurance_contracts_number?.value ?? '',
        credit_intermediation_insurance_contracts_validity_period: settings?.credit_intermediation_insurance_contracts_validity_period?.value ?? '',
        // LF-1654 — curso PDEADS: validade em meses e antecedência do aviso em dias.
        pdeads_course_validity_months: settings?.pdeads_course_validity_months?.value ?? 12,
        pdeads_renewal_warning_days: settings?.pdeads_renewal_warning_days?.value ?? 60,
        mida_speech_voice: settings?.mida_speech_voice?.value ?? 'ava',
        mida_speech_style: settings?.mida_speech_style?.value ?? '',
        mida_speech_rate: settings?.mida_speech_rate?.value ?? '',
        // Quem vê a Mida: só a lista de cargos. Vazia = ninguém. O default do
        // lado do servidor (MidaAccess::DEFAULT_ROLES) é CEO + SuperAdmin +
        // Diretor(a) de Marketing, para que uma instalação nova não a mostre a
        // toda a gente.
        mida_visible_roles: Array.isArray(settings?.mida_visible_roles?.value)
            ? settings.mida_visible_roles.value
            : ['CEO', 'SuperAdmin', 'MarketingDirector'],
        // LF-100512 — quem abre «Reuniões da Mida». Vazia = ninguém; o default
        // do servidor (MidaMeetingAccess::DEFAULT_ROLES) são CEO e SuperAdmin.
        mida_meetings_access_roles: Array.isArray(midaMeetingsAccess?.current)
            ? midaMeetingsAccess.current
            : (Array.isArray(settings?.mida_meetings_access_roles?.value) ? settings.mida_meetings_access_roles.value : ['CEO', 'SuperAdmin']),
        // LF-1558 — Marketing → Estúdio: quem vê, quotas e teto de custo. O
        // servidor manda o que está em vigor, já com os valores por omissão.
        marketing_studio_roles: Array.isArray(marketingStudio?.roles) ? marketingStudio.roles : ['CEO', 'SuperAdmin', 'MarketingDirector'],
        marketing_studio_monthly_quota: marketingStudio?.monthly_quota ?? 40,
        marketing_studio_role_quotas: { ...(marketingStudio?.role_quotas ?? {}) },
        marketing_studio_monthly_budget_eur: marketingStudio?.monthly_budget_eur ?? 50,
        // LF-100309 — âmbito de visibilidade por cargo (papel => valor). O
        // servidor manda o que está em vigor, já com os valores por omissão.
        visibility_scope: { ...(visibilityScope?.current ?? {}) },
        // LF-100454 — quem vê a caixa de email. O servidor manda a lista em
        // vigor (por omissão só o CEO).
        process_email_access_roles: Array.isArray(processEmailAccess?.current)
            ? processEmailAccess.current
            : ['CEO'],
        // LF-100651 — mensagens à Mida por pessoa e por dia (0 = sem limite).
        // Só vai no pedido quando o servidor mandou o valor em vigor.
        ...(midaDailyLimit ? { mida_daily_message_limit: String(midaDailyLimit.current ?? midaDailyLimit.default ?? '') } : {}),
        // LF-1676 — sites públicos de seguradoras para a Mida (um por linha). Só vai
        // no pedido quando o servidor mandou a lista em vigor.
        ...(midaBrowserSites ? { mida_browser_sites: (midaBrowserSites.current ?? []).join("\n") } : {}),
    });

    // Emotions are per-voice: most voices accept none, so the picker only appears when the
    // chosen voice actually supports them (and the stored style is cleared when it cannot).
    const voiceStyles = midaVoices?.[data.mida_speech_voice]?.styles ?? [];

    const toggleMidaRole = (name) => {
        setData((prev) => ({
            ...prev,
            mida_visible_roles: prev.mida_visible_roles.includes(name)
                ? prev.mida_visible_roles.filter((r) => r !== name)
                : [...prev.mida_visible_roles, name],
        }));
    };

    const toggleProcessEmailRole = (name) => {
        setData((prev) => ({
            ...prev,
            process_email_access_roles: prev.process_email_access_roles.includes(name)
                ? prev.process_email_access_roles.filter((r) => r !== name)
                : [...prev.process_email_access_roles, name],
        }));
    };

    const toggleMeetingRole = (name) => {
        setData((prev) => ({
            ...prev,
            mida_meetings_access_roles: prev.mida_meetings_access_roles.includes(name)
                ? prev.mida_meetings_access_roles.filter((r) => r !== name)
                : [...prev.mida_meetings_access_roles, name],
        }));
    };

    const toggleStudioRole = (name) => {
        setData((prev) => ({
            ...prev,
            marketing_studio_roles: prev.marketing_studio_roles.includes(name)
                ? prev.marketing_studio_roles.filter((r) => r !== name)
                : [...prev.marketing_studio_roles, name],
        }));
    };

    const setStudioRoleQuota = (name, value) => {
        setData((prev) => ({
            ...prev,
            marketing_studio_role_quotas: { ...prev.marketing_studio_role_quotas, [name]: value === '' ? null : Number(value) },
        }));
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("admin.general-settings.update"), {
            data: {
                ...data,
                _method: 'PUT'
            },
            onSuccess: (page) => {
                setData((previous) => ({
                    ...previous,
                    vh_default_euribor: page.props.settings?.vh_default_euribor?.value ?? previous.vh_default_euribor,
                    vh_euribor_version: page.props.vhEuriborVersion ?? previous.vh_euribor_version,
                }));
                // LF-100579: a Mida não é remontada ao navegar e guarda a voz com o token.
                announceSpeechSettingsChanged();
            },
            onError: (formErrors) => {
                handleToast({ message: formErrors?.vh_default_euribor || 'Erro ao atualizar configurações', type: 'error' });
            }
        });
    };

    return (
        <>
            <Head title="Configurações Gerais" />
            <AuthenticatedLayout
                user={auth.user}
                news={true}
            >
                <div className="py-6 sm:py-12">
                    <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                        <div className="bg-white rounded-lg shadow-sm p-6">
                            <h2 className="text-2xl font-bold text-primary mb-6">Configurações Gerais</h2>

                            <form onSubmit={submit} className="space-y-6">
                                {/* Proposals Section */}
                                <div className="border-b border-neutral-100 pb-6">
                                    <h3 className="text-lg font-semibold text-primary mb-4">Propostas</h3>

                                    <div className="flex flex-col space-y-4">
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <div className="flex items-center gap-3">
                                                    <CheckboxInput
                                                        name="cc_upload_mandatory"
                                                        labelName=""
                                                        aria-label="Upload de CC Obrigatório (Seguros)"
                                                        checked={data.cc_upload_mandatory}
                                                        onChange={(e) => setData("cc_upload_mandatory", e.target.checked)}
                                                    />
                                                    <div>
                                                        <span className="text-primary font-bold text-sm uppercase">
                                                            Upload de CC Obrigatório (Seguros)
                                                        </span>
                                                        <p className="text-sm text-neutral-700 mt-1">
                                                            {settings?.cc_upload_mandatory?.description ||
                                                             'Define se o upload do Cartão de Cidadão é obrigatório na emissão de propostas de seguros.'}
                                                        </p>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        {!data.cc_upload_mandatory && (
                                            <div className="bg-yellow-50 border border-yellow-200 rounded-lg p-4 ml-8">
                                                <p className="text-sm text-yellow-800">
                                                    <strong>Atenção:</strong> Ao desativar esta opção, os utilizadores poderão
                                                    submeter propostas de seguros sem fazer upload do Cartão de Cidadão.
                                                </p>
                                            </div>
                                        )}

                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <div className="flex items-center gap-3">
                                                    <CheckboxInput
                                                        name="cc_upload_mandatory_funding"
                                                        labelName=""
                                                        aria-label="Upload de CC Obrigatório (Financiamento)"
                                                        checked={data.cc_upload_mandatory_funding}
                                                        onChange={(e) => setData("cc_upload_mandatory_funding", e.target.checked)}
                                                    />
                                                    <div>
                                                        <span className="text-primary font-bold text-sm uppercase">
                                                            Upload de CC Obrigatório (Financiamento)
                                                        </span>
                                                        <p className="text-sm text-neutral-700 mt-1">
                                                            {settings?.cc_upload_mandatory_funding?.description ||
                                                             'Define se o upload do Cartão de Cidadão é obrigatório na emissão de propostas de financiamento.'}
                                                        </p>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        {!data.cc_upload_mandatory_funding && (
                                            <div className="bg-yellow-50 border border-yellow-200 rounded-lg p-4 ml-8">
                                                <p className="text-sm text-yellow-800">
                                                    <strong>Atenção:</strong> Ao desativar esta opção, os utilizadores poderão
                                                    emitir propostas de financiamento sem fazer upload do Cartão de Cidadão.
                                                </p>
                                            </div>
                                        )}
                                    </div>
                                </div>

                                {/* VH Simulator Section */}
                                <div className="border-b border-neutral-100 pb-6">
                                    <h3 className="text-lg font-semibold text-primary mb-4">Simulador Vida Habitação</h3>

                                    <div className="flex flex-col space-y-4">
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <NumberInput
                                                    name="vh_default_euribor"
                                                    title="Euribor Padrão"
                                                    value={data.vh_default_euribor}
                                                    onChange={(e) => setData("vh_default_euribor", e.target.value)}
                                                    min="0"
                                                    max="5"
                                                    step="0.001"
                                                    className="bg-white text-primary p-4 border border-neutral-200"
                                                />
                                                <p className="text-sm text-neutral-700 mt-1">
                                                    {settings?.vh_default_euribor?.description ||
                                                      'Valor padrão da taxa Euribor para o simulador de Vida Habitação. Valor entre 0 e 5%.'}
                                                </p>
                                                {errors.vh_default_euribor && <p className="text-sm text-red-600 mt-1">{errors.vh_default_euribor}</p>}
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                {/* LF-1145 — Seguro de vida cotado pelo Mapa de Simulações */}
                                <div className="border-b border-neutral-100 pb-6">
                                    <h3 className="text-lg font-semibold text-primary mb-1">Seguro de Vida no Mapa de Simulações</h3>
                                    <p className="text-sm text-neutral-700 mb-4">
                                        O que o mapa pede ao simulador da Real Vida quando calcula o nosso seguro de vida
                                        (prémio do 1.º ano, mensal). A base Morte + Invalidez Absoluta e Definitiva vai sempre;
                                        estas opções reproduzem a «Solução Recomendada com Doenças Graves» do simulador da Real
                                        Vida, que é o que as GCs enviavam à mão aos clientes. Alterar aqui não precisa de deploy.
                                    </p>

                                    <div className="flex flex-col space-y-4">
                                        {[
                                            ['life_quote_itp60', 'Invalidez Total e Permanente 60%', 'Cobertura opcional da Real Vida. Desligada, o prémio baixa para cerca de metade e deixa de coincidir com as simulações manuais.'],
                                            ['life_quote_doencas_graves', 'Doenças Graves', 'Cobertura opcional da Real Vida (10% do capital, máx. 10.000 €).'],
                                            ['life_quote_update_capital', 'Capital atualizado com o empréstimo', 'O capital seguro desce todos os anos com o capital em dívida (usa o spread e a Euribor da coluna). Desligado, fica fixo no montante inicial.'],
                                        ].map(([key, title, help]) => (
                                            <div key={key} className="flex items-start gap-4">
                                                <div className="flex-1">
                                                    <div className="flex items-center gap-3">
                                                        <CheckboxInput
                                                            name={key}
                                                            labelName=""
                                                            aria-label={title}
                                                            checked={!!data[key]}
                                                            onChange={(e) => setData(key, e.target.checked)}
                                                        />
                                                        <div>
                                                            <span className="text-primary font-bold text-sm uppercase">{title}</span>
                                                            <p className="text-sm text-neutral-700 mt-1">{settings?.[key]?.description || help}</p>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                </div>

                                {/* Real Vida portal — LF-100246: the homepage «Simular» button always opens
                                    the Simuladores page now; this address is offered there as a fallback. */}
                                <div className="border-b border-neutral-100 pb-6">
                                    <h3 className="text-lg font-semibold text-primary mb-4">Portal da Real Vida na Página «Simuladores»</h3>

                                    <div className="flex flex-col space-y-4">
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <TextInput
                                                    name="homepage_simulate_url_normal"
                                                    title="Endereço do Portal da Real Vida"
                                                    value={data.homepage_simulate_url_normal}
                                                    onChange={(e) => setData("homepage_simulate_url_normal", e.target.value)}
                                                    className="bg-white text-primary p-4 border border-neutral-200"
                                                    noUppercase={true}
                                                />
                                                <p className="text-sm text-neutral-700 mt-1">
                                                    O botão «Simular» da página inicial abre sempre a página «Simuladores». Se este campo tiver um endereço externo (ex: <span className="break-all">"https://online.realvidaseguros.pt/AreaReservada/Login/defaultAgente.aspx"</span>), essa página mostra no fundo a alternativa «Simular no portal da Real Vida», para usar quando os simuladores da plataforma tiverem problemas. Sem um endereço começado por http:// ou https://, a alternativa não aparece.
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                {/* Credit Intermediation Disclosure Section */}
                                <div className="border-b border-neutral-100 pb-6">
                                    <h3 className="text-lg font-semibold text-primary mb-2">
                                        Intermediação de Crédito — Dados de Apólice
                                    </h3>
                                    <p className="text-sm text-neutral-700 mb-4">
                                        Valores apresentados na secção <em>Informação ao Consumidor</em> abaixo do formulário de Financiamento. Deixar em branco mostra <em>"a indicar brevemente"</em>.
                                    </p>

                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                        <div>
                                            <TextInput
                                                name="credit_intermediation_civil_liability_policy_number"
                                                title="Nº Apólice Responsabilidade Civil"
                                                value={data.credit_intermediation_civil_liability_policy_number}
                                                onChange={(e) => setData("credit_intermediation_civil_liability_policy_number", e.target.value)}
                                                className="bg-white text-primary p-4 border border-neutral-200"
                                                noUppercase={true}
                                                optional={true}
                                            />
                                            <p className="text-xs text-neutral-600 mt-1">
                                                {settings?.credit_intermediation_civil_liability_policy_number?.description}
                                            </p>
                                        </div>
                                        <div>
                                            <TextInput
                                                name="credit_intermediation_civil_liability_policy_valid_until"
                                                title="Validade da Apólice RC"
                                                value={data.credit_intermediation_civil_liability_policy_valid_until}
                                                onChange={(e) => setData("credit_intermediation_civil_liability_policy_valid_until", e.target.value)}
                                                className="bg-white text-primary p-4 border border-neutral-200"
                                                noUppercase={true}
                                                optional={true}
                                            />
                                            <p className="text-xs text-neutral-600 mt-1">
                                                {settings?.credit_intermediation_civil_liability_policy_valid_until?.description}
                                            </p>
                                        </div>
                                        <div>
                                            <TextInput
                                                name="credit_intermediation_insurance_contracts_number"
                                                title="Nº Contratos de Seguro (campo 12)"
                                                value={data.credit_intermediation_insurance_contracts_number}
                                                onChange={(e) => setData("credit_intermediation_insurance_contracts_number", e.target.value)}
                                                className="bg-white text-primary p-4 border border-neutral-200"
                                                noUppercase={true}
                                                optional={true}
                                            />
                                            <p className="text-xs text-neutral-600 mt-1">
                                                {settings?.credit_intermediation_insurance_contracts_number?.description}
                                            </p>
                                        </div>
                                        <div>
                                            <TextInput
                                                name="credit_intermediation_insurance_contracts_validity_period"
                                                title="Validade dos Contratos de Seguro (campo 13)"
                                                value={data.credit_intermediation_insurance_contracts_validity_period}
                                                onChange={(e) => setData("credit_intermediation_insurance_contracts_validity_period", e.target.value)}
                                                className="bg-white text-primary p-4 border border-neutral-200"
                                                noUppercase={true}
                                                optional={true}
                                            />
                                            <p className="text-xs text-neutral-600 mt-1">
                                                {settings?.credit_intermediation_insurance_contracts_validity_period?.description}
                                            </p>
                                        </div>
                                    </div>
                                </div>

                                {/* LF-1654 — validade do curso PDEADS e antecedência do aviso */}
                                <div className="border-b border-neutral-100 pb-6">
                                    <h3 className="text-lg font-semibold text-primary mb-2">Curso PDEADS — Renovação</h3>
                                    <p className="text-sm text-neutral-700 mb-4">
                                        A validade conta a partir da data do curso registada na ficha da pessoa. A lista «Renovação PDEADS» e o aviso à Diretora Financeira (Definições de Email → «Renovação do Curso PDEADS») usam estes valores.
                                    </p>
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                        <div>
                                            <TextInput
                                                name="pdeads_course_validity_months"
                                                title="Validade do curso (meses)"
                                                type="number"
                                                min="1"
                                                max="120"
                                                value={data.pdeads_course_validity_months}
                                                onChange={(e) => setData("pdeads_course_validity_months", e.target.value)}
                                                errorMessage={errors.pdeads_course_validity_months}
                                                className="bg-white text-primary p-4 border border-neutral-200"
                                                noUppercase={true}
                                            />
                                        </div>
                                        <div>
                                            <TextInput
                                                name="pdeads_renewal_warning_days"
                                                title="Avisar com antecedência de (dias)"
                                                type="number"
                                                min="1"
                                                max="365"
                                                value={data.pdeads_renewal_warning_days}
                                                onChange={(e) => setData("pdeads_renewal_warning_days", e.target.value)}
                                                errorMessage={errors.pdeads_renewal_warning_days}
                                                className="bg-white text-primary p-4 border border-neutral-200"
                                                noUppercase={true}
                                            />
                                        </div>
                                    </div>
                                </div>

                                {/* LF-100309 — Âmbito de visibilidade por cargo */}
                                {visibilityScope && (
                                    <div className="border border-neutral-100 rounded-lg p-4">
                                        <h3 className="text-lg font-semibold text-primary mb-1">Âmbito de visibilidade por cargo</h3>
                                        <p className="text-xs text-neutral-600 mb-4">
                                            O que cada cargo vê da rede no organograma, no separador Equipa do
                                            dashboard e na lista de candidatos do Recrutamento. Com
                                            <strong> equipa própria</strong>, vê apenas a sua estrutura (e, no
                                            organograma, o seu superior direto); com <strong>rede inteira</strong>,
                                            vê toda a rede. O CEO e os restantes cargos não são afetados.
                                        </p>
                                        <div className="space-y-3">
                                            {visibilityScope.roles.map((role) => (
                                                <div key={role.name} className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                                                    <p className="text-sm font-medium text-primary">{role.label}</p>
                                                    <div className="flex flex-wrap gap-4">
                                                        {visibilityScope.options.map((option) => (
                                                            <label key={option.value} className="flex items-center gap-2 text-sm text-primary cursor-pointer">
                                                                <input
                                                                    type="radio"
                                                                    name={`visibility_scope_${role.name}`}
                                                                    value={option.value}
                                                                    checked={data.visibility_scope?.[role.name] === option.value}
                                                                    onChange={() => setData('visibility_scope', {
                                                                        ...data.visibility_scope,
                                                                        [role.name]: option.value,
                                                                    })}
                                                                />
                                                                {option.label}
                                                            </label>
                                                        ))}
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                        {errors?.visibility_scope && (
                                            <p className="text-xs text-red-600 mt-1">{errors.visibility_scope}</p>
                                        )}
                                    </div>
                                )}

                                {/* Quem vê a Mida */}
                                <div className="border border-neutral-100 rounded-lg p-4">
                                    <h3 className="text-lg font-semibold text-primary mb-1">Quem vê a Mida</h3>
                                    <p className="text-xs text-neutral-600 mb-4">
                                        Escolha os cargos que têm a assistente disponível. Vale para o botão
                                        flutuante e também para a API que lhe responde — quem não a vê não a
                                        consegue usar por outro caminho.
                                        <br />
                                        <strong>Sem nenhum cargo escolhido, ninguém vê a Mida</strong> — é assim que
                                        se desliga. Com todos escolhidos, vê-a toda a gente.
                                        <br />
                                        Independentemente desta lista, um CEO ou SuperAdmin que abra qualquer
                                        página com
                                        <code className="mx-1 px-1 bg-neutral-50 rounded-lg">?mode=god</code>
                                        continua a ter acesso à Mida, para testes — mais ninguém.
                                        <br />
                                        O avatar 3D e a voz são capacidades à parte, definidas por ambiente
                                        (<code className="mx-1 px-1 bg-neutral-50 rounded-lg">MIDA_AVATAR_ROLES</code>
                                        e
                                        <code className="mx-1 px-1 bg-neutral-50 rounded-lg">MIDA_VOICE_ROLES</code>,
                                        por omissão CEO e Diretor(a) de Marketing) e só contam para quem já a vê.
                                    </p>

                                    <div className="flex items-center justify-between mb-2">
                                        <p className="text-sm font-medium text-primary">Cargos</p>
                                        <div className="flex gap-3 text-xs">
                                            <button
                                                type="button"
                                                className="text-primary hover:underline"
                                                onClick={() => setData('mida_visible_roles', roles.map((r) => r.name))}
                                            >
                                                Selecionar todos
                                            </button>
                                            <button
                                                type="button"
                                                className="text-primary hover:underline"
                                                onClick={() => setData('mida_visible_roles', [])}
                                            >
                                                Limpar
                                            </button>
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                                        {roles.map((role) => (
                                            <label key={role.name} className="flex items-center gap-2 text-sm text-primary cursor-pointer">
                                                <input
                                                    type="checkbox"
                                                    checked={data.mida_visible_roles.includes(role.name)}
                                                    onChange={() => toggleMidaRole(role.name)}
                                                />
                                                {role.label}
                                            </label>
                                        ))}
                                    </div>

                                    {data.mida_visible_roles.length === 0 && (
                                        <p className="text-xs text-amber-600 mt-3">
                                            Nenhum cargo escolhido: a Mida está escondida de todos os utilizadores.
                                        </p>
                                    )}
                                    {errors?.mida_visible_roles && (
                                        <p className="text-xs text-red-600 mt-1">{errors.mida_visible_roles}</p>
                                    )}
                                </div>

                                {/* Quem vê a caixa de email (LF-100454) */}
                                {processEmailAccess && (
                                    <div className="border border-gray-200 rounded-lg p-4">
                                        <h3 className="text-lg font-semibold text-primary mb-1">Quem vê a caixa de email</h3>
                                        <p className="text-xs text-gray-500 mb-4">
                                            A página Email, o item no menu, os emails da caixa na comunicação do
                                            processo e o envio pela própria caixa no «Enviar email». Só os cargos
                                            da gestão de crédito, o SuperAdmin e a Diretora Financeira podem ter
                                            caixa; dentro deles, só os escolhidos aqui a veem (a Gestora de Crédito
                                            continua a ver só os processos dela; o SuperAdmin e a Diretora
                                            Financeira só a sua caixa, sem emails de processos).
                                            <br />
                                            Quem não está na lista continua a enviar emails ao cliente pela
                                            plataforma, como antes. Tirar um cargo da lista esconde a caixa, não
                                            apaga as caixas já ligadas.
                                            <br />
                                            <strong>Sem nenhum cargo escolhido, ninguém vê a caixa de email.</strong>
                                        </p>

                                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                                            {processEmailAccess.roles.map((role) => (
                                                <label key={role.name} className="flex items-center gap-2 text-sm text-primary cursor-pointer">
                                                    <input
                                                        type="checkbox"
                                                        checked={data.process_email_access_roles.includes(role.name)}
                                                        onChange={() => toggleProcessEmailRole(role.name)}
                                                    />
                                                    {role.label}
                                                </label>
                                            ))}
                                        </div>

                                        {data.process_email_access_roles.length === 0 && (
                                            <p className="text-xs text-amber-600 mt-3">
                                                Nenhum cargo escolhido: a caixa de email está escondida de todos.
                                            </p>
                                        )}
                                        {errors?.process_email_access_roles && (
                                            <p className="text-xs text-red-600 mt-1">{errors.process_email_access_roles}</p>
                                        )}
                                    </div>
                                )}
                                {/* LF-100512 — Quem abre «Reuniões da Mida» */}
                                <div className="border border-gray-200 rounded-lg p-4">
                                    <h3 className="text-lg font-semibold text-primary mb-1">Quem abre as reuniões da Mida</h3>
                                    <p className="text-xs text-gray-500 mb-4">
                                        Os cargos escolhidos veem «Reuniões da Mida» no menu e podem enviar a Mida a
                                        uma reunião (Zoom, Meet ou Teams). Cada pessoa vê as reuniões que pediu; o CEO
                                        vê todas. É independente de «Quem vê a Mida».
                                        <br />
                                        <strong>Sem nenhum cargo escolhido, ninguém abre as reuniões.</strong>
                                    </p>

                                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                                        {roles.map((role) => (
                                            <label key={role.name} className="flex items-center gap-2 text-sm text-primary cursor-pointer">
                                                <input
                                                    type="checkbox"
                                                    checked={data.mida_meetings_access_roles.includes(role.name)}
                                                    onChange={() => toggleMeetingRole(role.name)}
                                                />
                                                {role.label}
                                            </label>
                                        ))}
                                    </div>

                                    {data.mida_meetings_access_roles.length === 0 && (
                                        <p className="text-xs text-amber-600 mt-3">
                                            Nenhum cargo escolhido: as reuniões da Mida estão fechadas a todos.
                                        </p>
                                    )}
                                    {errors?.mida_meetings_access_roles && (
                                        <p className="text-xs text-red-600 mt-1">{errors.mida_meetings_access_roles}</p>
                                    )}
                                </div>

                                {/* LF-1558 — Marketing → Estúdio */}
                                <div className="border border-neutral-200 rounded-lg p-4">
                                    <h3 className="text-lg font-semibold text-primary mb-1">Estúdio de Marketing (imagens por IA)</h3>
                                    <p className="text-xs text-neutral-500 mb-4">
                                        Os cargos escolhidos veem «Estúdio» na Área de Marketing e podem gerar imagens
                                        (post, story e flyer) com IA. Cada pessoa vê apenas o seu histórico.
                                        {marketingStudio && !marketingStudio.enabled && (
                                            <><br /><strong>O Estúdio está desligado neste ambiente; estas definições aplicam-se quando for ligado.</strong></>
                                        )}
                                        <br />
                                        <strong>Sem nenhum cargo escolhido, ninguém vê o Estúdio.</strong>
                                    </p>

                                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                                        {roles.map((role) => (
                                            <label key={role.name} className="flex items-center gap-2 text-sm text-primary cursor-pointer">
                                                <input
                                                    type="checkbox"
                                                    checked={data.marketing_studio_roles.includes(role.name)}
                                                    onChange={() => toggleStudioRole(role.name)}
                                                />
                                                {role.label}
                                            </label>
                                        ))}
                                    </div>
                                    {data.marketing_studio_roles.length === 0 && (
                                        <p className="text-xs text-amber-600 mt-3">
                                            Nenhum cargo escolhido: o Estúdio está escondido de todos.
                                        </p>
                                    )}
                                    {errors?.marketing_studio_roles && (
                                        <p className="text-xs text-red-600 mt-1">{errors.marketing_studio_roles}</p>
                                    )}

                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4 mt-4">
                                        <div>
                                            <label htmlFor="marketing_studio_monthly_quota" className="block text-sm font-medium text-primary mb-1">
                                                Imagens por pessoa, por mês
                                            </label>
                                            <input
                                                id="marketing_studio_monthly_quota"
                                                type="number"
                                                min="0"
                                                step="1"
                                                className={fieldClass({ invalid: !!errors?.marketing_studio_monthly_quota })}
                                                value={data.marketing_studio_monthly_quota}
                                                onChange={(e) => setData('marketing_studio_monthly_quota', e.target.value === '' ? '' : Number(e.target.value))}
                                            />
                                            {errors?.marketing_studio_monthly_quota && (
                                                <p className="text-xs text-red-600 mt-1">{errors.marketing_studio_monthly_quota}</p>
                                            )}
                                        </div>
                                        <div>
                                            <label htmlFor="marketing_studio_monthly_budget_eur" className="block text-sm font-medium text-primary mb-1">
                                                Teto de custo mensal da empresa (€, estimado)
                                            </label>
                                            <input
                                                id="marketing_studio_monthly_budget_eur"
                                                type="number"
                                                min="0"
                                                step="0.01"
                                                className={fieldClass({ invalid: !!errors?.marketing_studio_monthly_budget_eur })}
                                                value={data.marketing_studio_monthly_budget_eur}
                                                onChange={(e) => setData('marketing_studio_monthly_budget_eur', e.target.value === '' ? '' : Number(e.target.value))}
                                            />
                                            {errors?.marketing_studio_monthly_budget_eur && (
                                                <p className="text-xs text-red-600 mt-1">{errors.marketing_studio_monthly_budget_eur}</p>
                                            )}
                                        </div>
                                    </div>

                                    {data.marketing_studio_roles.length > 0 && (
                                        <div className="mt-4">
                                            <p className="text-sm font-medium text-primary mb-1">Quota própria por cargo (opcional)</p>
                                            <p className="text-xs text-neutral-500 mb-2">
                                                Vazio = a quota por pessoa acima. Quem tem vários cargos fica com a maior.
                                            </p>
                                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                                {roles.filter((role) => data.marketing_studio_roles.includes(role.name)).map((role) => (
                                                    <label key={role.name} className="flex items-center justify-between gap-2 text-sm text-primary">
                                                        <span>{role.label}</span>
                                                        <input
                                                            type="number"
                                                            min="0"
                                                            step="1"
                                                            aria-label={`Quota mensal de ${role.label}`}
                                                            className={cn(fieldClass(), "w-24")}
                                                            value={data.marketing_studio_role_quotas?.[role.name] ?? ''}
                                                            onChange={(e) => setStudioRoleQuota(role.name, e.target.value)}
                                                        />
                                                    </label>
                                                ))}
                                            </div>
                                        </div>
                                    )}
                                </div>

                                {/* LF-100651 — Limite diário de mensagens da Mida */}
                                {midaDailyLimit && (
                                    <div className="border border-neutral-100 rounded-lg p-4">
                                        <h3 className="text-lg font-semibold text-primary mb-1">Limite diário de mensagens da Mida</h3>
                                        <p className="text-xs text-neutral-600 mb-4">
                                            Quantas mensagens cada pessoa pode enviar à Mida por dia. A contagem recomeça
                                            à meia-noite (hora de Lisboa). Quem chega ao limite recebe da Mida o aviso
                                            «Atingiu o limite diário de mensagens da Mida. Volte a tentar amanhã.», sem
                                            custo de IA. Por omissão: {midaDailyLimit.default}.
                                            <br />
                                            <strong>0 = sem limite.</strong>
                                        </p>
                                        <div className="max-w-xs">
                                            <NumberInput
                                                id="mida_daily_message_limit"
                                                name="mida_daily_message_limit"
                                                title="Mensagens por pessoa e por dia"
                                                value={data.mida_daily_message_limit}
                                                onChange={(e) => setData('mida_daily_message_limit', e.target.value)}
                                                min="0"
                                                max={midaDailyLimit.max}
                                                step="1"
                                                className="bg-white text-primary p-4 border border-neutral-200"
                                            />
                                        </div>
                                        {String(data.mida_daily_message_limit) === '0' && (
                                            <p className="text-xs text-amber-600 mt-2">
                                                0: a Mida fica sem limite diário de mensagens.
                                            </p>
                                        )}
                                        {errors?.mida_daily_message_limit && (
                                            <p className="text-xs text-red-600 mt-1">{errors.mida_daily_message_limit}</p>
                                        )}
                                    </div>
                                )}

                                {/* LF-1676 — Sites públicos onde a Mida pode ir buscar documentos */}
                                {midaBrowserSites && (
                                    <div className="border border-neutral-100 rounded-lg p-4">
                                        <h3 className="text-lg font-semibold text-primary mb-1">Sites de seguradoras para a Mida</h3>
                                        <p className="text-xs text-neutral-600 mb-4">
                                            Sites públicos onde a Mida pode ir buscar os documentos de um produto (Condições
                                            Gerais, Informações Pré-contratuais, Brochura), com a extensão da Mida no Chrome
                                            de quem pede. Um site por linha, só o nome (ex.: www.realvidaseguros.pt), sem
                                            https://, caminho nem *. Máximo {midaBrowserSites.max}. Vazio = nenhum site.
                                            A extensão também tem de conhecer o site: hoje só tem permissão para os sites da Real Vida (*.realvidaseguros.pt). Outro site aparece à Mida, mas a extensão recusa-o até ser acrescentado na própria extensão.
                                        </p>
                                        <textarea
                                            id="mida_browser_sites"
                                            name="mida_browser_sites"
                                            rows={4}
                                            value={data.mida_browser_sites}
                                            onChange={(e) => setData('mida_browser_sites', e.target.value)}
                                            className="w-full max-w-md bg-white text-primary p-3 border border-neutral-200 rounded-lg font-mono text-sm"
                                            spellCheck={false}
                                        />
                                        {errors?.mida_browser_sites && (
                                            <p className="text-xs text-red-600 mt-1">{errors.mida_browser_sites}</p>
                                        )}
                                    </div>
                                )}

                                {/* Voz da Mida */}
                                <div className="border border-neutral-100 rounded-lg p-4">
                                    <h3 className="text-lg font-semibold text-primary mb-1">Voz da Mida</h3>
                                    <p className="text-xs text-neutral-600 mb-4">
                                        Só vozes femininas que falam português europeu. A Ava é uma voz multilingue
                                        de alta definição a falar português de Portugal. As opções «ritmo e tom ajustados» da
                                        Fernanda e da Raquel são a mesma voz, um pouco mais lenta e mais aguda, o que
                                        lhe tira algum ar mecânico.
                                    </p>
                                    <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                                        <div>
                                            <label htmlFor="mida_speech_voice" className="block text-sm font-medium text-primary mb-1">
                                                Voz
                                            </label>
                                            <select
                                                id="mida_speech_voice"
                                                name="mida_speech_voice"
                                                value={data.mida_speech_voice}
                                                onChange={(e) => {
                                                    const voice = e.target.value;
                                                    setData((prev) => ({
                                                        ...prev,
                                                        mida_speech_voice: voice,
                                                        mida_speech_style: (midaVoices?.[voice]?.styles ?? []).includes(prev.mida_speech_style)
                                                            ? prev.mida_speech_style
                                                            : '',
                                                    }));
                                                }}
                                                className={cn(fieldClass({ size: "lg" }), "pr-10 w-full")}
                                            >
                                                {Object.entries(midaVoices).map(([value, meta]) => (
                                                    <option key={value} value={value}>{meta.label}</option>
                                                ))}
                                            </select>
                                            {errors?.mida_speech_voice && (
                                                <p className="text-xs text-red-600 mt-1">{errors.mida_speech_voice}</p>
                                            )}
                                        </div>
                                        <div>
                                            <label htmlFor="mida_speech_rate" className="block text-sm font-medium text-primary mb-1">
                                                Velocidade
                                            </label>
                                            <select
                                                id="mida_speech_rate"
                                                name="mida_speech_rate"
                                                value={data.mida_speech_rate}
                                                onChange={(e) => setData("mida_speech_rate", e.target.value)}
                                                className={cn(fieldClass({ size: "lg" }), "pr-10 w-full")}
                                            >
                                                <option value="">Predefinição da voz</option>
                                                <option value="-10%">Muito lenta</option>
                                                <option value="-5%">Lenta</option>
                                                <option value="0%">Normal</option>
                                                <option value="+10%">Rápida</option>
                                                <option value="+20%">Mais rápida</option>
                                                <option value="+30%">Muito rápida</option>
                                            </select>
                                            <p className="text-xs text-neutral-600 mt-1">
                                                Aplica-se a todas as respostas faladas.
                                            </p>
                                        </div>
                                        <div>
                                            <label htmlFor="mida_speech_style" className="block text-sm font-medium text-primary mb-1">
                                                Emoção
                                            </label>
                                            <select
                                                id="mida_speech_style"
                                                name="mida_speech_style"
                                                value={data.mida_speech_style}
                                                disabled={voiceStyles.length === 0}
                                                onChange={(e) => setData("mida_speech_style", e.target.value)}
                                                className={cn(fieldClass({ size: "lg" }), "pr-10 w-full")}
                                            >
                                                <option value="">Neutra</option>
                                                {voiceStyles.map((st) => (
                                                    <option key={st} value={st}>{st}</option>
                                                ))}
                                            </select>
                                            <p className="text-xs text-neutral-600 mt-1">
                                                {voiceStyles.length === 0
                                                    ? 'Esta voz não aceita emoções.'
                                                    : 'Aplica-se a todas as respostas faladas.'}
                                            </p>
                                        </div>
                                    </div>
                                </div>

                                {/* Submit Button */}
                                <div className="flex justify-end">
                                    <PrimaryButton disabled={processing}>
                                        {processing ? 'A guardar...' : 'Guardar Alterações'}
                                    </PrimaryButton>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
