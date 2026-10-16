import { useEffect, useState } from "react";
import { Head, router, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { FaArrowDown, FaArrowUp, FaExclamationTriangle, FaPlus, FaTrash } from "react-icons/fa";
import { handleToast, toastFlash } from "@/Components/toast";

const toastErrors = (errors, fallback) =>
    handleToast({ message: Object.values(errors || {})[0] || fallback, type: "error" });


/**
 * Admin → Documentos Exigidos (LF-100242).
 *
 * O ecrã que faltava dos dois lados: até aqui mudar a checklist de documentos
 * pedidos — no imobiliário ou no crédito — obrigava a uma migração e a um
 * deploy. Agora é a L&F que manda nas duas listas.
 */
export default function RequiredDocuments({ auth, property, funding, fundingProperty = null, tabs = ["property", "funding", "funding_property"] }) {
    // LF-1494: the credit manager only gets the credit financing lists.
    const [tab, setTab] = useState(tabs[0]);
    const { flash } = usePage().props;
    // O aviso não pode contar só com o toast: ele desaparece sozinho e isto é
    // uma consequência sobre processos a decorrer. Fica na página até quem o
    // leu o fechar — e cada gravação nova volta a armá-lo, senão um «Entendido»
    // calava todos os avisos seguintes desta sessão.
    const [warningDismissed, setWarningDismissed] = useState(false);
    const [confirming, setConfirming] = useState(false);

    const confirmList = () => {
        setConfirming(true);
        router.post(route("admin.required-documents.confirm"), {}, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Checklist confirmada."),
            onError: (e) => toastErrors(e, "Não foi possível confirmar a checklist."),
            onFinish: () => setConfirming(false),
        });
    };

    useEffect(() => router.on('success', () => setWarningDismissed(false)), []);
    const warning = !warningDismissed ? flash?.warning : null;

    return (
        <AuthenticatedLayout bgColor="bg-secondary" user={auth.user}>
            <Head title="Documentos Exigidos" />
            <div className="pt-6 sm:pt-10 pb-16 px-3 sm:px-6 md:px-12 bg-secondary min-h-screen">
                <div className="max-w-5xl mx-auto space-y-6">
                    <header>
                        <h1 className="text-2xl sm:text-3xl font-black text-black">Documentos Exigidos</h1>
                        <p className="text-sm text-gray-600 mt-2 max-w-3xl">
                            Define que documentos são pedidos em cada processo. A lista do imóvel é a checklist da etapa
                            «Requisição de Documentos do Imóvel»; a do financiamento é a que o cliente vê no processo de
                            crédito. As alterações entram em vigor de imediato, sem ser preciso pedir nada à equipa técnica.
                        </p>
                    </header>

                    {warning && (
                        <div className="rounded-2xl bg-amber-50 border-l-8 border-amber-500 px-5 py-4 text-sm text-amber-900 flex items-start gap-3">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <p className="flex-1">{warning}</p>
                            <button
                                type="button"
                                onClick={() => setWarningDismissed(true)}
                                className="text-xs font-bold text-amber-900 hover:underline flex-shrink-0"
                            >
                                Entendido
                            </button>
                        </div>
                    )}

                    <div className="flex flex-wrap gap-2">
                        {[
                            // Revisão B do #535: dois separadores do imóvel lado a lado
                            // confundiam — cada um diz a que área pertence.
                            { id: "property", label: "Imobiliário — Documentos do Imóvel" },
                            { id: "funding", label: "Crédito — Documentos de Financiamento" },
                            // LF-1460 — o pedido do imóvel na escolha do banco.
                            ...(fundingProperty ? [{ id: "funding_property", label: "Crédito — Imóvel para a Avaliação Bancária" }] : []),
                        ].filter((t) => tabs.includes(t.id)).map((t) => (
                            <button
                                key={t.id}
                                type="button"
                                onClick={() => setTab(t.id)}
                                className={`px-5 py-2.5 rounded-full text-sm font-bold ${tab === t.id ? "bg-accent text-white" : "bg-white text-gray-700 shadow-below hover:bg-gray-50"}`}
                            >
                                {t.label}
                            </button>
                        ))}
                    </div>

                    {tab === "property" ? (
                        <>
                            {/* Só enquanto a lista for mesmo a nossa sugestão:
                                depois de a L&F lhe mexer, repetir isto é falso. */}
                            {property.isInitialList && (
                                <div className="rounded-2xl bg-yellow-50 border-l-8 border-accent px-5 py-4 text-sm text-gray-800">
                                    <p className="font-extrabold text-black">Lista inicial, a confirmar</p>
                                    <p className="mt-1">
                                        Os documentos abaixo são uma sugestão nossa para o produto arrancar — não uma decisão da L&amp;F.
                                        Ajusta-os à vontade: é aqui que a resposta fica registada.
                                    </p>
                                    {/* Se a lista estiver certa como está, confirmar tem de ser
                                        possível sem lhe mexer — senão a única forma de calar o
                                        aviso era estragá-la. */}
                                    <button
                                        type="button"
                                        onClick={confirmList}
                                        disabled={confirming}
                                        className="mt-3 text-xs font-bold text-white px-5 py-2 rounded-full bg-accent hover:bg-accent-hover disabled:opacity-50"
                                    >
                                        {confirming ? "A confirmar…" : "A L&F confirmou esta lista"}
                                    </button>
                                </div>
                            )}
                            {/* A frase é sobre uma lista concreta. Depois de alguém a
                                editar, «confirmada por X em Y» é verdade sobre um estado
                                que já não existe — diz-se outra coisa, honesta. */}
                            {property.confirmation && (
                                <p className="text-xs text-gray-500">
                                    {property.confirmation.still_matches
                                        ? `Checklist confirmada pela L&F${property.confirmation.confirmed_by ? ` por ${property.confirmation.confirmed_by}` : ""}${property.confirmation.confirmed_at_formatted ? ` em ${property.confirmation.confirmed_at_formatted}` : ""}.`
                                        : `Lista alterada depois da confirmação${property.confirmation.confirmed_by ? ` de ${property.confirmation.confirmed_by}` : ""}${property.confirmation.confirmed_at_formatted ? ` em ${property.confirmation.confirmed_at_formatted}` : ""}.`}
                                </p>
                            )}
                            <div className="rounded-2xl bg-white shadow-below px-5 py-4 text-sm text-gray-700">
                                Os documentos marcados <strong>Obrigatórios</strong> são o que faz um processo de
                                imobiliário avançar sozinho da «Requisição de Documentos do Imóvel» para o
                                «Marketing do Imóvel»: a etapa muda quando todos eles estiverem entregues.
                                Alterar esta lista muda-a também nos processos que já estão a decorrer — o que já
                                foi entregue continua visível em cada processo.
                            </div>
                            {property.groups.map((group) => (
                                <ListEditor
                                    key={group.type}
                                    list="property"
                                    group={group}
                                    genericType={property.genericType}
                                    genericTypeLabel={property.genericTypeLabel}
                                />
                            ))}
                            <NewTypeCard
                                list="property"
                                suggestedTypes={property.suggestedTypes}
                                existingTypes={property.groups.map((g) => g.type)}
                            />
                        </>
                    ) : tab === "funding_property" && fundingProperty ? (
                        <FundingPropertyTab fundingProperty={fundingProperty} />
                    ) : (
                        <>
                            <div className="rounded-2xl bg-white shadow-below px-5 py-4 text-sm text-gray-700">
                                Em cada tipo, o <strong>«Pedido de documentos»</strong> diz o que os processos desse tipo pedem ao
                                cliente: a <strong>lista própria</strong> (publicada), a lista do
                                <strong> «{funding.fallbackLabel || funding.fallbackType}»</strong>, ou <strong>nada, em pausa</strong> — enquanto
                                a lista se prepara, ou até o banco a confirmar. Cada documento pode ser pedido <strong>por
                                titular</strong> (um ficheiro por pessoa) ou uma vez só para o processo.
                            </div>
                            {funding.groups.map((group) => (
                                <ListEditor key={group.type} list="funding" group={group} withPerHolder fallbackLabel={funding.fallbackLabel || funding.fallbackType} />
                            ))}
                        </>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

// What the processes of a financing type ask the client for: the type's own
// list (published), the fallback list, or nothing while paused. Changing it
// takes effect at once on the next documents request; publishing quotes how many
// processes are waiting for one, since nothing is sent by itself.
function FundingModeControl({ group, fallbackLabel, savedCount }) {
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);
    const isFallbackType = group.label === fallbackLabel;
    const mode = group.mode || "own";

    const options = [
        { id: "own", label: "Lista própria — pedida aos clientes", disabled: savedCount === 0, hint: savedCount === 0 ? "guarda pelo menos um documento" : null },
        ...(isFallbackType ? [] : [{ id: "fallback", label: `Lista do «${fallbackLabel}»` }]),
        { id: "paused", label: "Em pausa — nada é pedido ao cliente", disabled: mode !== "paused" && (group.in_documents_phase || 0) > 0, hint: mode !== "paused" && (group.in_documents_phase || 0) > 0 ? `${group.in_documents_phase} processo(s) a meio dos documentos` : null },
    ];

    const change = (next) => {
        if (next === mode) return;
        // A list switch (own ↔ Crédito Pessoal) with clients mid-documents:
        // their page shows the new list at once, and what they already
        // uploaded stays linked to the old one («Reenviar e devolver»).
        const open = group.in_documents_phase || 0;
        if (mode !== "paused" && next !== "paused" && open > 0) {
            if (!window.confirm(`${open} processo(s) de «${group.label}» estão a meio dos documentos.\n\nO cliente passa a ver a lista nova de imediato; os ficheiros que já carregou ficam presos à lista antiga — nesses processos usa «Reenviar e devolver» no detalhe.\n\nContinuar?`)) return;
        }
        if (next === "own") {
            const waiting = group.waiting || 0;
            const text = `Publicar a lista do «${group.label}»?\n\nA partir de agora os processos deste tipo pedem estes documentos ao cliente assim que todos assinarem o RGPD.`
                + (waiting > 0 ? `\n\n${waiting} processo(s) já com o RGPD completo estão à espera do pedido: envia-o em cada um, no cartão da etapa do processo («Enviar pedido de documentos»).` : "");
            if (!window.confirm(text)) return;
        }
        setSaving(true);
        setError(null);
        router.post(
            route("admin.required-documents.funding-mode"),
            { type: group.type, mode: next },
            {
                preserveScroll: true,
                onSuccess: (page) => toastFlash(page, "Pedido de documentos atualizado."),
                onError: (e) => { setError(Object.values(e || {})[0]); toastErrors(e, "Não foi possível alterar o pedido de documentos."); },
                onFinish: () => setSaving(false),
            }
        );
    };

    const pill = mode === "own"
        ? { tone: "bg-green-50 text-green-800 border-green-200", text: "Publicada" }
        : mode === "fallback"
            ? { tone: "bg-gray-100 text-gray-700 border-gray-200", text: `Usa a lista do «${fallbackLabel}»` }
            : { tone: "bg-amber-50 text-amber-800 border-amber-200", text: "Em pausa" };

    return (
        <div className="mb-4 rounded-xl border border-gray-200 bg-gray-50 px-4 py-3">
            <div className="flex flex-wrap items-center gap-3">
                <label htmlFor={`mode-${group.type}`} className="text-sm font-bold text-gray-700">Pedido de documentos</label>
                <select
                    id={`mode-${group.type}`}
                    value={mode}
                    disabled={saving}
                    onChange={(e) => change(e.target.value)}
                    className="rounded-lg border-gray-300 text-sm focus:ring-accent focus:border-accent disabled:opacity-60"
                >
                    {options.map((o) => (
                        <option key={o.id} value={o.id} disabled={o.disabled}>{o.label}{o.hint ? ` (${o.hint})` : ""}</option>
                    ))}
                </select>
                <span className={`rounded-full border px-3 py-1 text-xs font-bold ${pill.tone}`}>{pill.text}</span>
            </div>
            <p className="mt-2 text-xs text-gray-600">
                {mode === "own" && "Os processos deste tipo pedem esta lista ao cliente; as alterações guardadas aqui valem no próximo pedido."}
                {mode === "fallback" && `Os processos deste tipo pedem a lista do «${fallbackLabel}». A lista abaixo fica guardada e só é pedida depois de a publicares.`}
                {mode === "paused" && "Nada é pedido ao cliente. Com o RGPD completo, o processo fica em «RGPD enviado» e a gestora passa-o diretamente para «Simulação banco». A lista abaixo fica guardada até a publicares."}
            </p>
            {error && (
                <p className="mt-2 text-sm text-red-600 flex items-start gap-2"><FaExclamationTriangle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />{error}</p>
            )}
        </div>
    );
}

function ListEditor({ list, group, withPerHolder = false, genericType = null, genericTypeLabel = null, fallbackLabel = null }) {
    const [items, setItems] = useState(group.items);
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState({});

    const dirty = JSON.stringify(items) !== JSON.stringify(group.items);

    const update = (index, patch) => setItems(items.map((it, i) => (i === index ? { ...it, ...patch } : it)));

    const move = (index, delta) => {
        const target = index + delta;
        if (target < 0 || target >= items.length) return;
        const next = [...items];
        [next[index], next[target]] = [next[target], next[index]];
        setItems(next);
    };

    const removeItem = (index) => {
        const item = items[index];
        if (item.uploads > 0) {
            handleToast({
                message: `«${item.title}» já tem ${item.uploads} ficheiro(s) carregado(s) e não pode ser removido. Torna-o não obrigatório em vez disso.`,
                type: "error",
            });
            return;
        }
        setItems(items.filter((_, i) => i !== index));
    };

    const addItem = () =>
        // LF-1494: on a company list most documents are the company's (one per process).
        setItems([...items, { id: null, title: "", subtitle: "", is_required: true, is_per_holder: !group.company, uploads: 0 }]);

    const save = () => {
        setSaving(true);
        setErrors({});
        router.post(
            route("admin.required-documents.update"),
            { list, type: group.type, items },
            {
                preserveScroll: true,
                onSuccess: (page) => toastFlash(page, "Lista guardada."),
                onError: (e) => { setErrors(e); toastErrors(e, "Não foi possível guardar a lista."); },
                onFinish: () => setSaving(false),
            }
        );
    };

    const label = genericType && group.type === genericType ? genericTypeLabel : group.label;

    return (
        <section className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            <div className="flex flex-wrap items-center justify-between gap-3 mb-4">
                <h2 className="text-primary font-extrabold text-lg">{label} <span className="text-gray-400 text-sm font-normal">({items.length})</span></h2>
                <div className="flex gap-3">
                    <button type="button" onClick={() => setItems(group.items)} disabled={!dirty} className="bg-black text-white px-5 py-2 rounded-full text-sm font-bold disabled:opacity-40">Anular</button>
                    <button type="button" onClick={save} disabled={!dirty || saving} className="bg-accent text-white px-5 py-2 rounded-full text-sm font-bold hover:bg-accent-hover disabled:opacity-50">{saving ? "A guardar…" : "Guardar"}</button>
                </div>
            </div>

            {errors.items && (
                <p className="text-sm text-red-600 bg-red-50 rounded-lg px-4 py-2.5 mb-4 flex items-start gap-2">
                    <FaExclamationTriangle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />{errors.items}
                </p>
            )}

            {/* M2 — a consequência de desticar o último «Obrigatório» é grande e
                silenciosa: sem nenhum documento obrigatório a entrega deixa de
                ser um acontecimento verificável e a etapa nunca mais avança
                sozinha. Dizê-lo aqui, onde a pessoa está a desticar. */}
            {list === "property" && items.length > 0 && !items.some((i) => i.is_required) && (
                <p className="text-sm text-amber-800 bg-amber-50 rounded-lg px-4 py-2.5 mb-4 flex items-start gap-2">
                    <FaExclamationTriangle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                    <span>
                        Sem nenhum documento obrigatório, os processos deste tipo de imóvel deixam de avançar
                        sozinhos para o «Marketing do Imóvel» — a etapa passa a ter de ser mudada à mão.
                    </span>
                </p>
            )}

            {list === "funding" && (
                <FundingModeControl group={group} fallbackLabel={fallbackLabel} savedCount={group.items.length} />
            )}

            <ul className="space-y-3">
                {items.map((item, index) => (
                    <li key={item.id ?? `novo-${index}`} className="border border-gray-100 rounded-xl p-3 sm:p-4">
                        <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] gap-3 items-start">
                            <div>
                                <label className="block text-xs font-bold text-black mb-1">Nome do documento</label>
                                <input
                                    value={item.title}
                                    onChange={(e) => update(index, { title: e.target.value })}
                                    maxLength={255}
                                    className="w-full rounded-xl px-4 py-2.5 text-sm bg-white ring-1 ring-gray-200 border-none focus:ring-2 focus:ring-accent"
                                />
                            </div>
                            <div>
                                <label className="block text-xs font-bold text-black mb-1">Indicação para quem o entrega</label>
                                <input
                                    value={item.subtitle ?? ""}
                                    onChange={(e) => update(index, { subtitle: e.target.value })}
                                    maxLength={255}
                                    className="w-full rounded-xl px-4 py-2.5 text-sm bg-white ring-1 ring-gray-200 border-none focus:ring-2 focus:ring-accent"
                                />
                            </div>
                            <div className="flex items-center gap-1 lg:pt-6">
                                <button type="button" onClick={() => move(index, -1)} disabled={index === 0} className="text-gray-400 hover:text-accent p-2 disabled:opacity-30" title="Subir" aria-label={`Subir ${item.title || "documento"}`}><FaArrowUp className="w-3.5 h-3.5" /></button>
                                <button type="button" onClick={() => move(index, 1)} disabled={index === items.length - 1} className="text-gray-400 hover:text-accent p-2 disabled:opacity-30" title="Descer" aria-label={`Descer ${item.title || "documento"}`}><FaArrowDown className="w-3.5 h-3.5" /></button>
                                {/* Uma linha com ficheiros carregados não se
                                    remove (as FKs são nullOnDelete e os
                                    ficheiros ficariam órfãos). O servidor já o
                                    recusa; o ícone desativado evita convidar o
                                    clique. */}
                                <button
                                    type="button"
                                    onClick={() => removeItem(index)}
                                    disabled={item.uploads > 0}
                                    className="text-gray-400 hover:text-red-600 p-2 disabled:opacity-30 disabled:cursor-not-allowed disabled:hover:text-gray-400"
                                    title={item.uploads > 0 ? "Já tem ficheiros carregados — torna-o não obrigatório em vez de o remover" : "Remover"}
                                    aria-label={`Remover ${item.title || "documento"}`}
                                ><FaTrash className="w-3.5 h-3.5" /></button>
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-5 mt-3">
                            <label className="flex items-center gap-2 text-sm cursor-pointer">
                                <input type="checkbox" checked={!!item.is_required} onChange={(e) => update(index, { is_required: e.target.checked })} />
                                Obrigatório
                            </label>
                            {withPerHolder && (
                                <label className="flex items-center gap-2 text-sm cursor-pointer">
                                    <input type="checkbox" checked={!!item.is_per_holder} onChange={(e) => update(index, { is_per_holder: e.target.checked })} />
                                    {group.company ? "Um por sócio-gerente" : "Um por titular"}
                                </label>
                            )}
                            {item.uploads > 0 && (
                                <span className="text-xs text-gray-500">{item.uploads} ficheiro(s) já carregado(s) — não pode ser removido.</span>
                            )}
                        </div>
                    </li>
                ))}
            </ul>

            <button type="button" onClick={addItem} className="mt-4 text-sm font-bold text-accent hover:underline inline-flex items-center gap-2">
                <FaPlus className="w-3 h-3" />Adicionar documento
            </button>
        </section>
    );
}

/**
 * LF-1460 — documentos do imóvel que o banco pede para a avaliação: o
 * interruptor «pedir na escolha do banco» e a lista (uma só, para todos os
 * tipos de financiamento com imóvel).
 */
function FundingPropertyTab({ fundingProperty }) {
    const [saving, setSaving] = useState(false);
    const auto = !!fundingProperty.autoRequest;

    const toggle = () => {
        setSaving(true);
        router.post(route("admin.required-documents.property-auto"), { enabled: !auto }, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Definição guardada."),
            onError: (e) => toastErrors(e, "Não foi possível guardar a definição."),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <>
            <div className="rounded-2xl bg-white shadow-below px-5 py-4 text-sm text-gray-700 space-y-3">
                <p>
                    Quando o cliente escolhe o banco, o banco precisa dos documentos do imóvel para pedir a avaliação.
                    O cliente recebe-os pedidos por email (e WhatsApp, se aceitou) e carrega-os na mesma página dos
                    documentos, na secção «Imóvel». Os ficheiros ficam no processo, prontos a anexar ao envio ao banco.
                </p>
                <label className="flex items-start gap-3 cursor-pointer">
                    <input type="checkbox" className="mt-1" checked={auto} disabled={saving} onChange={toggle} />
                    <span>
                        <strong>Pedir automaticamente quando o cliente escolhe o banco.</strong>{" "}
                        Desligado, a gestora pede-os à mão no processo, em «Banco Selecionado».
                    </span>
                </label>
                {(fundingProperty.typesWithoutProperty || []).length > 0 && (
                    <p className="text-xs text-gray-500">
                        Não se aplica a: {fundingProperty.typesWithoutProperty.join(", ")} (sem imóvel a avaliar).
                    </p>
                )}
            </div>
            <ListEditor list="funding_property" group={fundingProperty.group} />
        </>
    );
}

/** Criar uma lista própria para um tipo de imóvel (a lista genérica continua a servir os outros). */
function NewTypeCard({ list, suggestedTypes = [], existingTypes = [] }) {
    const [type, setType] = useState("");
    const [saving, setSaving] = useState(false);

    const available = suggestedTypes.filter((t) => !existingTypes.includes(t));

    const create = () => {
        const value = type.trim();
        if (!value) return;
        setSaving(true);
        router.post(
            route("admin.required-documents.update"),
            { list, type: value, items: [{ id: null, title: "Documento", subtitle: "", is_required: true }] },
            {
                preserveScroll: true,
                onSuccess: (page) => { setType(""); toastFlash(page, `Lista criada para «${value}».`); },
                onError: (e) => toastErrors(e, "Não foi possível criar a lista."),
                onFinish: () => setSaving(false),
            }
        );
    };

    return (
        <section className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            <h2 className="text-primary font-extrabold text-lg mb-2">Lista própria por tipo de imóvel</h2>
            <p className="text-sm text-gray-600 mb-4">
                Se um tipo de imóvel precisar de documentos diferentes, cria-lhe uma lista própria. Os imóveis dos
                restantes tipos continuam a usar a lista de todos os tipos.
            </p>
            <div className="flex flex-wrap gap-3">
                <input
                    value={type}
                    onChange={(e) => setType(e.target.value)}
                    list={`tipos-${list}`}
                    maxLength={100}
                    placeholder="Ex.: Terreno"
                    className="flex-1 min-w-[220px] rounded-xl px-4 py-2.5 text-sm bg-white ring-1 ring-gray-200 border-none focus:ring-2 focus:ring-accent"
                />
                <datalist id={`tipos-${list}`}>
                    {available.map((t) => <option key={t} value={t} />)}
                </datalist>
                <button type="button" onClick={create} disabled={!type.trim() || saving} className="bg-accent text-white px-6 py-2.5 rounded-full text-sm font-bold hover:bg-accent-hover disabled:opacity-50">
                    {saving ? "A criar…" : "Criar lista"}
                </button>
            </div>
        </section>
    );
}
