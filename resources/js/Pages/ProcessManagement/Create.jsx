import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router, useForm } from "@inertiajs/react";
import { FaArrowLeft, FaSpinner, FaSearch } from "react-icons/fa";
import PrimaryButton from "@/Components/PrimaryButton";
import TextInput from "@/Components/TextInput";
import DateInput from "@/Components/DateInput";
import InputError from "@/Components/InputError";
import { useState, useMemo } from "react";
import { matchesPersonQuery } from "@/lib/personSearch";
import { financingTypesFor, isCompanyFinancingType } from "@/lib/financingTypes";
// LF-1374 — a navegação da área de crédito leva consigo o estreitamento do URL atual.
import { creditRoute } from "@/lib/creditListScope";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import { enterDoesNotSubmit } from "@/lib/enterDoesNotSubmit";

export default function Create({ auth, users = [], canCreateProcesso = false, pausedFinancingTypes = [] }) {
    const [searchQuery, setSearchQuery] = useState("");
    const [hasSecondHolder, setHasSecondHolder] = useState(false);
    const { data, setData, post, processing, errors } = useForm({
        creator_id: null,
        requested_capital: "",
        client_name: "",
        client_birth_date: "",
        client_email: "",
        client_phone: "",
        priority: "media",
        financing_type: "",
        down_payment: "",
        acquisition_value: "",
        notes: "",
        has_second_holder: false,
        second_holder_name: "",
        second_holder_birth_date: "",
        second_holder_email: "",
        second_holder_phone: "",
        // LF-1494 — company credit: the company and the managing partners after
        // the first (the first one uses the client_* fields).
        company_name: "",
        company_nif: "",
        company_email: "",
        partners: [],
    });

    // The company type is only offered to the credit-management roles (the
    // server refuses it to everyone else). A company process has no «2º
    // Titular»: it has its managing partners, as many as the company has.
    const userRole = (auth?.user?.roles || []).map((r) => (typeof r === "string" ? r : r?.name))[0] ?? null;
    const typeOptions = financingTypesFor({ role: userRole });
    const isCompany = isCompanyFinancingType(data.financing_type);
    const emptyPartner = { name: "", birth_date: "", email: "", phone: "" };
    const setPartner = (index, field, value) =>
        setData("partners", data.partners.map((p, i) => (i === index ? { ...p, [field]: value } : p)));
    const addPartner = () => setData("partners", [...data.partners, { ...emptyPartner }]);
    const removePartner = (index) => setData("partners", data.partners.filter((_, i) => i !== index));

    // Switching between a private and a company type never drops a person: the
    // 2º titular becomes managing partner 2, and back again. Partner 1 already
    // shares the client_* fields.
    const changeFinancingType = (value) => {
        const toCompany = isCompanyFinancingType(value);
        if (toCompany === isCompany) {
            setData("financing_type", value);
            return;
        }
        if (toCompany) {
            const second = { name: data.second_holder_name, birth_date: data.second_holder_birth_date, email: data.second_holder_email, phone: data.second_holder_phone };
            const hasSecond = hasSecondHolder && Object.values(second).some((v) => v);
            setHasSecondHolder(false);
            setData((d) => ({
                ...d,
                financing_type: value,
                has_second_holder: false,
                second_holder_name: "", second_holder_birth_date: "", second_holder_email: "", second_holder_phone: "",
                partners: hasSecond ? [second, ...d.partners] : d.partners,
            }));
            return;
        }
        const [first, ...rest] = data.partners;
        if (first && !hasSecondHolder) {
            setHasSecondHolder(true);
            setData((d) => ({
                ...d,
                financing_type: value,
                has_second_holder: true,
                second_holder_name: first.name, second_holder_birth_date: first.birth_date,
                second_holder_email: first.email, second_holder_phone: first.phone,
                // The others stay in the form state (not sent for a private type)
                // and come back if the company type is chosen again.
                partners: rest,
            }));
            return;
        }
        setData("financing_type", value);
    };

    // Filter users based on search query
    const filteredUsers = useMemo(() => {
        if (!users || users.length === 0) {
            return [];
        }
        if (!searchQuery.trim()) {
            return users;
        }
        return users.filter(user => matchesPersonQuery(user, searchQuery));
    }, [users, searchQuery]);

    const submit = (e) => {
        e.preventDefault();
        post(route('process.store'), {
            onSuccess: () => {
                // Redirect handled by backend
            },
        });
    };

    // Sub-blocks as JSX values (not inline components), so the inputs keep
    // their focus on every keystroke.
    const partnerBlock = (index, values, onChange, errorKey, onRemove) => (
        <div key={index} className="rounded-xl border border-neutral-200 p-4 sm:p-5 space-y-4">
            <div className="flex items-center justify-between gap-4">
                <h4 className="font-bold text-neutral-800">Sócio-gerente {index + 1}</h4>
                {onRemove && (
                    <button
                        type="button"
                        onClick={onRemove}
                        className="text-sm font-semibold text-red-600 hover:text-red-700 underline"
                    >
                        Remover
                    </button>
                )}
            </div>
            <div>
                <label htmlFor={`partner-${index}-name`} className="block text-sm font-bold text-neutral-700 mb-2">Nome *</label>
                <TextInput id={`partner-${index}-name`} type="text" value={values.name} onChange={(e) => onChange("name", e.target.value)} className="w-full" required />
                <InputError message={errorKey("name")} />
            </div>
            <div>
                <label htmlFor={`partner-${index}-birth_date`} className="block text-sm font-bold text-neutral-700 mb-2">Data de Nascimento *</label>
                <DateInput
                    id={`partner-${index}-birth_date`}
                    name={`partner_${index}_birth_date`}
                    value={values.birth_date}
                    onChange={(e) => onChange("birth_date", e.target.value)}
                    max={new Date().toISOString().split("T")[0]}
                    className="w-full"
                    required
                />
                <InputError message={errorKey("birth_date")} />
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label htmlFor={`partner-${index}-phone`} className="block text-sm font-bold text-neutral-700 mb-2">Telefone *</label>
                    <TextInput id={`partner-${index}-phone`} type="text" value={values.phone} onChange={(e) => onChange("phone", e.target.value)} className="w-full" required />
                    <InputError message={errorKey("phone")} />
                </div>
                <div>
                    <label htmlFor={`partner-${index}-email`} className="block text-sm font-bold text-neutral-700 mb-2">Email * <span className="font-normal text-neutral-500">(recebe o pedido de RGPD)</span></label>
                    <TextInput id={`partner-${index}-email`} type="email" value={values.email} onChange={(e) => onChange("email", e.target.value)} className="w-full" required />
                    <InputError message={errorKey("email")} />
                </div>
            </div>
        </div>
    );

    const companySections = (
        <>
            <div>
                <h3 className="text-primary font-bold text-lg mb-4">Empresa</h3>
                <div className="space-y-4">
                    <div>
                        <label htmlFor="company_name" className="block text-sm font-bold text-neutral-700 mb-2">Nome da Empresa *</label>
                        <TextInput id="company_name" type="text" value={data.company_name} onChange={(e) => setData("company_name", e.target.value)} className="w-full" required />
                        <InputError message={errors.company_name} />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label htmlFor="company_nif" className="block text-sm font-bold text-neutral-700 mb-2">NIF da Empresa *</label>
                            <TextInput
                                id="company_nif"
                                type="text"
                                inputMode="numeric"
                                maxLength={9}
                                value={data.company_nif}
                                onChange={(e) => setData("company_nif", e.target.value.replace(/\D/g, "").slice(0, 9))}
                                className="w-full"
                                required
                            />
                            <InputError message={errors.company_nif} />
                        </div>
                        <div>
                            <label htmlFor="company_email" className="block text-sm font-bold text-neutral-700 mb-2">Email da Empresa *</label>
                            <TextInput id="company_email" type="email" value={data.company_email} onChange={(e) => setData("company_email", e.target.value)} className="w-full" required />
                            <InputError message={errors.company_email} />
                        </div>
                    </div>
                </div>
            </div>

            <div>
                <h3 className="text-primary font-bold text-lg mb-1">Sócios-gerentes</h3>
                <p className="text-sm text-neutral-600 mb-4">
                    Quem assina o RGPD em nome da empresa. Cada sócio-gerente recebe o pedido no seu email, com os
                    dados da empresa; o RGPD do processo fica completo quando todos assinarem.
                </p>
                <div className="space-y-4">
                    {partnerBlock(
                        0,
                        { name: data.client_name, birth_date: data.client_birth_date, email: data.client_email, phone: data.client_phone },
                        (field, value) => setData(field === "birth_date" ? "client_birth_date" : `client_${field}`, value),
                        (field) => errors[field === "birth_date" ? "client_birth_date" : `client_${field}`],
                        null,
                    )}
                    {data.partners.map((partner, i) =>
                        partnerBlock(
                            i + 1,
                            partner,
                            (field, value) => setPartner(i, field, value),
                            (field) => errors[`partners.${i}.${field}`],
                            () => removePartner(i),
                        ),
                    )}
                    <button
                        type="button"
                        onClick={addPartner}
                        className="w-full sm:w-auto rounded-full border-2 border-dashed border-accent px-5 py-2 text-sm font-bold text-accent hover:bg-accent/10 transition-colors"
                    >
                        + Adicionar sócio-gerente
                    </button>
                </div>
            </div>
        </>
    );

    return (
        <AuthenticatedLayout
            bgColor="bg-secondary"
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                    Criar Novo Processo de Crédito
                </h2>
            }
        >
            <Head title="Criar Novo Processo de Crédito" />
            <div className="pt-6 sm:pt-8 md:pt-12 px-2 sm:px-6 md:px-12 lg:px-20 xl:px-40 bg-secondary min-h-screen">
                {/* Header Section */}
                <section className="mb-6">
                    <button
                        onClick={() => router.visit(creditRoute('processes'))}
                        className="flex items-center gap-2 text-primary hover:text-primary/80 transition-colors mb-4"
                    >
                        <FaArrowLeft />
                        <span>Voltar</span>
                    </button>
                    <h1 className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-primary">
                        CRIAR NOVO PROCESSO DE CRÉDITO
                    </h1>
                </section>

                {/* Form Section */}
                <section className="bg-white rounded-2xl p-6 sm:p-8 shadow-sm max-w-4xl mx-auto">
                    {/* LF-1723 — só o botão «Criar Processo» cria o processo; Enter num campo não. */}
                    <form onSubmit={submit} onKeyDown={enterDoesNotSubmit} className="space-y-6">
                        {(errors.error || errors.general) && (
                            <div className="rounded-lg bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-800" role="alert">
                                <p className="font-medium">Não foi possível criar o processo</p>
                                <p className="mt-1">{errors.error || errors.general}</p>
                            </div>
                        )}
                        {/* Agent Association Section — only for users who can create
                            processes AND who actually have agents to pick from. An empty
                            picker ("Não há agentes disponíveis") is noise: the process is
                            simply created in their own name. */}
                        {canCreateProcesso && users.length > 0 && (
                            <div>
                                <h3 className="text-primary font-bold text-lg mb-4">Associar Agente</h3>
                                <p className="text-sm text-neutral-700 mb-4">
                                    Opcionalmente, pode associar este processo a um agente. Se não selecionar nenhum agente, o processo será associado a si.
                                </p>
                                <div className="space-y-4">
                                    {/* Search Input */}
                                    <div>
                                        <div className="flex items-center rounded-full bg-white px-4 py-2 border border-neutral-200 focus-within:border-primary focus-within:ring-2 focus-within:ring-primary/20">
                                            <input
                                                type="text"
                                                className="flex-1 bg-transparent border-none outline-none text-neutral-900 placeholder-neutral-600 focus:outline-none focus:ring-0"
                                                placeholder="Pesquisar por nome ou email..."
                                                value={searchQuery}
                                                onChange={(e) => setSearchQuery(e.target.value)}
                                            />
                                            <FaSearch className="w-4 h-4 text-accent-ink" />
                                        </div>
                                    </div>

                                    {/* Users List */}
                                    <div className="max-h-64 overflow-y-auto border border-neutral-100 rounded-lg p-4">
                                        {users.length > 0 ? (
                                            <>
                                                <div className="mb-2">
                                                    <label className="flex items-center cursor-pointer hover:bg-neutral-50 p-2 rounded-lg">
                                                        <input
                                                            type="radio"
                                                            name="creator_id"
                                                            value=""
                                                            checked={!data.creator_id}
                                                            onChange={() => setData('creator_id', null)}
                                                            className="mr-3"
                                                        />
                                                        <span className="text-sm font-medium text-neutral-800">
                                                            Sem agente associado (criar em meu nome)
                                                        </span>
                                                    </label>
                                                </div>
                                                {filteredUsers.length > 0 ? (
                                                    filteredUsers.map((user) => (
                                                        <div key={user.id} className="mb-2">
                                                            <label className="flex items-center cursor-pointer hover:bg-neutral-50 p-2 rounded-lg">
                                                                <input
                                                                    type="radio"
                                                                    name="creator_id"
                                                                    value={user.id}
                                                                    checked={data.creator_id == user.id}
                                                                    onChange={() => setData('creator_id', user.id)}
                                                                    className="mr-3"
                                                                />
                                                                <div>
                                                                    <span className="text-sm font-medium text-neutral-800">
                                                                        {user.name}
                                                                    </span>
                                                                    {user.email && (
                                                                        <span className="text-xs text-neutral-600 ml-2">
                                                                            ({user.email})
                                                                        </span>
                                                                    )}
                                                                </div>
                                                            </label>
                                                        </div>
                                                    ))
                                                ) : searchQuery.trim() ? (
                                                    <p className="text-neutral-600 text-sm text-center py-4">
                                                        Nenhum utilizador encontrado com "{searchQuery}".
                                                    </p>
                                                ) : null}
                                            </>
                                        ) : (
                                            <p className="text-neutral-600 text-sm text-center py-4">
                                                Não há agentes disponíveis no sistema.
                                            </p>
                                        )}
                                    </div>
                                    <InputError message={errors.creator_id} />
                                </div>
                            </div>
                        )}

                        {/* Financing type first: it decides which people the form asks
                            for (client + 2º titular, or company + managing partners). */}
                        <div>
                            <h3 className="text-primary font-bold text-lg mb-4">Tipo de Financiamento</h3>
                            <select
                                id="financing_type"
                                aria-label="Tipo de Financiamento"
                                value={data.financing_type}
                                onChange={(e) => changeFinancingType(e.target.value)}
                                className="w-full px-4 py-2 border border-neutral-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary focus:border-primary"
                            >
                                <option value="">— Selecionar —</option>
                                {typeOptions.map((t) => (
                                    <option key={t.value} value={t.value}>{t.label}</option>
                                ))}
                            </select>
                            <InputError message={errors.financing_type} />
                            {isCompany && (
                                <p className="mt-2 text-xs text-neutral-600">
                                    Crédito a empresa: preenche abaixo os dados da empresa e os sócios-gerentes.
                                    Cada sócio-gerente recebe o seu pedido de RGPD.
                                </p>
                            )}
                            {data.financing_type && pausedFinancingTypes.includes(data.financing_type) && (
                                <p className="mt-2 text-xs text-amber-700">
                                    O pedido de documentos deste tipo está em pausa (Administração → Documentos Exigidos):
                                    nada é pedido ao cliente até a lista ser publicada.
                                </p>
                            )}
                        </div>

                        {isCompany && companySections}

                        {/* Client Information — on a company process the client is the
                            company and these fields become managing partner 1, above. */}
                        {!isCompany && (
                        <div>
                            <h3 className="text-primary font-bold text-lg mb-4">Informações do Cliente</h3>
                            <div className="space-y-4">
                                <div>
                                    <label className="block text-sm font-bold text-neutral-800 mb-2">
                                        Nome do Cliente *
                                    </label>
                                    <TextInput
                                        type="text"
                                        value={data.client_name}
                                        onChange={(e) => setData('client_name', e.target.value)}
                                        className="w-full"
                                        required
                                    />
                                    <InputError message={errors.client_name} />
                                </div>

                                <div>
                                    <label className="block text-sm font-bold text-neutral-800 mb-2">
                                        Data de Nascimento *
                                    </label>
                                    <DateInput
                                        name="client_birth_date"
                                        value={data.client_birth_date}
                                        onChange={(e) => setData('client_birth_date', e.target.value)}
                                        max={new Date().toISOString().split('T')[0]}
                                        className="w-full"
                                        required
                                    />
                                    <InputError message={errors.client_birth_date} />
                                </div>

                                <div>
                                    <label className="block text-sm font-bold text-neutral-800 mb-2">
                                        Email *
                                    </label>
                                    <TextInput
                                        type="email"
                                        value={data.client_email}
                                        onChange={(e) => setData('client_email', e.target.value)}
                                        className="w-full"
                                        required
                                    />
                                    <InputError message={errors.client_email} />
                                </div>

                                <div>
                                    <label className="block text-sm font-bold text-neutral-800 mb-2">
                                        Telefone *
                                    </label>
                                    <TextInput
                                        type="text"
                                        value={data.client_phone}
                                        onChange={(e) => setData('client_phone', e.target.value)}
                                        className="w-full"
                                        required
                                    />
                                    <InputError message={errors.client_phone} />
                                </div>
                            </div>
                        </div>
                        )}

                        {/* Funding Information */}
                        <div>
                            <h3 className="text-primary font-bold text-lg mb-4">Informações do Financiamento</h3>
                            <div className="space-y-4">
                                <div>
                                    <label className="block text-sm font-bold text-neutral-800 mb-2">
                                        Capital Requisitado (€) *
                                    </label>
                                    <TextInput
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        value={data.requested_capital}
                                        onChange={(e) => setData('requested_capital', e.target.value)}
                                        className="w-full"
                                        required
                                    />
                                    <InputError message={errors.requested_capital} />
                                </div>

                                <div>
                                    <label className="block text-sm font-bold text-neutral-800 mb-2">
                                        Prioridade
                                    </label>
                                    <select
                                        value={data.priority}
                                        onChange={(e) => setData('priority', e.target.value)}
                                        className={cn(fieldClass(), "pr-10 w-full")}
                                    >
                                        <option value="alta">Alta</option>
                                        <option value="media">Média</option>
                                        <option value="baixa">Baixa</option>
                                    </select>
                                    <InputError message={errors.priority} />
                                </div>

                                <div>
                                    <label className="block text-sm font-bold text-neutral-800 mb-2">
                                        Valor de Entrada (€)
                                    </label>
                                    <TextInput
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        value={data.down_payment}
                                        onChange={(e) => {
                                            let value = e.target.value;
                                            // Limit to 2 decimal places
                                            if (value.includes('.')) {
                                                const parts = value.split('.');
                                                if (parts[1] && parts[1].length > 2) {
                                                    value = parts[0] + '.' + parts[1].substring(0, 2);
                                                }
                                            }
                                            setData('down_payment', value);
                                        }}
                                        className="w-full"
                                    />
                                    <InputError message={errors.down_payment} />
                                </div>

                                <div>
                                    <label className="block text-sm font-bold text-neutral-800 mb-2">
                                        Valor de Aquisição (€)
                                    </label>
                                    <TextInput
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        value={data.acquisition_value}
                                        onChange={(e) => {
                                            let value = e.target.value;
                                            // Limit to 2 decimal places
                                            if (value.includes('.')) {
                                                const parts = value.split('.');
                                                if (parts[1] && parts[1].length > 2) {
                                                    value = parts[0] + '.' + parts[1].substring(0, 2);
                                                }
                                            }
                                            setData('acquisition_value', value);
                                        }}
                                        className="w-full"
                                    />
                                    <InputError message={errors.acquisition_value} />
                                </div>

                                <div>
                                    <label className="block text-sm font-bold text-neutral-800 mb-2">
                                        Notas sobre o processo
                                    </label>
                                    <textarea
                                        value={data.notes}
                                        onChange={(e) => setData('notes', e.target.value)}
                                        rows={4}
                                        className={cn(fieldClass({ multiline: true }), "w-full resize-none")}
                                    />
                                    <InputError message={errors.notes} />
                                </div>
                            </div>
                        </div>

                        {/* 2nd Titular Section */}
                        {!isCompany && (
                        <div>
                            <h3 className="text-primary font-bold text-lg mb-4">2º Titular</h3>
                            <div className="space-y-4">
                                <div>
                                    <label className="flex items-center cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={hasSecondHolder}
                                            onChange={(e) => {
                                                const checked = e.target.checked;
                                                setHasSecondHolder(checked);
                                                setData('has_second_holder', checked);
                                                if (!checked) {
                                                    // Clear fields when unchecked
                                                setData('second_holder_name', '');
                                                setData('second_holder_birth_date', '');
                                                setData('second_holder_email', '');
                                                setData('second_holder_phone', '');
                                                }
                                            }}
                                            className="mr-2 w-4 h-4 text-primary border-neutral-200 rounded-none focus:ring-primary"
                                        />
                                        <span className="text-sm font-medium text-neutral-800">
                                            Tem 2º Titular
                                        </span>
                                    </label>
                                    <InputError message={errors.has_second_holder} />
                                </div>

                                {hasSecondHolder && (
                                    <div className="space-y-4 pl-6 border-l-2 border-neutral-100">
                                        <div>
                                            <label className="block text-sm font-bold text-neutral-800 mb-2">
                                                Nome do 2º Titular *
                                            </label>
                                            <TextInput
                                                type="text"
                                                value={data.second_holder_name}
                                                onChange={(e) => setData('second_holder_name', e.target.value)}
                                                className="w-full"
                                                required={hasSecondHolder}
                                            />
                                            <InputError message={errors.second_holder_name} />
                                        </div>

                                        <div>
                                            <label className="block text-sm font-bold text-neutral-800 mb-2">
                                                Data de Nascimento do 2º Titular *
                                            </label>
                                            <DateInput
                                                name="second_holder_birth_date"
                                                value={data.second_holder_birth_date}
                                                onChange={(e) => setData('second_holder_birth_date', e.target.value)}
                                                max={new Date().toISOString().split('T')[0]}
                                                className="w-full"
                                                required={hasSecondHolder}
                                            />
                                            <InputError message={errors.second_holder_birth_date} />
                                        </div>

                                        <div>
                                            <label className="block text-sm font-bold text-neutral-800 mb-2">
                                                Email do 2º Titular *
                                            </label>
                                            <TextInput
                                                type="email"
                                                value={data.second_holder_email}
                                                onChange={(e) => setData('second_holder_email', e.target.value)}
                                                className="w-full"
                                                required={hasSecondHolder}
                                            />
                                            <InputError message={errors.second_holder_email} />
                                        </div>

                                        <div>
                                            <label className="block text-sm font-bold text-neutral-800 mb-2">
                                                Telefone do 2º Titular *
                                            </label>
                                            <TextInput
                                                type="text"
                                                value={data.second_holder_phone}
                                                onChange={(e) => setData('second_holder_phone', e.target.value)}
                                                className="w-full"
                                                required={hasSecondHolder}
                                            />
                                            <InputError message={errors.second_holder_phone} />
                                        </div>
                                    </div>
                                )}
                            </div>
                        </div>
                        )}

                        {/* Action Buttons */}
                        <div className="flex gap-4 pt-4">
                            <button
                                type="button"
                                onClick={() => router.visit(creditRoute('processes'))}
                                className="flex-1 bg-neutral-100 text-neutral-800 px-6 py-2 rounded-lg text-sm font-medium hover:bg-neutral-200 transition-colors"
                            >
                                Cancelar
                            </button>
                            <PrimaryButton
                                type="submit"
                                disabled={processing}
                                className="flex-1"
                            >
                                {processing ? (
                                    <>
                                        <FaSpinner className="animate-spin inline mr-2" />
                                        A criar...
                                    </>
                                ) : (
                                    "Criar Processo"
                                )}
                            </PrimaryButton>
                        </div>
                    </form>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}

