import { Head, useForm, router, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import Modal from "@/Components/Modal";
import SelectInput from "@/Components/SelectInput";
import TextInput from "@/Components/TextInput";
import { useState, useEffect } from "react";
import {
    initialExpandedFor,
    openType,
    toggleCategory as toggleCategoryState,
    toggleType as toggleTypeState,
    isFiltering,
    isCategoryOpen,
    isTypeOpen,
    categoryOf,
} from "@/lib/emailSettingsExpanded";
import { handleToast } from "@/Components/toast";
import { reachesFormEmail, keepClientRecipient, keepClientRecipients } from "@/lib/emailSettingsClientFacing";
import { Button } from "@/Components/ui/button";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

// Notifications whose look changes by day: the "Testar Email (customizado)"
// modal shows a variant picker so the client can preview each version with
// the real fields filled in. Values must match the backend validation
// (EmailSettingsController::buildTestData).
const TEST_VARIANTS = {
    rgpd_consent_reminder: [
        { value: "reminder", label: "Lembrete (2 em 2 dias)" },
        { value: "ultimatum", label: "Último dia (ultimato)" },
    ],
    funding_documents_reminder: [
        { value: "reminder", label: "Lembrete (5 em 5 dias)" },
        { value: "ending", label: "A terminar — faltam 5 dias" },
        { value: "ultimatum", label: "Último dia (ultimato)" },
    ],
};

export default function EmailSettings({ auth, notificationTypes, roles, userRelatedFields, categories, whatsapp }) {
    const { flash } = usePage().props;
    const [expanded, setExpanded] = useState(() =>
        initialExpandedFor(
            notificationTypes,
            (t) =>
                t.is_client_facing &&
                (t.setting?.is_enabled ?? false) &&
                !reachesFormEmail(t.setting?.recipient_type ?? "roles", t.setting?.user_related_field ?? null)
        )
    );
    const [searchTerm, setSearchTerm] = useState("");
    const [selectedCategory, setSelectedCategory] = useState("all");
    const [settings, setSettings] = useState({});
    const [originalSettings, setOriginalSettings] = useState({});
    const [hasChanges, setHasChanges] = useState(false);
    const [saving, setSaving] = useState(false);
    const [sendingTest, setSendingTest] = useState({});
    const [testModal, setTestModal] = useState({ open: false, typeId: null, typeKey: null, email: "", variant: "" });
    // «+ Adicionar Email» opens the shared Modal instead of the browser prompt().
    const [addEmailModal, setAddEmailModal] = useState({ open: false, typeId: null, email: "", error: null });
    const [savingWhatsApp, setSavingWhatsApp] = useState(false);
    const [whatsAppModalOpen, setWhatsAppModalOpen] = useState(false);

    // Initialize settings state from props
    useEffect(() => {
        const initialSettings = {};
        const original = {};
        notificationTypes.forEach((type) => {
            let settingData = {
                is_enabled: type.setting?.is_enabled ?? false,
                channel: type.setting?.channel ?? "email",
                recipient_type: type.setting?.recipient_type ?? "roles",
                recipient_roles: type.setting?.recipient_roles ?? [],
                recipient_emails: type.setting?.recipient_emails ?? [],
                user_related_field: type.setting?.user_related_field ?? null,
                include_supervisor: type.setting?.include_supervisor ?? false,
                include_assigned: type.setting?.include_assigned ?? false,
                include_credit_manager: type.setting?.include_credit_manager ?? false,
                mail_enabled: type.setting?.mail_enabled ?? true,
                push_enabled: type.setting?.push_enabled ?? false,
            };
            
            // Auto-convert old form_email recipient_type to new format (user_related with form_email field)
            // This handles cases where migration hasn't run yet or there's old data
            if (settingData.recipient_type === "form_email") {
                settingData.recipient_type = "user_related";
                settingData.user_related_field = "form_email";
            }

            original[type.id] = JSON.parse(JSON.stringify(settingData)); // Deep copy

            // LF-100152: um tipo que serve o cliente nunca fica sem ele. Se a
            // linha gravada não o inclui (anterior a esta correcção), corrige-se
            // aqui; o «original» fica como está, para o ecrã acusar a diferença,
            // mostrar o aviso e pedir para guardar.
            if (type.is_client_facing) {
                settingData = keepClientRecipient(settingData);
            }

            initialSettings[type.id] = settingData;
        });
        setSettings(initialSettings);
        setOriginalSettings(original);
    }, [notificationTypes]);

    // Check for changes whenever settings update
    useEffect(() => {
        const changed = Object.keys(settings).some((typeId) => {
            const current = settings[typeId];
            const original = originalSettings[typeId];
            if (!original) return false;
            
            return (
                current.is_enabled !== original.is_enabled ||
                current.channel !== original.channel ||
                current.recipient_type !== original.recipient_type ||
                JSON.stringify(current.recipient_roles?.sort()) !== JSON.stringify(original.recipient_roles?.sort()) ||
                JSON.stringify(current.recipient_emails?.sort()) !== JSON.stringify(original.recipient_emails?.sort()) ||
                current.user_related_field !== original.user_related_field ||
                current.include_supervisor !== original.include_supervisor ||
                current.include_assigned !== original.include_assigned ||
                current.include_credit_manager !== original.include_credit_manager ||
                current.mail_enabled !== original.mail_enabled ||
                current.push_enabled !== original.push_enabled
            );
        });
        setHasChanges(changed);
    }, [settings, originalSettings]);

    // Show flash messages (only for test emails - save uses its own toast)
    useEffect(() => {
        if (flash?.success) {
            handleToast({
                type: "success",
                message: "Sucesso",
                description: flash.success,
            });
        }
        if (flash?.error) {
            handleToast({
                type: "error",
                message: "Erro",
                description: flash.error,
            });
        }
    }, [flash]);

    // LF-1406: categorias e tipos abrem colapsados; cada caixa abre/fecha por si.
    const toggleCategory = (category) => setExpanded((prev) => toggleCategoryState(prev, category));
    const toggleTypeBox = (typeId) => setExpanded((prev) => toggleTypeState(prev, typeId));
    const filtering = isFiltering(searchTerm, selectedCategory);

    const updateSetting = (typeId, field, value) => {
        setSettings((prev) => ({
            ...prev,
            [typeId]: {
                ...prev[typeId],
                [field]: value,
            },
        }));
        // Don't auto-save anymore - user will use the bottom button
    };

    const addRecipientEmail = (typeId) => {
        setAddEmailModal({ open: true, typeId, email: "", error: null });
    };

    const closeAddEmailModal = () => setAddEmailModal((prev) => ({ ...prev, open: false }));

    const submitAddEmail = () => {
        const { typeId } = addEmailModal;
        const email = addEmailModal.email.trim();
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            setAddEmailModal((prev) => ({ ...prev, error: "Introduza um endereço de email válido." }));
            return;
        }
        const currentEmails = settings[typeId]?.recipient_emails || [];
        if (currentEmails.some((e) => e.toLowerCase() === email.toLowerCase())) {
            setAddEmailModal((prev) => ({ ...prev, error: "Este email já está na lista." }));
            return;
        }
        updateSetting(typeId, "recipient_emails", [...currentEmails, email]);
        closeAddEmailModal();
    };

    const removeRecipientEmail = (typeId, email) => {
        const currentEmails = settings[typeId]?.recipient_emails || [];
        updateSetting(typeId, "recipient_emails", currentEmails.filter((e) => e !== email));
    };

    const toggleRecipientRole = (typeId, roleName) => {
        const currentRoles = settings[typeId]?.recipient_roles || [];
        if (currentRoles.includes(roleName)) {
            updateSetting(typeId, "recipient_roles", currentRoles.filter((r) => r !== roleName));
        } else {
            updateSetting(typeId, "recipient_roles", [...currentRoles, roleName]);
        }
    };

    const saveAllChanges = () => {
        if (!hasChanges) return;
        
        setSaving(true);
        const settingsToSave = Object.keys(settings)
            .filter((typeId) => notificationTypes.find((type) => type.id === Number(typeId))?.key !== "mida_finance_alert")
            .map((typeId) => ({
            id: parseInt(typeId),
            is_enabled: settings[typeId].is_enabled,
            channel: settings[typeId].channel,
            recipient_type: settings[typeId].recipient_type,
            recipient_roles: settings[typeId].recipient_roles,
            recipient_emails: settings[typeId].recipient_emails,
            user_related_field: settings[typeId].user_related_field,
            include_supervisor: settings[typeId].include_supervisor,
            include_assigned: settings[typeId].include_assigned,
            include_credit_manager: settings[typeId].include_credit_manager,
            mail_enabled: settings[typeId].mail_enabled,
            push_enabled: settings[typeId].push_enabled,
        }));

        router.post(
            route("admin.email-settings.bulk-update"),
            { settings: settingsToSave },
            {
                preserveScroll: true,
                onSuccess: () => {
                    // Update original settings to match current
                    setOriginalSettings(JSON.parse(JSON.stringify(settings)));
                    setHasChanges(false);
                    handleToast({
                        type: "success",
                        message: "Configurações atualizadas",
                        description: "Todas as configurações foram guardadas com sucesso.",
                    });
                },
                onError: (errors) => {
                    handleToast({
                        type: "error",
                        message: "Erro ao guardar",
                        description: Object.values(errors).flat().join(", "),
                    });
                },
                onFinish: () => {
                    setSaving(false);
                },
            }
        );
    };

    // «Envio por WhatsApp» — saved on its own, straight away.
    //
    // The partial reload now INCLUDES notificationTypes. It used to exclude them
    // to protect unsaved edits in the list below, which was right while the
    // switch only changed itself. Since LF-152 it re-routes every capable type,
    // so stale props would leave the page — and the list inside this very dialog
    // — describing channels the server no longer has. And an unsaved edit to a
    // channel that was just rewritten is itself out of date, so losing it is the
    // lesser harm.
    const toggleWhatsApp = (enabled) => {
        if (!enabled && !window.confirm("Tem a certeza que quer desligar o envio por WhatsApp? Deixa de sair qualquer mensagem WhatsApp aos clientes.")) {
            return;
        }
        setSavingWhatsApp(true);
        router.put(
            route("admin.email-settings.whatsapp"),
            { enabled },
            {
                preserveScroll: true,
                only: ["whatsapp", "notificationTypes", "flash"],
                onError: (errors) => {
                    handleToast({
                        type: "error",
                        message: "Erro ao guardar",
                        description: Object.values(errors).flat().join(", "),
                    });
                },
                onFinish: () => setSavingWhatsApp(false),
            }
        );
    };

    // Flipped almost never, so it sits as a status badge next to the title
    // rather than a card pushing the notification list down; red when off so
    // a channel left switched off is still noticed.
    const whatsAppBadge = (
        <button
            type="button"
            onClick={() => setWhatsAppModalOpen(true)}
            className={`inline-flex items-center gap-2 rounded-full border px-3 py-1 text-sm font-medium transition-colors ${
                whatsapp?.enabled
                    ? "border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100"
                    : "border-red-200 bg-red-50 text-red-700 hover:bg-red-100"
            }`}
        >
            <span className={`h-2 w-2 rounded-full ${whatsapp?.enabled ? "bg-emerald-500" : "bg-red-500"}`}></span>
            {whatsapp?.enabled ? "WhatsApp ligado" : "WhatsApp desligado"}
            <span className="text-neutral-600">·</span>
            <span className="underline">Alterar</span>
        </button>
    );

    // Os avisos que o interruptor geral arrasta consigo. Derivado dos tipos e
    // não escrito à mão: no dia em que houver um nono, o diálogo acompanha sem
    // ninguém se lembrar de o actualizar.
    const whatsappCapableTypes = notificationTypes.filter((t) => t.has_whatsapp_template);
    const whatsappCapableCount = whatsappCapableTypes.length;

    const whatsAppModal = (
        <Modal show={whatsAppModalOpen} onClose={() => setWhatsAppModalOpen(false)} maxWidth="lg">
            <div className="p-6 space-y-4">
                <div className="flex items-center justify-between gap-4">
                    <h2 className="text-lg font-semibold text-neutral-900">Envio por WhatsApp</h2>
                    <label className="relative inline-flex items-center cursor-pointer">
                        <input
                            type="checkbox"
                            checked={!!whatsapp?.enabled}
                            disabled={savingWhatsApp}
                            onChange={(e) => toggleWhatsApp(e.target.checked)}
                            className="sr-only peer"
                        />
                        <div className="w-11 h-6 bg-neutral-100 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-primary/20 rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-neutral-200 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-primary"></div>
                        <span className="ml-3 text-sm font-medium text-neutral-800">
                            {whatsapp?.enabled ? "Ligado" : "Desligado"}
                        </span>
                    </label>
                </div>
                <div className="text-neutral-700 text-sm space-y-3">
                    <p>
                        Este é o interruptor geral do canal. <strong>Ao ligar</strong>, {whatsappCapableCount}
                        {" "}avisos ao cliente passam automaticamente a «Email + WhatsApp» — são todos os que têm
                        modelo aprovado na Meta. <strong>Ao desligar</strong>, esses mesmos avisos voltam a sair
                        só por email.
                    </p>
                    <p>
                        Não é preciso mexer em cada aviso: esta decisão chega. E se no futuro o WhatsApp for usado
                        noutras áreas além da gestão de crédito, os avisos novos entram nesta lista sozinhos.
                    </p>

                    {/* O alcance da acção, à vista no momento de decidir. Mostra o
                        estado ACTUAL de cada aviso e não só o nome: a pergunta de
                        quem está com o dedo no interruptor não é "quais são", é "o
                        que muda". Altura limitada com scroll para o diálogo
                        continuar a ser um diálogo quando isto passar de 8 para 20. */}
                    {whatsappCapableCount > 0 && (
                        <div className="rounded-lg border border-neutral-100 overflow-hidden">
                            <p className="px-3 py-2 bg-neutral-50 text-xs font-semibold text-neutral-700 border-b border-neutral-100">
                                Avisos afetados ({whatsappCapableCount}) · estado atual
                            </p>
                            {/* O nome NÃO é truncado: era a informação principal a ser
                                sacrificada pela etiqueta, e "Documentação Rejeitada
                                (Notificação ao Cli…" pode ser o aviso ao cliente ou ao
                                consultor. Envolve em duas linhas quando precisa. */}
                            <ul className="max-h-52 overflow-y-auto divide-y divide-neutral-50">
                                {whatsappCapableTypes.map((type) => {
                                    const viaWhatsApp = (type.setting?.channel ?? "email") !== "email";
                                    return (
                                        <li key={type.id} className="flex items-start justify-between gap-3 px-3 py-2">
                                            <span className="text-sm text-neutral-800 leading-snug">{type.name}</span>
                                            <span
                                                className={`mt-0.5 shrink-0 inline-flex items-center gap-1 text-xs font-semibold px-2 py-0.5 rounded-full ${
                                                    viaWhatsApp
                                                        ? "bg-green-100 text-green-700"
                                                        : "bg-neutral-50 text-neutral-600"
                                                }`}
                                            >
                                                <span className={`w-1.5 h-1.5 rounded-full ${viaWhatsApp ? "bg-green-500" : "bg-neutral-400"}`} />
                                                {viaWhatsApp ? "WhatsApp" : "Só email"}
                                            </span>
                                        </li>
                                    );
                                })}
                            </ul>
                        </div>
                    )}
                    <p>
                        Com o canal desligado <strong>não sai nenhuma mensagem WhatsApp aos clientes</strong>. O
                        email continua a ser enviado na mesma, e as mensagens que os clientes enviarem continuam a
                        ficar registadas no processo — só não é possível responder-lhes por WhatsApp.
                    </p>
                </div>
                {whatsapp?.changed_by_name && whatsapp?.changed_at && (
                    <p className="text-xs text-neutral-600">
                        Última alteração por {whatsapp.changed_by_name}, em {whatsapp.changed_at}
                    </p>
                )}
                <div className="flex justify-end">
                    <SecondaryButton onClick={() => setWhatsAppModalOpen(false)}>Fechar</SecondaryButton>
                </div>
            </div>
        </Modal>
    );

    const sendTestEmail = (typeId) => {
        setSendingTest((prev) => ({ ...prev, [typeId]: true }));

        router.post(
            route("admin.email-settings.test", typeId),
            {},
            {
                preserveScroll: true,
                onSuccess: (page) => {
                    setSendingTest((prev) => ({ ...prev, [typeId]: false }));
                    // Flash messages are handled by useEffect above
                },
                onError: (errors) => {
                    setSendingTest((prev) => ({ ...prev, [typeId]: false }));
                    handleToast({
                        type: "error",
                        message: "Erro ao enviar teste",
                        description: Object.values(errors).flat().join(", ") || "Ocorreu um erro ao enviar o email de teste.",
                    });
                },
            }
        );
    };

    const openTestModal = (type) => {
        const variants = TEST_VARIANTS[type.key];
        setTestModal({
            open: true,
            typeId: type.id,
            typeKey: type.key,
            email: "",
            variant: variants ? variants[0].value : "",
        });
    };

    const closeTestModal = () => setTestModal((prev) => ({ ...prev, open: false }));

    const submitTestEmailCustom = () => {
        const email = (testModal.email || "").trim();

        // Basic email validation
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            handleToast({
                type: "error",
                message: "Email inválido",
                description: "Por favor, introduza um endereço de email válido.",
            });
            return;
        }

        const typeId = testModal.typeId;
        setSendingTest((prev) => ({ ...prev, [typeId]: true }));

        router.post(
            route("admin.email-settings.test-custom", typeId),
            { email, variant: testModal.variant || null },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSendingTest((prev) => ({ ...prev, [typeId]: false }));
                    closeTestModal();
                },
                onError: (errors) => {
                    setSendingTest((prev) => ({ ...prev, [typeId]: false }));
                    handleToast({
                        type: "error",
                        message: "Erro ao enviar teste",
                        description: Object.values(errors).flat().join(", ") || "Ocorreu um erro ao enviar o email de teste.",
                    });
                },
            }
        );
    };

    const filteredTypes = notificationTypes.filter((type) => {
        const matchesSearch =
            type.name.toLowerCase().includes(searchTerm.toLowerCase()) ||
            type.description?.toLowerCase().includes(searchTerm.toLowerCase());
        const matchesCategory = selectedCategory === "all" || categoryOf(type.category) === selectedCategory;
        return matchesSearch && matchesCategory;
    });

    const groupedTypes = filteredTypes.reduce((acc, type) => {
        const category = categoryOf(type.category);
        if (!acc[category]) {
            acc[category] = [];
        }
        acc[category].push(type);
        return acc;
    }, {});

    const getCategoryLabel = (category) => {
        const labels = {
            leads: "Leads e Simulações",
            proposals: "Propostas",
            financing: "Financiamentos",
            real_estate: "Imobiliário",
            policies: "Apólices",
            commissions: "Comissões",
            academy: "Academia",
            reminders: "Lembretes",
            system: "Sistema",
            general: "Geral",
        };
        return labels[category] || category;
    };

    return (
        <>
            <Head title="Configurações de Email" />
            <AuthenticatedLayout
                user={auth.user}
                news={true}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Configurações de Email e Notificações
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                        <div className="mb-6">
                            <div className="flex flex-wrap items-center justify-between gap-3 mb-4">
                                <h1 className="text-3xl font-bold text-primary">
                                    Configurações de Email e Notificações
                                </h1>
                                {whatsAppBadge}
                            </div>
                            <p className="text-neutral-700">
                                Configure quais emails são enviados e para quem. Pode configurar por funções, emails
                                específicos ou utilizadores relacionados (ex: criador da proposta).
                            </p>
                        </div>

                        {/* Search and Filter */}
                        <div className="bg-white rounded-lg shadow-sm p-4 mb-6">
                            <div className="flex flex-col md:flex-row gap-4">
                                <div className="flex-1">
                                    <input
                                        type="text"
                                        placeholder="Pesquisar emails..."
                                        value={searchTerm}
                                        onChange={(e) => setSearchTerm(e.target.value)}
                                        className={cn(fieldClass(), "w-full")}
                                    />
                                </div>
                                <select
                                    value={selectedCategory}
                                    onChange={(e) => setSelectedCategory(e.target.value)}
                                    className={cn(fieldClass(), "pr-10 md:w-64")}
                                >
                                    <option value="all">Todas as Categorias</option>
                                    {[...new Set(categories.map(categoryOf))].map((cat) => (
                                        <option key={cat} value={cat}>
                                            {getCategoryLabel(cat)}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        {/* Email Settings List */}
                        <div className="space-y-4">
                            {Object.keys(groupedTypes).map((category) => (
                                <div key={category} className="bg-white rounded-lg shadow-sm overflow-hidden">
                                    <Button variant="dark" size="lg" className="w-full rounded-none text-left flex justify-between disabled:cursor-default disabled:opacity-100"
                                        onClick={() => toggleCategory(category)}
                                        disabled={filtering}
                                    >
                                        <span>{getCategoryLabel(category)}</span>
                                        {!filtering && <span>{isCategoryOpen(expanded, category, filtering) ? "−" : "+"}</span>}
                                    </Button>

                                    {isCategoryOpen(expanded, category, filtering) && (
                                        <div className="p-6 space-y-6">
                                            {groupedTypes[category].map((type) => {
                                                const financeAlert = type.key === "mida_finance_alert";
                                                const setting = settings[type.id] || {};
                                                // LF-100188: o link de definir password é pessoal — sem cópias.
                                                const noCopies = type.allows_copies === false;
                                                // LF-1526: o relatório leva as FINEs; o consultor só por
                                                // opção própria (include_assigned), não pelo campo.
                                                const consultantByOption = type.key === "client_report_sent";
                                                return (
                                                    <div
                                                        key={type.id}
                                                        className="border-2 border-neutral-100 rounded-lg p-6 hover:border-primary transition-colors"
                                                    >
                                                        <div className="flex items-start justify-between mb-4">
                                                            <div className="flex-1">
                                                                <div className="flex items-center gap-3 mb-2">
                                                                    <h3 className="text-xl font-bold text-primary">
                                                                        {type.name}
                                                                    </h3>
                                                                    {type.is_client_facing && (
                                                                        <span
                                                                            className="px-2 py-0.5 text-xs font-semibold rounded-full bg-amber-100 text-amber-800"
                                                                            title="O destinatário principal é o email do cliente/candidato/formando, definido pelo processo. Não pode ser retirado."
                                                                        >
                                                                            Enviada ao cliente
                                                                        </span>
                                                                    )}
                                                                    <label className={`relative inline-flex items-center ${financeAlert ? "cursor-not-allowed opacity-60" : "cursor-pointer"}`}>
                                                                        <input
                                                                            type="checkbox"
                                                                            disabled={financeAlert}
                                                                            checked={!financeAlert && (setting.is_enabled || false)}
                                                                            onChange={(e) => {
                                                                                updateSetting(
                                                                                    type.id,
                                                                                    "is_enabled",
                                                                                    e.target.checked
                                                                                );
                                                                                if (e.target.checked) {
                                                                                    setExpanded((prev) => openType(prev, type.id));
                                                                                }
                                                                            }}
                                                                            className="sr-only peer"
                                                                        />
                                                                        <div className="w-11 h-6 bg-neutral-100 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-primary/20 rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-neutral-200 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-primary"></div>
                                                                        <span className="ml-3 text-sm font-medium text-neutral-800">
                                                                            {!financeAlert && setting.is_enabled ? "Ativo" : "Inativo"}
                                                                        </span>
                                                                    </label>
                                                                </div>
                                                                <p className="text-neutral-700 text-sm">{type.description}</p>
                                                            </div>
                                                            <div className="flex gap-2 ml-4">
                                                                {!financeAlert && setting.is_enabled && !filtering && (
                                                                    <SecondaryButton
                                                                        onClick={() => toggleTypeBox(type.id)}
                                                                        aria-expanded={isTypeOpen(expanded, type.id, filtering)}
                                                                        className="text-xs"
                                                                    >
                                                                        {isTypeOpen(expanded, type.id, filtering) ? "Esconder destinatários" : "Destinatários"}
                                                                    </SecondaryButton>
                                                                )}
                                                                {!financeAlert && <SecondaryButton
                                                                    onClick={() => sendTestEmail(type.id)}
                                                                    disabled={sendingTest[type.id]}
                                                                >
                                                                    {sendingTest[type.id] ? "A enviar..." : "Testar Email"}
                                                                </SecondaryButton>}
                                                                {!financeAlert && <SecondaryButton
                                                                    onClick={() => openTestModal(type)}
                                                                    disabled={sendingTest[type.id]}
                                                                    className="text-xs"
                                                                >
                                                                    {sendingTest[type.id] ? "A enviar..." : "Testar Email (customizado)"}
                                                                </SecondaryButton>}
                                                                {financeAlert && <span className="px-3 py-2 text-xs text-amber-700">A aguardar aprovação operacional</span>}
                                                            </div>
                                                        </div>

                                                        {!financeAlert && setting.is_enabled && isTypeOpen(expanded, type.id, filtering) && (
                                                            <div className="mt-4 space-y-4 border-t pt-4">
                                                                {/* LF-100152: linha gravada sem o cliente (antes desta correcção) */}
                                                                {type.is_client_facing &&
                                                                    originalSettings[type.id] &&
                                                                    !reachesFormEmail(
                                                                        originalSettings[type.id].recipient_type,
                                                                        originalSettings[type.id].user_related_field
                                                                    ) && (
                                                                    <div className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                                                                        <p className="font-semibold">A configuração gravada não incluía o cliente.</p>
                                                                        <p className="mt-1">
                                                                            Foi corrigida neste ecrã (o email do cliente voltou a ser o destinatário; funções e
                                                                            emails gravados ficam como cópias internas). Guarde as alterações para a aplicar.
                                                                            Até lá o sistema continua a enviar ao cliente e regista um aviso no log.
                                                                        </p>
                                                                    </div>
                                                                )}

                                                                {/* Canal de Envio — LF-152. Só nos tipos que TÊM um
                                                                    template WhatsApp aprovado: nos outros o envio
                                                                    nunca é sequer tentado, e oferecer a opção
                                                                    prometia um canal que não existe.

                                                                    Duas opções, não três. O EmailNotificationService
                                                                    não lê esta coluna, por isso o email sai sempre —
                                                                    um "WhatsApp" sozinho comportava-se exatamente
                                                                    como "Email + WhatsApp" e mentia a quem o
                                                                    escolhesse para deixar de enviar emails. */}
                                                                {type.has_whatsapp_template && (
                                                                    <div>
                                                                        <label className="block text-sm font-medium text-neutral-800 mb-2">
                                                                            Canal de Envio
                                                                        </label>
                                                                        <select
                                                                            value={setting.channel === "email" ? "email" : "both"}
                                                                            onChange={(e) => {
                                                                                updateSetting(
                                                                                    type.id,
                                                                                    "channel",
                                                                                    e.target.value
                                                                                );
                                                                            }}
                                                                            className={cn(fieldClass(), "pr-10 w-full")}
                                                                        >
                                                                            <option value="email">Email</option>
                                                                            <option value="both">Email + WhatsApp</option>
                                                                        </select>
                                                                        {setting.channel !== "email" && (
                                                                            <p className="mt-1 text-xs text-neutral-600">
                                                                                O WhatsApp é enviado além do email, e só a clientes com consentimento, quando o envio por WhatsApp está ligado (no topo desta página, ao lado do título) e configurado.
                                                                                {type.key.startsWith("rgpd_") &&
                                                                                    " No RGPD, só chega por WhatsApp a quem a equipa já registou a autorização no cartão do titular — o cliente só a pode dar ele próprio ao assinar."}
                                                                            </p>
                                                                        )}
                                                                    </div>
                                                                )}

                                                                {/* LF-100188: destinatário principal escolhido pelo envio */}
                                                                {type.fixed_primary_recipient && (
                                                                    <div className="rounded-lg border border-neutral-100 bg-neutral-50 p-3 text-sm text-neutral-800">
                                                                        <p>
                                                                            <span className="font-medium">Destinatário principal (fixo):</span>{" "}
                                                                            {type.fixed_primary_recipient}.
                                                                        </p>
                                                                        <p className="mt-1 text-xs text-neutral-600">
                                                                            {noCopies
                                                                                ? "O email leva um link pessoal para definir a password, por isso não há cópias."
                                                                                : "Os destinatários abaixo recebem uma cópia interna, em email separado."}
                                                                        </p>
                                                                    </div>
                                                                )}

                                                                {!noCopies && (<>
                                                                {/* Recipient Type */}
                                                                <div>
                                                                    <label className="block text-sm font-medium text-neutral-800 mb-2">
                                                                        Tipo de Destinatário
                                                                    </label>
                                                                    <select
                                                                        value={setting.recipient_type || "roles"}
                                                                        onChange={(e) => {
                                                                            updateSetting(
                                                                                type.id,
                                                                                "recipient_type",
                                                                                e.target.value
                                                                            );
                                                                        }}
                                                                        className={cn(fieldClass(), "pr-10 w-full")}
                                                                    >
                                                                        {type.is_client_facing ? (
                                                                            // LF-100152: só as opções que lêem o campo form_email.
                                                                            <>
                                                                                <option value="user_related">Apenas o cliente</option>
                                                                                <option value="mixed">Cliente + cópias internas (Funções + Emails)</option>
                                                                            </>
                                                                        ) : consultantByOption ? (
                                                                            <>
                                                                                <option value="roles">Por Funções</option>
                                                                                <option value="emails">Por Emails Específicos</option>
                                                                                <option value="mixed">Misto (Funções + Emails)</option>
                                                                            </>
                                                                        ) : (
                                                                            <>
                                                                                <option value="roles">Por Funções</option>
                                                                                <option value="emails">Por Emails Específicos</option>
                                                                                <option value="user_related">Por Utilizador Relacionado</option>
                                                                                <option value="mixed">Misto (Funções + Emails + Utilizador)</option>
                                                                            </>
                                                                        )}
                                                                    </select>
                                                                    {type.is_client_facing && (
                                                                        <p className="mt-1 text-xs text-neutral-600">
                                                                            Esta notificação é enviada ao cliente; as funções e emails configurados recebem uma cópia.
                                                                        </p>
                                                                    )}
                                                                </div>

                                                                {/* Roles Selection */}
                                                                {(setting.recipient_type === "roles" ||
                                                                    setting.recipient_type === "mixed") && (
                                                                    <div>
                                                                        <label className="block text-sm font-medium text-neutral-800 mb-2">
                                                                            Funções
                                                                        </label>
                                                                        <div className="flex flex-wrap gap-2">
                                                                            {roles.map((role) => (
                                                                                <label
                                                                                    key={role.name}
                                                                                    className="flex items-center px-3 py-1 border rounded-lg cursor-pointer hover:bg-neutral-50"
                                                                                >
                                                                                    <input
                                                                                        type="checkbox"
                                                                                        checked={
                                                                                            (setting.recipient_roles || []).includes(
                                                                                                role.name
                                                                                            )
                                                                                        }
                                                                                        onChange={() => toggleRecipientRole(type.id, role.name)}
                                                                                        className="mr-2"
                                                                                    />
                                                                                    <span className="text-sm">{role.display_name}</span>
                                                                                </label>
                                                                            ))}
                                                                        </div>
                                                                    </div>
                                                                )}

                                                                {/* Email Addresses */}
                                                                {(setting.recipient_type === "emails" ||
                                                                    setting.recipient_type === "mixed") && (
                                                                    <div>
                                                                        <label className="block text-sm font-medium text-neutral-800 mb-2">
                                                                            Emails Específicos
                                                                        </label>
                                                                        <div className="flex flex-wrap gap-2 mb-2">
                                                                            {(setting.recipient_emails || []).map((email) => (
                                                                                <span
                                                                                    key={email}
                                                                                    className="inline-flex items-center px-3 py-1 bg-primary text-white rounded-lg text-sm"
                                                                                >
                                                                                    {email}
                                                                                    <button
                                                                                        onClick={() => removeRecipientEmail(type.id, email)}
                                                                                        className="ml-2 hover:text-red-200"
                                                                                    >
                                                                                        ×
                                                                                    </button>
                                                                                </span>
                                                                            ))}
                                                                        </div>
                                                                        <button
                                                                            onClick={() => addRecipientEmail(type.id)}
                                                                            className="text-primary hover:text-accent-ink text-sm font-medium"
                                                                        >
                                                                            + Adicionar Email
                                                                        </button>
                                                                    </div>
                                                                )}

                                                                {/* User Related Field — fixo nos tipos que servem o cliente (LF-100152) */}
                                                                {type.is_client_facing ? (
                                                                    <div>
                                                                        <label className="block text-sm font-medium text-neutral-800 mb-2">
                                                                            Campo do Utilizador Relacionado
                                                                        </label>
                                                                        <div className="w-full px-4 py-2 border border-neutral-100 rounded-lg bg-neutral-50 text-neutral-800 flex items-center justify-between">
                                                                            <span>{userRelatedFields.form_email}</span>
                                                                            <span className="text-xs text-neutral-600">fixo</span>
                                                                        </div>
                                                                    </div>
                                                                ) : !consultantByOption && (setting.recipient_type === "user_related" ||
                                                                    setting.recipient_type === "mixed" ||
                                                                    setting.user_related_field === "form_email") && (
                                                                    <div>
                                                                        <label className="block text-sm font-medium text-neutral-800 mb-2">
                                                                            Campo do Utilizador Relacionado
                                                                        </label>
                                                                        <select
                                                                            value={setting.user_related_field || ""}
                                                                            onChange={(e) => {
                                                                                updateSetting(
                                                                                    type.id,
                                                                                    "user_related_field",
                                                                                    e.target.value || null
                                                                                );
                                                                            }}
                                                                            className={cn(fieldClass(), "pr-10 w-full")}
                                                                        >
                                                                            <option value="">Selecione um campo...</option>
                                                                            {Object.entries(userRelatedFields).map(([key, label]) => {
                                                                                // form_email só faz sentido nos tipos que servem o
                                                                                // cliente, e esses têm o campo fixo (acima).
                                                                                if (key === "form_email") {
                                                                                    return null;
                                                                                }
                                                                                return (
                                                                                    <option key={key} value={key}>
                                                                                        {label}
                                                                                    </option>
                                                                                );
                                                                            })}
                                                                        </select>
                                                                    </div>
                                                                )}

                                                                {/* Responsável Hierárquico — só nas notificações de processo (Financiamentos, Propostas, Apólices) */}
                                                                {["financing", "proposals", "policies", "real_estate"].includes(type.category) && (
                                                                    setting.user_related_field === "form_email" ? (
                                                                    <div className="border-t pt-4">
                                                                        <p className="text-xs text-neutral-600 italic">
                                                                            Esta notificação é enviada ao cliente, por isso a opção de incluir o responsável hierárquico não está disponível.
                                                                        </p>
                                                                    </div>
                                                                ) : (
                                                                    <div className="border-t pt-4">
                                                                        <label className="flex items-start gap-3 cursor-pointer">
                                                                            <input
                                                                                type="checkbox"
                                                                                checked={setting.include_supervisor || false}
                                                                                onChange={(e) => {
                                                                                    updateSetting(
                                                                                        type.id,
                                                                                        "include_supervisor",
                                                                                        e.target.checked
                                                                                    );
                                                                                }}
                                                                                className="mt-1"
                                                                            />
                                                                            <span>
                                                                                <span className="block text-sm font-medium text-neutral-800">
                                                                                    Incluir responsável hierárquico
                                                                                </span>
                                                                                <span className="block text-xs text-neutral-600">
                                                                                    Notifica também o superior direto do responsável pelo processo.
                                                                                </span>
                                                                            </span>
                                                                        </label>
                                                                    </div>
                                                                ))}

                                                                {/* Responsável atribuído — só nas notificações de processo */}
                                                                {["financing", "proposals", "policies", "real_estate"].includes(type.category) && setting.user_related_field !== "form_email" && (
                                                                    <div className="border-t pt-4">
                                                                        <label className="flex items-start gap-3 cursor-pointer">
                                                                            <input
                                                                                type="checkbox"
                                                                                checked={setting.include_assigned || false}
                                                                                onChange={(e) => {
                                                                                    updateSetting(
                                                                                        type.id,
                                                                                        "include_assigned",
                                                                                        e.target.checked
                                                                                    );
                                                                                }}
                                                                                className="mt-1"
                                                                            />
                                                                            <span>
                                                                                <span className="block text-sm font-medium text-neutral-800">
                                                                                    {consultantByOption ? "Enviar cópia ao consultor responsável" : "Incluir responsável atribuído"}
                                                                                </span>
                                                                                <span className="block text-xs text-neutral-600">
                                                                                    {consultantByOption
                                                                                        ? "Desligado por omissão: o relatório leva o mapa de simulações e as FINEs. Ligado, o consultor responsável pelo processo (o atribuído, senão quem o criou) recebe uma cópia."
                                                                                        : "Notifica também o utilizador a quem o processo está atribuído."}
                                                                                </span>
                                                                            </span>
                                                                        </label>
                                                                    </div>
                                                                )}
                                                                </>)}


                                                                {/* LF-1462 — o email da mensagem de WhatsApp do cliente pode
                                                                    ser desligado, ficando só o sino. Só este tipo lê o campo. */}
                                                                {(type.key === "whatsapp_client_replied" || type.key === "mailbox_new_email") && (
                                                                    <div className="border-t pt-4">
                                                                        <label className="flex items-start gap-3 cursor-pointer">
                                                                            <input
                                                                                type="checkbox"
                                                                                checked={setting.mail_enabled !== false}
                                                                                onChange={(e) => {
                                                                                    updateSetting(type.id, "mail_enabled", e.target.checked);
                                                                                }}
                                                                                className="mt-1"
                                                                            />
                                                                            <span>
                                                                                <span className="block text-sm font-medium text-neutral-800">
                                                                                    Enviar também por email
                                                                                </span>
                                                                                <span className="block text-xs text-neutral-600">
                                                                                    {type.key === "mailbox_new_email"
                                                                                        ? "Desligado (por omissão), o aviso de email novo só aparece no sino da própria gestora (remetente e assunto, nunca o texto). Ligado, recebe também um email com o resumo de cada leitura da caixa. Com o tipo desligado não sai nada."
                                                                                        : "Desligado, o aviso só aparece no sino (sem o texto do cliente). Com o tipo desligado não sai nada, nem sino nem email. Só utilizadores com acesso ao processo recebem este aviso: emails específicos sem utilizador com acesso são ignorados."}
                                                                                </span>
                                                                            </span>
                                                                        </label>
                                                                    </div>
                                                                )}

                                                                {/* LF-1468 — push para a app móvel (OneSignal), por tipo. Só
                                                                    chega a utilizadores da plataforma com a app instalada e
                                                                    só sai em produção. Hidden on fixed-recipient types:
                                                                    their direct sends never push (LF-100188). */}
                                                                {!type.fixed_primary_recipient && (
                                                                <div className="border-t pt-4">
                                                                    <label className="flex items-start gap-3 cursor-pointer">
                                                                        <input
                                                                            type="checkbox"
                                                                            checked={setting.push_enabled === true}
                                                                            onChange={(e) => {
                                                                                updateSetting(type.id, "push_enabled", e.target.checked);
                                                                            }}
                                                                            className="mt-1"
                                                                        />
                                                                        <span>
                                                                            <span className="block text-sm font-medium text-neutral-700">
                                                                                Push (app móvel)
                                                                            </span>
                                                                            <span className="block text-xs text-neutral-500">
                                                                                Envia também uma notificação para o telemóvel dos utilizadores da plataforma que têm a app instalada. Só o tipo de aviso e o número do processo, nunca dados do cliente. Emails externos não recebem push.
                                                                            </span>
                                                                        </span>
                                                                    </label>
                                                                </div>
                                                                )}

                                                                {/* LF-100473 — Gestora de Crédito atribuída ao processo (só financiamentos) */}
                                                                {!noCopies && type.category === "financing" && !/lead|^rgpd_consent_|^credit_simulation_sent$|^mailbox_/.test(type.key) && setting.user_related_field !== "form_email" && (
                                                                    <div className="border-t pt-4">
                                                                        <label className="flex items-start gap-3 cursor-pointer">
                                                                            <input
                                                                                type="checkbox"
                                                                                checked={setting.include_credit_manager || false}
                                                                                onChange={(e) => {
                                                                                    updateSetting(
                                                                                        type.id,
                                                                                        "include_credit_manager",
                                                                                        e.target.checked
                                                                                    );
                                                                                }}
                                                                                className="mt-1"
                                                                            />
                                                                            <span>
                                                                                <span className="block text-sm font-medium text-neutral-800">
                                                                                    Gestora de Crédito atribuída ao processo
                                                                                </span>
                                                                                <span className="block text-xs text-neutral-600">
                                                                                    Notifica também a Gestora de Crédito atribuída ao processo, além dos destinatários acima.
                                                                                </span>
                                                                            </span>
                                                                        </label>
                                                                    </div>
                                                                )}
                                                            </div>
                                                        )}
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>

                        {Object.keys(groupedTypes).length === 0 && (
                            <div className="bg-white rounded-lg shadow-sm p-12 text-center">
                                <p className="text-neutral-600 text-lg">
                                    Nenhum tipo de email encontrado com os filtros selecionados.
                                </p>
                            </div>
                        )}
                    </div>
                </div>

                {/* Fixed Save Button at Bottom */}
                {hasChanges && (
                    <div
                        className="fixed lf-lift-above-cookies left-0 right-0 bg-white border-t border-neutral-100 shadow-lg z-50"
                        // Colada ao fundo (base 0); a regra soma-lhe a altura do aviso de cookies.
                        style={{ "--lf-lift-base": "0px" }}
                    >
                        <div className="max-w-7xl mx-auto px-6 py-4 flex items-center justify-between">
                            <div>
                                <p className="text-sm font-medium text-neutral-800">
                                    Tem alterações não guardadas
                                </p>
                                <p className="text-xs text-neutral-600">
                                    Não se esqueça de guardar as suas alterações
                                </p>
                            </div>
                            <div className="flex gap-3">
                                <SecondaryButton
                                    onClick={() => {
                                        // Reset to original settings. LF-100152: numa linha
                                        // gravada sem o cliente (anterior à correcção) o
                                        // original é «só funções»; repô-lo tal e qual deixava
                                        // o <select> restrito sem valor e a gravação seguinte
                                        // de qualquer outro tipo recusada por esta linha.
                                        setSettings(
                                            keepClientRecipients(
                                                JSON.parse(JSON.stringify(originalSettings)),
                                                notificationTypes
                                            )
                                        );
                                        setHasChanges(false);
                                    }}
                                    disabled={saving}
                                >
                                    Cancelar
                                </SecondaryButton>
                                <PrimaryButton
                                    onClick={saveAllChanges}
                                    disabled={saving}
                                >
                                    {saving ? "A guardar..." : "Guardar Todas as Configurações"}
                                </PrimaryButton>
                            </div>
                        </div>
                    </div>
                )}
                {whatsAppModal}

                <Modal show={testModal.open} onClose={closeTestModal} maxWidth="md">
                    <div className="p-6 space-y-4">
                        <h2 className="text-lg font-semibold text-neutral-900">
                            Enviar email de teste
                        </h2>
                        <p className="text-sm text-neutral-700">
                            O email será enviado para o endereço indicado, com dados de exemplo.
                        </p>

                        {TEST_VARIANTS[testModal.typeKey] && (
                            <SelectInput
                                title="Variante"
                                value={testModal.variant}
                                onChange={(e) =>
                                    setTestModal((prev) => ({ ...prev, variant: e.target.value }))
                                }
                            >
                                {TEST_VARIANTS[testModal.typeKey].map((v) => (
                                    <option key={v.value} value={v.value}>
                                        {v.label}
                                    </option>
                                ))}
                            </SelectInput>
                        )}

                        <TextInput
                            title="Email de destino"
                            type="email"
                            value={testModal.email}
                            onChange={(e) =>
                                setTestModal((prev) => ({ ...prev, email: e.target.value }))
                            }
                            placeholder="nome@exemplo.pt"
                            className="px-4 py-3"
                        />

                        <div className="flex justify-end gap-2 pt-2">
                            <SecondaryButton
                                onClick={closeTestModal}
                                disabled={sendingTest[testModal.typeId]}
                            >
                                Cancelar
                            </SecondaryButton>
                            <PrimaryButton
                                onClick={submitTestEmailCustom}
                                disabled={sendingTest[testModal.typeId]}
                            >
                                {sendingTest[testModal.typeId] ? "A enviar..." : "Enviar teste"}
                            </PrimaryButton>
                        </div>
                    </div>
                </Modal>

                <Modal
                    show={addEmailModal.open}
                    onClose={closeAddEmailModal}
                    maxWidth="md"
                    labelledBy="email-settings-add-email-title"
                >
                    <form
                        className="p-6 space-y-4"
                        noValidate
                        onSubmit={(e) => {
                            e.preventDefault();
                            submitAddEmail();
                        }}
                    >
                        <h2 id="email-settings-add-email-title" className="text-lg font-semibold text-neutral-900">
                            Adicionar email
                        </h2>
                        <p className="text-sm text-neutral-700">
                            Este endereço passa a receber este email. A alteração só fica gravada depois de
                            carregar em «Guardar Todas as Configurações».
                        </p>

                        <TextInput
                            title="Endereço de email"
                            type="email"
                            value={addEmailModal.email}
                            onChange={(e) =>
                                setAddEmailModal((prev) => ({ ...prev, email: e.target.value, error: null }))
                            }
                            errorMessage={addEmailModal.error}
                            placeholder="nome@exemplo.pt"
                            className="px-4 py-3"
                            autoFocus
                            data-autofocus
                        />

                        <div className="flex justify-end gap-2 pt-2">
                            <SecondaryButton type="button" onClick={closeAddEmailModal}>
                                Cancelar
                            </SecondaryButton>
                            <PrimaryButton type="submit">Adicionar</PrimaryButton>
                        </div>
                    </form>
                </Modal>
            </AuthenticatedLayout>
        </>
    );
}

