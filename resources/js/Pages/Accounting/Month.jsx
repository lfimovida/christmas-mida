import { useEffect, useRef, useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import InputError from "@/Components/InputError";
import Modal from "@/Components/Modal";
import AccountingFlash from "@/Components/Accounting/AccountingFlash";
import { Head, Link, router, useForm } from "@inertiajs/react";
import { formatMoneyPt } from "@/lib/formatPt";
import {
    EDITABLE_FIELDS,
    zipSummary,
    zipSummaryText,
    createAutoReload,
    retryable,
    changedFields,
    dateLabel,
    emailOrigin,
    formValue,
    monthInputValue,
    parseMonthInput,
    readStatus,
    sizeLabel,
} from "@/lib/accounting";

// LF-1656 — o pacote de um mês para a contabilidade: carregar, rever a
// leitura da IA, verificações, mudar de mês, excluir e exportar (ZIP + Excel).
// LF-1657 — os anexos de faturação captados da caixa de email aparecem «por
// confirmar», com o remetente e o assunto; ela confirma ou rejeita.

const TONES = {
    neutral: "bg-neutral-100 text-neutral-700",
    danger: "bg-red-50 text-red-700",
    warning: "bg-amber-50 text-amber-800",
    success: "bg-green-50 text-green-700",
};

const CHECK_TONES = {
    duplicate: "warning",
    probable_duplicate: "warning",
    empty: "danger",
    missing_file: "danger",
    unread: "neutral",
    low_confidence: "warning",
    missing_recurring: "neutral",
    to_confirm: "warning",
    email_unreadable: "neutral",
};

const FIELD_LABELS = {
    doc_type: "Tipo",
    direction: "Sentido",
    entity_name: "Entidade",
    entity_nif: "NIF",
    doc_number: "Nº do documento",
    doc_date: "Data",
    total: "Total (€)",
    vat: "IVA (€)",
};

function Badge({ tone, children }) {
    return <span className={`inline-block px-2 py-0.5 rounded-full text-xs font-medium ${TONES[tone] ?? TONES.neutral}`}>{children}</span>;
}

// LF-101086 — a mesma informação e as mesmas ações em cartões (abaixo de sm)
// e na tabela (a partir de sm): só um layout está visível de cada vez, e os
// dois leem o mesmo estado de seleção. Os controlos têm 44 × 44 px de área.
const TOUCH = "inline-flex items-center justify-center min-h-11 min-w-11";

function rowTone(doc) {
    return doc.excluded ? "opacity-50" : doc.email?.status === "pending" ? "bg-amber-50/40" : "";
}

function amounts(doc) {
    return {
        out: doc.direction === "despesa" ? formatMoneyPt(doc.total) : "",
        in: doc.direction === "receita" ? formatMoneyPt(doc.total) : "",
        vat: formatMoneyPt(doc.vat, { fallback: "" }),
    };
}

function SelectBox({ doc, checked, onToggle, className = "" }) {
    return (
        <label className={`${TOUCH} shrink-0 cursor-pointer rounded-lg ${className}`}>
            <input type="checkbox" aria-label={`Selecionar ${doc.original_name}`} checked={checked} onChange={onToggle} />
        </label>
    );
}

function DocumentDetails({ doc }) {
    return (
        <>
            <div className="text-xs text-neutral-500 [overflow-wrap:anywhere]">
                {doc.entity_nif && `NIF ${doc.entity_nif} · `}
                {doc.doc_number && `${doc.doc_number} · `}
                <a href={route("accounting.file", doc.id)} target="_blank" rel="noopener" className="hover:underline">
                    {doc.original_name}
                </a>
                {` · ${sizeLabel(doc.size)}`}
            </div>
            {doc.source === "commission_receipt" && (
                <div className="text-xs text-neutral-500">Recibo do agente{doc.agent ? ` ${doc.agent}` : ""} (na plataforma)</div>
            )}
            {doc.email && (
                <div className="text-xs text-neutral-500 [overflow-wrap:anywhere]">
                    {emailOrigin(doc.email)}
                    {doc.email.status === "pending" && (
                        <> · <Badge tone="warning">Por confirmar</Badge></>
                    )}
                </div>
            )}
            {doc.excluded && <div className="text-xs text-neutral-500">{doc.withdrawn ? "Recibo retirado pelo agente — fora do pacote" : "Excluído do pacote"}</div>}
        </>
    );
}

function ReadState({ status }) {
    return (
        <>
            <Badge tone={status.tone}>{status.label}</Badge>
            {status.detail && <div className={`text-xs mt-1 ${status.tone === "danger" ? "text-red-700" : "text-neutral-600"}`}>{status.detail}</div>}
        </>
    );
}

function DocumentActions({ doc, status, onAction, onReject, onRemove, onEdit }) {
    const btn = `${TOUCH} px-2 rounded-lg hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-primary`;
    return (
        <div className="flex flex-wrap items-center gap-x-1 text-sm -mx-2">
            {doc.email?.status === "pending" && (
                <button type="button" onClick={() => onAction("accounting.confirm", doc)} className={`${btn} text-primary font-medium`}>
                    Confirmar
                </button>
            )}
            {doc.email && (
                <button type="button" onClick={() => onReject(doc)} className={`${btn} text-danger`}>Rejeitar</button>
            )}
            <button type="button" onClick={() => onEdit(doc)} className={`${btn} text-primary`}>Corrigir</button>
            {!status.busy && !doc.withdrawn && (
                <button type="button" onClick={() => onAction("accounting.retry", doc)} className={`${btn} text-primary`}>
                    Ler outra vez
                </button>
            )}
            {doc.withdrawn ? null : doc.excluded ? (
                <button type="button" onClick={() => onAction("accounting.include", doc)} className={`${btn} text-primary`}>Incluir</button>
            ) : (
                <button type="button" onClick={() => onAction("accounting.exclude", doc)} className={`${btn} text-primary`}>Excluir</button>
            )}
            {doc.source === "upload" && (
                // A ação destrutiva fica afastada das outras por um separador.
                <span className="inline-flex items-center ms-2 ps-2 border-s border-neutral-300">
                    <button type="button" onClick={() => onRemove(doc)} className={`${btn} text-danger`}>Apagar</button>
                </span>
            )}
        </div>
    );
}

function EditDocument({ doc, types, directions, onClose }) {
    const [form, setForm] = useState(() => Object.fromEntries(EDITABLE_FIELDS.map((f) => [f, formValue(doc[f])])));
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);
    const changes = changedFields(doc, form);

    const save = (e) => {
        e.preventDefault();
        if (Object.keys(changes).length === 0) {
            onClose();
            return;
        }
        setSaving(true);
        router.patch(route("accounting.update", doc.id), changes, {
            preserveScroll: true,
            onSuccess: onClose,
            onError: setErrors,
            onFinish: () => setSaving(false),
        });
    };

    const input = (field, props = {}) => (
        <label className="block text-sm" key={field}>
            <span className="text-neutral-700">
                {FIELD_LABELS[field]}
                {doc.reviewed_fields.includes(field) && <span className="text-neutral-500"> · revisto</span>}
            </span>
            {props.options ? (
                <select
                    value={form[field]}
                    onChange={(e) => setForm({ ...form, [field]: e.target.value })}
                    className="mt-1 block w-full rounded-lg border-neutral-300 text-sm"
                >
                    <option value="">—</option>
                    {Object.entries(props.options).map(([value, label]) => (
                        <option key={value} value={value}>{label}</option>
                    ))}
                </select>
            ) : (
                <input
                    type={props.type ?? "text"}
                    inputMode={props.inputMode}
                    value={form[field]}
                    onChange={(e) => setForm({ ...form, [field]: e.target.value })}
                    className="mt-1 block w-full rounded-lg border-neutral-300 text-sm"
                />
            )}
            <InputError message={errors[field]} />
        </label>
    );

    return (
        <form onSubmit={save} className="p-6 space-y-4">
            <h3 id="accounting-edit-title" className="text-lg font-semibold text-neutral-900 [overflow-wrap:anywhere]">
                Corrigir «{doc.original_name}»
            </h3>
            <p className="text-sm text-neutral-600">
                Os campos que alterar ficam marcados como revistos: uma nova leitura pela IA não os muda.
            </p>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                {input("doc_type", { options: types })}
                {input("direction", { options: directions })}
                {input("entity_name")}
                {input("entity_nif", { inputMode: "numeric" })}
                {input("doc_number")}
                {input("doc_date", { type: "date" })}
                {input("total", { inputMode: "decimal" })}
                {input("vat", { inputMode: "decimal" })}
            </div>
            <div className="flex justify-end gap-2">
                <button type="button" onClick={onClose} className="px-4 py-2 rounded-lg border border-neutral-300 text-sm">
                    Cancelar
                </button>
                <button type="submit" disabled={saving} className="px-4 py-2 rounded-lg bg-primary text-white text-sm font-medium disabled:opacity-50">
                    {saving ? "A gravar…" : "Gravar"}
                </button>
            </div>
        </form>
    );
}

export default function AccountingMonth({
    auth,
    period,
    documents = [],
    checks = [],
    totals = { out: 0, in: 0, profit: 0 },
    types = {},
    directions = {},
    maxFiles = 60,
    aiConfigured = true,
    aiPaused = false,
    flash = {},
}) {
    const upload = useForm({ files: [], year: period.year, month: period.month });
    const [selected, setSelected] = useState([]);
    const [target, setTarget] = useState(monthInputValue(period.year, period.month));
    const [editing, setEditing] = useState(null);
    const toRetry = retryable(documents);
    // LF-1781 — o que o ZIP leva, dito debaixo do botão; e um sinal ao clicar,
    // porque o servidor monta o ZIP antes de o descarregar começar.
    const zip = zipSummaryText(zipSummary(documents));
    const [zipPreparing, setZipPreparing] = useState(false);
    const zipTimer = useRef(null);
    useEffect(() => () => clearTimeout(zipTimer.current), []);
    const onZipClick = () => {
        setZipPreparing(true);
        clearTimeout(zipTimer.current);
        zipTimer.current = setTimeout(() => setZipPreparing(false), 8000);
    };

    // Enquanto houver documentos a avançar na fila, a página atualiza-se
    // sozinha: 15 s com progresso, depois cada vez mais devagar (até 2 min);
    // sem nada em curso (ou só parados), pára. Sem IA configurada, nada avança.
    // Corre a cada resposta (cada recarga traz um array `documents` novo),
    // mesmo com os mesmos estados — ver createAutoReload.
    const reloader = useRef(null);
    if (reloader.current === null) {
        reloader.current = createAutoReload({
            schedule: (fn, ms) => setTimeout(fn, ms),
            cancel: (id) => clearTimeout(id),
            reload: () => router.reload({ only: ["documents", "checks", "totals", "aiPaused"] }),
        });
    }
    useEffect(() => {
        reloader.current.onProps(documents, aiConfigured);
    }, [documents, aiConfigured]);
    useEffect(() => () => reloader.current.stop(), []);

    const submitUpload = (e) => {
        e.preventDefault();
        upload.post(route("accounting.upload"), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => upload.reset("files"),
        });
    };

    const toggle = (id) => setSelected((ids) => (ids.includes(id) ? ids.filter((x) => x !== id) : [...ids, id]));
    const action = (name, doc, method = "post") => router[method](route(name, doc.id), {}, { preserveScroll: true });

    const move = () => {
        const dest = parseMonthInput(target);
        if (!dest || selected.length === 0) return;
        router.post(route("accounting.move"), { ids: selected, ...dest }, { preserveScroll: true, onSuccess: () => setSelected([]) });
    };

    const reject = (doc) => {
        if (window.confirm(`Rejeitar «${doc.original_name}»? Sai do pacote e o ficheiro é apagado do servidor.`)) {
            action("accounting.reject", doc);
        }
    };

    const remove = (doc) => {
        if (window.confirm(`Apagar «${doc.original_name}»? O ficheiro sai do servidor.`)) {
            action("accounting.destroy", doc, "delete");
        }
    };

    return (
        <>
            <Head title={`Contabilidade — ${period.label}`} />
            <AuthenticatedLayout
                user={auth?.user}
                header={<h2 className="font-semibold text-xl text-neutral-900 leading-tight">Contabilidade</h2>}
            >
                <div className="py-12">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                        <div className="flex flex-wrap items-end justify-between gap-4">
                            <div>
                                <Link href={route("accounting.index")} className={`${TOUCH} text-sm text-neutral-600 hover:underline`}>
                                    ← Todos os meses
                                </Link>
                                <h1 className="text-3xl font-bold text-primary">{period.label}</h1>
                                <div className="flex flex-wrap gap-x-4 text-sm">
                                    <Link href={route("accounting.month", [period.previous.year, period.previous.month])} className={`${TOUCH} text-neutral-600 hover:underline`}>
                                        ← Mês anterior
                                    </Link>
                                    <Link href={route("accounting.month", [period.next.year, period.next.month])} className={`${TOUCH} text-neutral-600 hover:underline`}>
                                        Mês seguinte →
                                    </Link>
                                </div>
                            </div>
                            <div className="flex flex-col gap-2 sm:items-end max-w-md">
                                <div className="flex gap-2">
                                    <a href={route("accounting.export.zip", [period.year, period.month])} onClick={onZipClick} className="px-4 py-2 rounded-lg bg-primary text-white text-sm font-medium">
                                        Descarregar ZIP
                                    </a>
                                    <a href={route("accounting.export.xlsx", [period.year, period.month])} className="px-4 py-2 rounded-lg border border-neutral-300 text-sm font-medium text-neutral-800">
                                        Só o Excel
                                    </a>
                                </div>
                                <p className="text-xs text-neutral-600 sm:text-right" data-testid="zip-summary">{zip.contents}</p>
                                {zip.warning && <p className="text-xs text-amber-800 sm:text-right" data-testid="zip-warning">{zip.warning}</p>}
                                <p className="text-xs text-neutral-700 sm:text-right" role="status" aria-live="polite">
                                    {zipPreparing ? "A preparar o ZIP… a descarga começa sozinha (veja a barra de transferências do navegador)." : ""}
                                </p>
                            </div>
                        </div>

                        <AccountingFlash flash={flash} />

                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                            {[["Saídas", totals.out], ["Entradas", totals.in], ["Lucro", totals.profit]].map(([label, value]) => (
                                <div key={label} className="bg-white rounded-lg shadow-sm p-4">
                                    <div className="text-sm text-neutral-600">{label}</div>
                                    <div className="text-2xl font-semibold text-neutral-900">{formatMoneyPt(value)}</div>
                                </div>
                            ))}
                        </div>

                        {!aiConfigured && (
                            <div className="rounded-lg bg-amber-50 text-amber-800 text-sm p-4">
                                A leitura por IA não está configurada neste ambiente: os documentos ficam «por ler» e os campos
                                preenchem-se à mão.
                            </div>
                        )}

                        {aiConfigured && aiPaused && (
                            <div className="rounded-lg bg-amber-50 text-amber-800 text-sm p-4">
                                O serviço de IA falhou há pouco: a leitura está em pausa uns minutos e os documentos em
                                espera voltam a ser lidos sozinhos.
                            </div>
                        )}

                        <section aria-labelledby="accounting-checks" className="bg-white rounded-lg shadow-sm p-6">
                            <h2 id="accounting-checks" className="font-semibold text-neutral-900 mb-3">Verificações</h2>
                            {checks.length === 0 ? (
                                <p className="text-sm text-neutral-600">Nada a assinalar.</p>
                            ) : (
                                <ul className="space-y-2">
                                    {checks.map((check, i) => (
                                        <li key={`${check.kind}-${i}`} className={`rounded-lg p-3 text-sm [overflow-wrap:anywhere] ${TONES[CHECK_TONES[check.kind]] ?? TONES.neutral}`}>
                                            {check.message}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </section>

                        <form onSubmit={submitUpload} className="bg-white rounded-lg shadow-sm p-6 space-y-3">
                            <h2 className="font-semibold text-neutral-900">Carregar documentos para {period.label}</h2>
                            <p className="text-sm text-neutral-600">
                                PDF, JPG ou PNG, até 16 MB cada e {maxFiles} de cada vez. Ficam neste mês, seja qual for a
                                data do documento. Os recibos dos agentes carregados na plataforma neste mês entram sozinhos.
                            </p>
                            <input
                                type="file"
                                multiple
                                accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"
                                aria-label="Documentos a carregar"
                                onChange={(e) => upload.setData("files", Array.from(e.target.files ?? []))}
                                className="block w-full text-sm text-neutral-700"
                            />
                            <InputError message={upload.errors.files ?? upload.errors["files.0"]} />
                            <button
                                type="submit"
                                disabled={upload.processing || upload.data.files.length === 0}
                                className="px-4 py-2 rounded-lg bg-primary text-white text-sm font-medium disabled:opacity-50"
                            >
                                {upload.processing ? "A carregar…" : "Carregar"}
                            </button>
                        </form>

                        <section aria-labelledby="accounting-documents" className="bg-white rounded-lg shadow-sm overflow-hidden">
                            <div className="flex flex-wrap items-center justify-between gap-3 p-4 border-b border-neutral-100">
                                <h2 id="accounting-documents" className="font-semibold text-neutral-900">
                                    Documentos ({documents.length})
                                </h2>
                                <div className="flex flex-wrap items-center gap-2 text-sm">
                                    {toRetry.length > 0 && (
                                        <button
                                            type="button"
                                            onClick={() => router.post(route("accounting.retry-failed", [period.year, period.month]), {}, { preserveScroll: true })}
                                            className="px-3 py-2 rounded-lg border border-neutral-300 font-medium"
                                        >
                                            Ler outra vez os por ler ({toRetry.length})
                                        </button>
                                    )}
                                    <label htmlFor="accounting-move-target" className="text-neutral-700">Mudar os selecionados para</label>
                                    <input
                                        id="accounting-move-target"
                                        type="month"
                                        value={target}
                                        onChange={(e) => setTarget(e.target.value)}
                                        className="rounded-lg border-neutral-300 text-sm"
                                    />
                                    <button
                                        type="button"
                                        onClick={move}
                                        disabled={selected.length === 0 || !parseMonthInput(target)}
                                        className="px-3 py-2 rounded-lg border border-neutral-300 font-medium disabled:opacity-50"
                                    >
                                        Mudar ({selected.length})
                                    </button>
                                </div>
                            </div>
                            {documents.length === 0 ? (
                                <p className="p-6 text-sm text-neutral-600">Ainda não há documentos neste mês.</p>
                            ) : (
                                <>
                                    <ul data-layout="cards" className="sm:hidden divide-y divide-neutral-100">
                                        {documents.map((doc) => {
                                            const status = readStatus(doc);
                                            const money = amounts(doc);
                                            return (
                                                <li key={doc.id} className={`p-4 space-y-3 ${rowTone(doc)}`}>
                                                    <div className="flex items-start gap-2">
                                                        <SelectBox doc={doc} checked={selected.includes(doc.id)} onToggle={() => toggle(doc.id)} className="-ms-3 -mt-3" />
                                                        <div className="min-w-0 flex-1 space-y-0.5">
                                                            <div className="font-medium text-neutral-900 [overflow-wrap:anywhere]">{doc.entity_name ?? "—"}</div>
                                                            <div className="text-xs text-neutral-600">
                                                                {dateLabel(doc.doc_date)} · {types[doc.doc_type] ?? (doc.email?.status === "pending" ? "Possível fatura" : "—")}
                                                            </div>
                                                            <DocumentDetails doc={doc} />
                                                        </div>
                                                    </div>
                                                    <dl className="flex flex-wrap gap-x-6 gap-y-2 text-sm">
                                                        {[["Saída", money.out], ["Entrada", money.in], ["IVA", money.vat]].map(([label, value]) => (
                                                            <div key={label}>
                                                                <dt className="text-xs text-neutral-600">{label}</dt>
                                                                <dd className="font-medium text-neutral-900 whitespace-nowrap">{value || "—"}</dd>
                                                            </div>
                                                        ))}
                                                    </dl>
                                                    <div>
                                                        <ReadState status={status} />
                                                    </div>
                                                    <DocumentActions doc={doc} status={status} onAction={action} onReject={reject} onRemove={remove} onEdit={setEditing} />
                                                </li>
                                            );
                                        })}
                                    </ul>
                                    <div data-layout="table" className="hidden sm:block overflow-x-auto">
                                        <table className="min-w-full divide-y divide-neutral-100 text-sm">
                                            <thead className="bg-neutral-50 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                                <tr>
                                                    <th className="px-3 py-3"><span className="sr-only">Selecionar</span></th>
                                                    <th className="px-3 py-3">Data</th>
                                                    <th className="px-3 py-3">Entidade</th>
                                                    <th className="px-3 py-3">Tipo</th>
                                                    <th className="px-3 py-3 text-right">Saída</th>
                                                    <th className="px-3 py-3 text-right">Entrada</th>
                                                    <th className="px-3 py-3 text-right">IVA</th>
                                                    <th className="px-3 py-3">Leitura</th>
                                                    <th className="px-3 py-3">Ações</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-neutral-100">
                                                {documents.map((doc) => {
                                                    const status = readStatus(doc);
                                                    const money = amounts(doc);
                                                    return (
                                                        <tr key={doc.id} className={rowTone(doc) || "hover:bg-neutral-50"}>
                                                            <td className="px-1 py-1 align-top">
                                                                <SelectBox doc={doc} checked={selected.includes(doc.id)} onToggle={() => toggle(doc.id)} />
                                                            </td>
                                                            <td className="px-3 py-3 align-top whitespace-nowrap">{dateLabel(doc.doc_date)}</td>
                                                            <td className="px-3 py-3 align-top">
                                                                <div className="font-medium text-neutral-900">{doc.entity_name ?? "—"}</div>
                                                                <DocumentDetails doc={doc} />
                                                            </td>
                                                            <td className="px-3 py-3 align-top">{types[doc.doc_type] ?? (doc.email?.status === "pending" ? "Possível fatura" : "—")}</td>
                                                            <td className="px-3 py-3 align-top text-right whitespace-nowrap">{money.out}</td>
                                                            <td className="px-3 py-3 align-top text-right whitespace-nowrap">{money.in}</td>
                                                            <td className="px-3 py-3 align-top text-right whitespace-nowrap">{money.vat}</td>
                                                            <td className="px-3 py-3 align-top">
                                                                <ReadState status={status} />
                                                            </td>
                                                            <td className="px-3 py-1 align-top">
                                                                <DocumentActions doc={doc} status={status} onAction={action} onReject={reject} onRemove={remove} onEdit={setEditing} />
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                            </tbody>
                                        </table>
                                    </div>
                                </>
                            )}
                        </section>
                    </div>
                </div>

                <Modal show={editing !== null} onClose={() => setEditing(null)} labelledBy="accounting-edit-title">
                    {editing && <EditDocument doc={editing} types={types} directions={directions} onClose={() => setEditing(null)} />}
                </Modal>
            </AuthenticatedLayout>
        </>
    );
}
