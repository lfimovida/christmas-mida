import { useForm } from "@inertiajs/react";
import { Button } from "@/Components/ui/button";
import { TONES } from "@/lib/statusStyles";
import { formatMoney, limitState, monthLabel, financeDate } from "@/lib/midaMeetingFinance";

const ROLE_LABELS = { CEO: "Todos os CEO", SuperAdmin: "Todos os SuperAdmin" };
const BAR = { neutral: "bg-accent", warning: "bg-warning", danger: "bg-danger" };

/** LF-1922: set the monthly limit of the Mida meetings account and who gets the alert (delivery stays off). */
export default function MonthlyLimit({ finance }) {
    const settings = finance?.limit_settings;
    const current = settings?.current;
    const evaluation = (finance?.reconciliation?.limits || []).find((limit) => limit.source === "screen");
    const state = limitState(evaluation);
    const tone = TONES[state.tone] || TONES.neutral;
    const form = useForm({ threshold: current?.threshold ?? "", basis: current?.basis ?? "estimated", roles: settings?.roles ?? [] });
    if (!settings) return null;

    const toggleRole = (role) => form.setData("roles", form.data.roles.includes(role) ? form.data.roles.filter((r) => r !== role) : [...form.data.roles, role]);
    const submit = (e) => {
        e.preventDefault();
        form.post(route("mida-meetings.finance-limit"), { preserveScroll: true });
    };

    return (
        <section aria-labelledby="limite-mensal" className="bg-white rounded-lg shadow-sm p-5 mb-6">
            <div className="flex flex-wrap justify-between items-start gap-3">
                <div>
                    <h2 id="limite-mensal" className="text-lg font-bold text-primary">Limites e alertas</h2>
                    <p className="text-sm text-neutral-600 mt-1">{monthLabel(finance.from)} (UTC)</p>
                </div>
                <span className={`rounded-full px-3 py-1 text-xs font-bold ${tone.bg} ${tone.text}`}>{state.text}</span>
            </div>

            {evaluation && (
                <div className="mt-4">
                    <div className="flex flex-wrap justify-between gap-2 text-sm">
                        <span>Consumo considerado ({evaluation.basis === "invoiced" ? "faturação importada" : "estimado"})</span>
                        <strong>{formatMoney(evaluation.amount, evaluation.currency)} / limite {formatMoney(evaluation.threshold, evaluation.currency)}</strong>
                    </div>
                    <div role="img" aria-label={state.percent === null ? "Consumo desconhecido" : `${state.percent}% do limite usado`} className="h-2.5 rounded-full bg-neutral-100 overflow-hidden mt-2">
                        <div className={`h-2.5 rounded-full ${BAR[state.tone] || BAR.neutral}`} style={{ width: state.width }} />
                    </div>
                    {evaluation.incomplete && <p className="text-xs text-neutral-600 mt-2">Há consumos ou preços incompletos: o valor real pode ser maior.</p>}
                </div>
            )}

            <form onSubmit={submit} className="border-t mt-5 pt-5 flex flex-col gap-5">
                <div className="grid sm:grid-cols-2 gap-5">
                    <div className="flex flex-col gap-1.5">
                        <label htmlFor="limite" className="text-sm font-bold">Limite mensal ({settings.currency})</label>
                        <input id="limite" type="number" min="0.01" step="0.01" inputMode="decimal" required
                            className="h-11 rounded-lg border-neutral-300 text-base"
                            value={form.data.threshold} onChange={(e) => form.setData("threshold", e.target.value)}
                            aria-invalid={!!form.errors.threshold} aria-describedby="limite-ajuda" />
                        <p id="limite-ajuda" className="text-xs text-neutral-600">Para a conta toda das reuniões. Fica em vigor a partir deste mês até ser alterado.</p>
                        {form.errors.threshold && <p role="alert" className="text-sm text-danger">{form.errors.threshold}</p>}
                    </div>
                    <fieldset className="flex flex-col gap-1.5">
                        <legend className="text-sm font-bold mb-1.5">Comparar com</legend>
                        {[["estimated", "Custo estimado (atualiza a cada reunião)"], ["invoiced", "Faturação importada (só depois da fatura)"]].map(([value, label]) => (
                            <label key={value} className="flex items-center gap-2 min-h-11 text-sm">
                                <input type="radio" name="basis" value={value} checked={form.data.basis === value} onChange={() => form.setData("basis", value)} />
                                {label}
                            </label>
                        ))}
                    </fieldset>
                </div>

                <fieldset className="flex flex-col gap-1.5">
                    <legend className="text-sm font-bold mb-1.5">Quem recebe o alerta por email</legend>
                    {Object.entries(ROLE_LABELS).map(([role, label]) => (
                        <label key={role} className="flex items-center gap-2 min-h-11 text-sm">
                            <input type="checkbox" checked={form.data.roles.includes(role)} onChange={() => toggleRole(role)} />
                            {label}
                        </label>
                    ))}
                    {!form.data.roles.length && <p className="text-sm text-neutral-700">Sem destinatários: o alerta fica só registado nesta página.</p>}
                    <p className="text-sm text-neutral-700">O alerta é preparado em três momentos: aos <strong>80%</strong> do limite, ao <strong>atingir</strong> e ao <strong>ultrapassar</strong>. Uma vez de cada, por mês.</p>
                    <p className="text-xs text-neutral-600">É a mesma lista de «Definições de email › Mida — Alerta Financeiro»: mudar aqui muda lá.</p>
                </fieldset>

                <p className="rounded-lg bg-neutral-50 px-4 py-3 text-sm text-neutral-700">
                    Envio de emails: <strong>desligado</strong>. Os alertas ficam registados nesta página; ligar o envio é uma decisão à parte.
                </p>

                <div className="flex flex-wrap items-center gap-3">
                    <Button type="submit" size="lg" disabled={form.processing}>Guardar limite</Button>
                    {form.isDirty && <Button type="button" variant="secondary" size="lg" onClick={() => { form.reset(); form.clearErrors(); }}>Cancelar</Button>}
                    {form.errors.roles && <p role="alert" className="text-sm text-danger">{form.errors.roles}</p>}
                    {form.recentlySuccessful && <p role="status" className="text-sm text-success">Limite guardado.</p>}
                </div>
            </form>

            <div className="border-t mt-5 pt-4">
                <h3 className="text-sm font-bold">Alterações</h3>
                {!settings.history.length && <p className="text-sm text-neutral-600 mt-2">Ainda sem limite definido no ecrã.</p>}
                {settings.history.map((change, i) => (
                    <p key={i} className="text-sm text-neutral-700 mt-2">
                        {financeDate(change.at)} · Limite {formatMoney(change.threshold, settings.currency)} ({change.basis === "invoiced" ? "faturação importada" : "custo estimado"}), a partir de {monthLabel(change.from)}{change.by ? ` · por ${change.by}` : ""}
                    </p>
                ))}
            </div>
        </section>
    );
}
