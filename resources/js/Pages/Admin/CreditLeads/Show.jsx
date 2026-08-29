import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import { ArrowLeft, Trash2, ShieldCheck, ShieldOff } from "lucide-react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import DeleteConfirmationDialog from "@/Components/DeleteConfirmationDialog";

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

export default function CreditLeadShow({ auth, lead }) {
    const [confirming, setConfirming] = useState(false);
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
            <Head title={`Lead — ${lead.name}`} />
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
                            <button
                                type="button"
                                onClick={() => setConfirming(true)}
                                className="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-red-600 text-white font-semibold hover:bg-red-700"
                            >
                                <Trash2 className="w-4 h-4" />
                                Apagar lead
                            </button>
                        </div>

                        <div className="bg-white rounded-xl shadow p-6 mb-6">
                            <h3 className="text-lg font-bold text-primary mb-4">Contactos</h3>
                            <dl className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <Field label="Nome">{lead.name}</Field>
                                <Field label="Email">
                                    <a href={`mailto:${lead.email}`} className="text-primary hover:underline">
                                        {lead.email}
                                    </a>
                                </Field>
                                <Field label="Telefone">
                                    <a href={`tel:${lead.phone}`} className="text-primary hover:underline">
                                        {lead.phone}
                                    </a>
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

                        <div className="bg-white rounded-xl shadow p-6">
                            <h3 className="text-lg font-bold text-primary mb-4">Consentimentos</h3>
                            <div className="space-y-2">
                                <ConsentRow label="Tratamento de dados:" granted={lead.data_consent} />
                                <ConsentRow label="Política de privacidade:" granted={lead.privacy_consent} />
                                <ConsentRow label="Comunicações comerciais:" granted={lead.marketing_consent} />
                            </div>
                            {/* Honestidade sobre a prova: o formulário público não recolhe
                                assinatura, IP nem user agent, por isso a única evidência
                                que existe é o momento da submissão. Dizê-lo é melhor do
                                que deixar quem lê supor que há mais. */}
                            <p className="mt-4 text-sm text-gray-600">
                                Evidência disponível: os consentimentos foram registados no momento
                                da submissão do formulário, em{" "}
                                <strong>{formatDateTime(lead.created_at)}</strong>. O formulário
                                público não recolhe assinatura nem dados de dispositivo, pelo que não
                                existe outra prova associada.
                            </p>
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>

            <DeleteConfirmationDialog
                isOpen={confirming}
                onClose={() => setConfirming(false)}
                onConfirm={confirmDelete}
                loading={deleting}
                title="Apagar lead"
                itemName={lead.name}
                itemType="lead"
                confirmText="Apagar Definitivamente"
                description={`Vai apagar definitivamente a lead de "${lead.name}" (${lead.email}), incluindo os dados da simulação. Fica registado quem apagou e quando, sem guardar os dados pessoais. Esta ação não pode ser desfeita.`}
            />
        </>
    );
}
