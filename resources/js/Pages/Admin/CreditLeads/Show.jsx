import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import { ArrowLeft, Trash2, ShieldCheck, ShieldOff, ShieldAlert, UserPlus, ChevronDown } from "lucide-react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import DeleteConfirmationDialog from "@/Components/DeleteConfirmationDialog";
import AssignLeadDialog from "./AssignLeadDialog";

// LF-1131 — detalhe de uma lead: contactos, inputs da simulação de onde veio e
// os consentimentos com a evidência que EXISTE (não inventamos prova que não
// foi recolhida — ver a nota no bloco de consentimentos).

const formatDateTime = (value) => {
    if (!value) return "—";
    try {
        return new Date(value.replace(" ", "T")).toLocaleString("pt-PT", {
            day: "2-digit",
            month: "2-digit",
            year: "numeric",
            hour: "2-digit",
            minute: "2-digit",
        });
    } catch {
        return value;
    }
};

const formatDate = (value) => {
    if (!value) return "—";
    try {
        return new Date(value).toLocaleDateString("pt-PT", {
            day: "2-digit",
            month: "2-digit",
            year: "numeric",
        });
    } catch {
        return value;
    }
};

const formatMoney = (value) => {
    if (value === null || value === undefined) return "—";
    return `${Number(value).toLocaleString("pt-PT", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })} €`;
};

function Field({ label, children }) {
    return (
        <div>
            <dt className="text-xs font-semibold text-gray-500 uppercase">{label}</dt>
            <dd className="mt-1 text-sm text-gray-900">{children}</dd>
        </div>
    );
}

function ConsentRow({ label, granted }) {
    return (
        <div className="flex items-center gap-2 text-sm">
            {granted ? (
                <ShieldCheck className="w-4 h-4 text-green-600" />
            ) : (
                <ShieldOff className="w-4 h-4 text-gray-400" />
            )}
            <span className="text-gray-900">{label}</span>
            <span className={granted ? "text-green-700 font-semibold" : "text-gray-500"}>
                {granted ? "Aceite" : "Não aceite"}
            </span>
        </div>
    );
}

// As comunicações comerciais não são uma caixa carregada: desde o duplo opt-in
// a permissão só existe depois de a pessoa confirmar pelo email, e desaparece
// quando ela se descarta. Um "Aceite" verde para um consentimento por confirmar
// — ou já retirado — dizia a quem lê que podia enviar. `marketing_state` vem do
// registo canónico (CreditSimulationLead::marketingState).
const MARKETING_STATES = {
    confirmed: {
        label: "Sim — confirmado",
        note: "A pessoa confirmou pelo email de duplo opt-in e não retirou.",
        tone: "text-green-700 font-semibold",
        Icon: ShieldCheck,
        iconTone: "text-green-600",
    },
    pending: {
        label: "Pendente de confirmação",
        note: "Carregou na caixa, mas ainda não confirmou pelo email. Não autoriza envios.",
        tone: "text-amber-700 font-semibold",
        Icon: ShieldAlert,
        iconTone: "text-amber-500",
    },
    withdrawn: {
        label: "Retirado",
        note: "Deu e depois retirou o consentimento. Não autoriza envios.",
        tone: "text-red-700 font-semibold",
        Icon: ShieldOff,
        iconTone: "text-red-500",
    },
    declined: {
        label: "Não",
        note: null,
        tone: "text-gray-500",
        Icon: ShieldOff,
        iconTone: "text-gray-400",
    },
    unknown: {
        label: "Sem registo",
        note: "Não há linha no registo de marketing para este contacto.",
        tone: "text-gray-500",
        Icon: ShieldOff,
        iconTone: "text-gray-400",
    },
};

function MarketingConsentRow({ state }) {
    const s = MARKETING_STATES[state] || MARKETING_STATES.unknown;
    const { Icon } = s;

    return (
        <div>
            <div className="flex items-center gap-2 text-sm">
                <Icon className={`w-4 h-4 ${s.iconTone}`} />
                <span className="text-gray-900">Comunicações comerciais:</span>
                <span className={s.tone}>{s.label}</span>
            </div>
            {s.note ? (
                <p className="mt-1 ml-6 text-xs text-gray-500">{s.note}</p>
            ) : null}
        </div>
    );
}

// `canManage` = acesso total (CEO / SuperAdmin / Super Gestor(a) de Crédito).
// Quem abre esta página por a lead lhe estar atribuída lê-a toda, mas não
// atribui nem apaga — a atribuição é de quem distribui o trabalho.
export default function CreditLeadShow({
    auth,
    lead,
    canManage = false,
    assignableUsers = [],
    assignmentHistory = [],
}) {
    const [confirming, setConfirming] = useState(false);
    const [assigning, setAssigning] = useState(false);
    const [historyExpanded, setHistoryExpanded] = useState(false);
    const [deleting, setDeleting] = useState(false);

    const confirmDelete = () => {
        setDeleting(true);
        router.delete(route("admin.credit-leads.destroy", lead.id), {
            onFinish: () => {
                setDeleting(false);
                setConfirming(false);
            },
        });
    };

    return (
        <>
            <Head title={`Lead — ${lead.name || lead.email || lead.phone || lead.id}`} />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                        Lead do Simulador de Crédito
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-4xl mx-auto sm:px-6 lg:px-8">
                        <div className="mb-6 flex flex-wrap items-center justify-between gap-4">
                            <Link
                                href={route("admin.credit-leads.index")}
                                className="inline-flex items-center gap-2 text-primary hover:underline"
                            >
                                <ArrowLeft className="w-4 h-4" />
                                Voltar às leads
                            </Link>
                            {canManage && (
                                <div className="flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        onClick={() => setAssigning(true)}
                                        className="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-primary text-white font-semibold hover:opacity-90"
                                    >
                                        <UserPlus className="w-4 h-4" />
                                        Atribuir
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setConfirming(true)}
                                        className="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-red-600 text-white font-semibold hover:bg-red-700"
                                    >
                                        <Trash2 className="w-4 h-4" />
                                        Apagar lead
                                    </button>
                                </div>
                            )}
                        </div>

                        <div className="bg-white rounded-xl shadow p-6 mb-6">
                            <h3 className="text-lg font-bold text-primary mb-4">Contactos</h3>
                            <dl className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <Field label="Nome">{lead.name || "—"}</Field>
                                <Field label="Email">
                                    {lead.email ? (
                                        <a href={`mailto:${lead.email}`} className="text-primary hover:underline">
                                            {lead.email}
                                        </a>
                                    ) : (
                                        "—"
                                    )}
                                </Field>
                                <Field label="Telefone">
                                    {lead.phone ? (
                                        <a href={`tel:${lead.phone}`} className="text-primary hover:underline">
                                            {lead.phone}
                                        </a>
                                    ) : (
                                        "—"
                                    )}
                                </Field>
                                {/* LF-100171 — o que a pessoa pediu no passo de contacto:
                                    é a razão de a lead existir. */}
                                <Field label="Pediu">
                                    {[
                                        lead.request_call ? "Contacto de um gestor de crédito" : null,
                                        lead.request_email ? "Receber a simulação por email" : null,
                                    ]
                                        .filter(Boolean)
                                        .join(" · ") || "—"}
                                </Field>
                                <Field label="Entrada">{formatDateTime(lead.created_at)}</Field>
                                <Field label="Última atualização">{formatDateTime(lead.updated_at)}</Field>
                            </dl>
                        </div>

                        <div className="bg-white rounded-xl shadow p-6 mb-6">
                            <h3 className="text-lg font-bold text-primary mb-4">Simulação submetida</h3>
                            <dl className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <Field label="Montante do crédito">{formatMoney(lead.loan_amount)}</Field>
                                <Field label="Valor de aquisição">{formatMoney(lead.acquisition_value)}</Field>
                                <Field label="Prazo">{lead.term_years ? `${lead.term_years} anos` : "—"}</Field>
                                <Field label="Data de nascimento (1.º titular)">{formatDate(lead.birth_date_1)}</Field>
                                <Field label="Data de nascimento (2.º titular)">{formatDate(lead.birth_date_2)}</Field>
                            </dl>
                        </div>

                        {/* LF-1131 — atribuição: quem faz o follow-up, quem o
                            decidiu e quando, mais o rasto completo de quem
                            passou a lead a quem. Atribuir é dar acesso a dados
                            pessoais, por isso não pode acontecer em silêncio. */}
                        <div className="bg-white rounded-xl shadow p-6 mb-6">
                            <h3 className="text-lg font-bold text-primary mb-4">Atribuição</h3>
                            <dl className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <Field label="Responsável">
                                    {lead.assigned_user_name || (
                                        <span className="text-gray-400">Por atribuir</span>
                                    )}
                                </Field>
                                <Field label="Atribuída em">{formatDateTime(lead.assigned_at)}</Field>
                                <Field label="Atribuída por">{lead.assigned_by_name || "—"}</Field>
                            </dl>

                            {assignmentHistory.length > 0 && (
                                <div className="mt-4 border-t border-gray-100 pt-4">
                                    <button
                                        type="button"
                                        onClick={() => setHistoryExpanded(!historyExpanded)}
                                        aria-expanded={historyExpanded}
                                        className="inline-flex items-center gap-2 text-sm font-semibold text-primary hover:underline"
                                    >
                                        Histórico de atribuições ({assignmentHistory.length})
                                        <ChevronDown
                                            className={`w-4 h-4 transition-transform ${historyExpanded ? "rotate-180" : ""}`}
                                        />
                                    </button>

                                    {historyExpanded && (
                                        <ul className="mt-3 space-y-3 max-h-52 overflow-y-auto">
                                            {assignmentHistory.map((entry) => (
                                                <li key={entry.id} className="border-l-2 border-gray-200 pl-3 text-sm">
                                                    <div className="text-gray-900">
                                                        {entry.from_user_name || "Por atribuir"} →{" "}
                                                        <strong>{entry.to_user_name || "Por atribuir"}</strong>
                                                    </div>
                                                    <div className="text-xs text-gray-500">
                                                        {formatDateTime(entry.created_at)}
                                                        {entry.assigned_by_name ? ` · ${entry.assigned_by_name}` : ""}
                                                    </div>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </div>
                            )}
                        </div>

                        <div className="bg-white rounded-xl shadow p-6">
                            <h3 className="text-lg font-bold text-primary mb-4">Consentimentos</h3>
                            <div className="space-y-2">
                                <ConsentRow label="Tratamento de dados:" granted={lead.data_consent} />
                                <ConsentRow label="Política de privacidade:" granted={lead.privacy_consent} />
                                <MarketingConsentRow state={lead.marketing_state} />
                            </div>
                            {/* Honestidade sobre a prova: o formulário público não recolhe
                                assinatura, IP nem user agent, por isso a única evidência
                                que existe é o momento da submissão. Dizê-lo é melhor do
                                que deixar quem lê supor que há mais. */}
                            <p className="mt-4 text-sm text-gray-600">
                                Evidência disponível: o tratamento de dados e a política de
                                privacidade foram aceites no momento da submissão do formulário, em{" "}
                                <strong>{formatDateTime(lead.created_at)}</strong>. O formulário
                                público não recolhe assinatura nem dados de dispositivo, pelo que
                                não existe outra prova associada a esses dois. As comunicações
                                comerciais seguem o registo de marketing, que guarda a confirmação
                                por email e uma eventual retirada — é esse o estado mostrado acima.
                            </p>
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>

            <AssignLeadDialog
                lead={lead}
                users={assignableUsers}
                isOpen={assigning}
                onClose={() => setAssigning(false)}
            />

            <DeleteConfirmationDialog
                isOpen={confirming}
                onClose={() => setConfirming(false)}
                onConfirm={confirmDelete}
                loading={deleting}
                title="Apagar lead"
                itemName={lead.name || lead.email || lead.phone}
                itemType="lead"
                confirmText="Apagar Definitivamente"
                description={`Vai apagar definitivamente a lead de "${lead.name || lead.email || lead.phone}"${lead.email ? ` (${lead.email})` : ""}, incluindo os dados da simulação. Fica registado quem apagou e quando, sem guardar os dados pessoais. Esta ação não pode ser desfeita.`}
            />
        </>
    );
}
