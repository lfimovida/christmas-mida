import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import MeetingCosts from "@/Components/Mida/MeetingCosts";
import MeetingNavigation from "@/Components/Mida/MeetingNavigation";
import { handleToast } from "@/Components/toast";
import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import { useEffect } from "react";
import { meetingDate, statusClass } from "@/lib/midaMeetings";

// LF-100512 — «Reuniões da Mida»: enviar a Mida a uma reunião e as três
// listas (a decorrer, agendadas, terminadas). Quem entra decide a
// MidaMeetingPolicy (Definições Gerais, por omissão CEO e SuperAdmin).
function MeetingList({ title, items, empty }) {
    return (
        <section className="mb-8" aria-label={title}>
            <h2 className="text-xl font-bold text-primary mb-3">{title}</h2>
            {items.length === 0 ? (
                <div className="bg-white rounded-lg shadow-sm p-6 text-center text-gray-600">{empty}</div>
            ) : (
                <ul className="bg-white rounded-lg shadow-sm divide-y divide-gray-100">
                    {items.map((m) => (
                        <li key={m.uuid}>
                            <Link
                                href={route("mida-meetings.show", m.uuid)}
                                className="flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-4 px-4 py-4 hover:bg-gray-50"
                            >
                                <span className="flex-1 min-w-0">
                                    <span className="block font-semibold text-gray-900 truncate">{m.title}</span>
                                    <span className="block text-xs text-gray-500">
                                        {m.platform_label} · {m.variant_label}
                                        {m.requested_by ? ` · pedida por ${m.requested_by}` : ""}
                                        {" · "}
                                        {meetingDate(m.started_at || m.created_at)}
                                    </span>
                                </span>
                                {m.has_minutes && <span className="text-xs text-gray-600">Ata pronta</span>}
                                <span className={`text-xs font-semibold px-2 py-1 rounded-full ${statusClass(m.status)}`}>
                                    {m.status_label}
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

export default function MidaReunioesIndex({ auth, finance = null, live = [], scheduled = [], finished = [], workerConfigured = false, platforms = [], variants = [], informationNotice = {}, authorityNotice = {} }) {
    const { flash, routeAccess = {} } = usePage().props;
    const form = useForm({
        title: "",
        platform: platforms[0]?.value ?? "zoom",
        join_url: "",
        variant: variants[0]?.value ?? "web_gpu",
        suggestions_enabled: true,
        information_confirmed: false,
        information_version: informationNotice.version || "",
        authority_confirmed: false,
        authority_version: authorityNotice.version || "",
        invitee_emails: "",
    });

    useEffect(() => {
        if (flash?.success) handleToast({ message: flash.success, type: "success" });
        if (flash?.error) handleToast({ message: flash.error, type: "error" });
    }, [flash]);

    const submit = (e) => {
        e.preventDefault();
        form.transform((data) => ({ ...data, invitee_emails: String(data.invitee_emails || "").split(/[,;\n]+/).map((email) => email.trim()).filter(Boolean) }));
        form.post(route("mida-meetings.store"), {
            preserveScroll: true,
            onError: () => handleToast({ message: "Não foi possível enviar a Mida. Veja os campos.", type: "error" }),
        });
    };

    return (
        <>
            <Head title="Reuniões da Mida" />
            <AuthenticatedLayout user={auth.user} news={false}>
                <div className="py-10">
                    <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                        <MeetingNavigation active="meetings" />
                        <div className="mb-6">
                            <h1 className="text-3xl font-bold text-primary mb-1">Reuniões da Mida</h1>
                            <p className="text-gray-600">
                                Envie a Mida a uma reunião: ela ouve, responde quando a chamam e escreve a ata.
                                O conhecimento dela nas reuniões é só documentos e manuais, nunca dados de clientes.
                            </p>
                        </div>

                        <section className="bg-white rounded-lg shadow-sm p-6 mb-10" aria-label="Enviar a Mida a uma reunião">
                            <h2 className="text-xl font-bold text-primary mb-4">Enviar a Mida a uma reunião</h2>
                            {!workerConfigured && (
                                <p className="mb-4 rounded-md bg-amber-50 border border-amber-200 px-3 py-2 text-sm text-amber-800">
                                    Worker não configurado: neste ambiente a Mida não pode ser enviada a reuniões.
                                </p>
                            )}
                            <form onSubmit={submit} className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <label className="block sm:col-span-2">
                                    <span className="block text-sm font-medium text-gray-700 mb-1">Título</span>
                                    <input
                                        type="text"
                                        className="w-full rounded-md border-gray-300"
                                        value={form.data.title}
                                        onChange={(e) => form.setData("title", e.target.value)}
                                        maxLength={200}
                                        required
                                    />
                                    {form.errors.title && <span className="text-xs text-red-600">{form.errors.title}</span>}
                                </label>
                                <label className="block">
                                    <span className="block text-sm font-medium text-gray-700 mb-1">Plataforma</span>
                                    <select
                                        className="w-full rounded-md border-gray-300"
                                        value={form.data.platform}
                                        onChange={(e) => form.setData("platform", e.target.value)}
                                    >
                                        {platforms.map((p) => (
                                            <option key={p.value} value={p.value}>{p.label}</option>
                                        ))}
                                    </select>
                                    {form.errors.platform && <span className="text-xs text-red-600">{form.errors.platform}</span>}
                                </label>
                                <label className="block">
                                    <span className="block text-sm font-medium text-gray-700 mb-1">Variante</span>
                                    <select
                                        className="w-full rounded-md border-gray-300"
                                        value={form.data.variant}
                                        onChange={(e) => form.setData("variant", e.target.value)}
                                    >
                                        {variants.map((v) => (
                                            <option key={v.value} value={v.value}>{v.label}</option>
                                        ))}
                                    </select>
                                    {form.errors.variant && <span className="text-xs text-red-600">{form.errors.variant}</span>}
                                </label>
                                <label className="block sm:col-span-2">
                                    <span className="block text-sm font-medium text-gray-700 mb-1">Link da reunião</span>
                                    <input
                                        type="url"
                                        className="w-full rounded-md border-gray-300"
                                        placeholder="https://"
                                        value={form.data.join_url}
                                        onChange={(e) => form.setData("join_url", e.target.value)}
                                        required
                                    />
                                    {form.errors.join_url && <span className="text-xs text-red-600">{form.errors.join_url}</span>}
                                </label>
                                <label className="flex items-center gap-2 sm:col-span-2 text-sm text-gray-700">
                                    <input
                                        type="checkbox"
                                        checked={form.data.suggestions_enabled}
                                        onChange={(e) => form.setData("suggestions_enabled", e.target.checked)}
                                    />
                                    Sugestões proativas no chat da reunião
                                </label>
                                <label className="block sm:col-span-2">
                                    <span className="block text-sm font-medium text-neutral-700 mb-1">Emails dos convidados (um por linha ou separados por vírgula)</span>
                                    <textarea className="w-full rounded-lg border-neutral-300" value={form.data.invitee_emails} onChange={(e) => form.setData("invitee_emails", e.target.value)} rows={3} />
                                    <span className="text-xs text-neutral-500">Indique todos os convidados do convite; esta lista não é importada do Zoom. Para convidados sem perfil LF, fica preparado um aviso externo e a reunião aguarda a verificação do envio.</span>
                                    {form.errors.invitee_emails && <span className="block text-xs text-red-600">{form.errors.invitee_emails}</span>}
                                </label>
                                <label className="flex items-start gap-2 sm:col-span-2 text-sm text-neutral-700">
                                    <input type="checkbox" className="mt-1" checked={form.data.information_confirmed} onChange={(e) => form.setData("information_confirmed", e.target.checked)} required />
                                    <span>{informationNotice.text}</span>
                                </label>
                                {form.errors.information_confirmed && <span className="text-xs text-red-600 sm:col-span-2">{form.errors.information_confirmed}</span>}
                                {form.errors.information_version && <span className="text-xs text-red-600 sm:col-span-2">O texto de informação mudou. Atualize a página antes de confirmar.</span>}
                                <label className="flex items-start gap-2 sm:col-span-2 text-sm text-neutral-700">
                                    <input type="checkbox" className="mt-1" name="authority_confirmed" checked={form.data.authority_confirmed} onChange={(e) => form.setData("authority_confirmed", e.target.checked)} required />
                                    <span>{authorityNotice.text}</span>
                                </label>
                                {form.errors.authority_confirmed && <span className="text-xs text-red-600 sm:col-span-2">{form.errors.authority_confirmed}</span>}
                                {form.errors.authority_version && <span className="text-xs text-red-600 sm:col-span-2">O texto da declaração mudou. Atualize a página antes de confirmar.</span>}
                                <p className="text-xs text-neutral-600 sm:col-span-2">Estas declarações ficam registadas em seu nome e não constituem consentimento individual de cada participante. A segunda é o que autoriza a Mida a entrar e a gravar esta reunião: sem ela a Mida não é enviada. O organizador recebe também o aviso no perfil.</p>
                                <div className="sm:col-span-2">
                                    <PrimaryButton type="submit" disabled={form.processing || !workerConfigured}>
                                        Enviar a Mida
                                    </PrimaryButton>
                                </div>
                            </form>
                        </section>

                        {finance && (
                            <label className="block text-sm text-gray-600 mb-3">
                                Mês (UTC)
                                <input type="month" className="ml-3 rounded-md border-gray-300 text-sm"
                                    value={finance.from.slice(0, 7)}
                                    onChange={(e) => e.target.value && router.get(route("mida-meetings.index"), { month: e.target.value }, { preserveScroll: true })} />
                            </label>
                        )}
                        <MeetingCosts finance={finance} compact title="Resumo mensal de custos" financeLink={!!routeAccess.midaMeetingFinance} />
                        <MeetingList title="A decorrer" items={live} empty="Nenhuma reunião a decorrer." />
                        <MeetingList title="Agendadas" items={scheduled} empty="Nenhuma reunião agendada." />
                        <MeetingList title="Terminadas" items={finished} empty="Ainda não há reuniões terminadas." />
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
