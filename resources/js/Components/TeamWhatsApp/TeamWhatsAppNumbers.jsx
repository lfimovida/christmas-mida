// LF-100389 (fase 1) — números de WhatsApp das equipas (Seguros, Imobiliário)
// nas Definições de email. Fase 1: só o número apresentado e «ativo»; nada é
// enviado. Sem a flag WHATSAPP_TEAMS_ENABLED o servidor manda null e isto não
// aparece.
import { useState } from "react";
import { router } from "@inertiajs/react";
import { FaWhatsapp } from "react-icons/fa";

export default function TeamWhatsAppNumbers({ teams }) {
    const [rows, setRows] = useState(() => Object.fromEntries((teams || []).map((t) => [t.team, { phone: t.phone || "", active: !!t.active }])));
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    if (!teams) return null;

    const set = (team, patch) => setRows((r) => ({ ...r, [team]: { ...r[team], ...patch } }));

    const save = (e) => {
        e.preventDefault();
        setSaving(true);
        setErrors({});
        router.put(route("admin.email-settings.whatsapp-teams"), { teams: rows }, {
            preserveScroll: true,
            only: ["whatsappTeams", "flash", "errors"],
            onError: (errs) => setErrors(errs),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <form onSubmit={save} className="bg-white rounded-2xl shadow-sm p-4 mb-6" data-testid="team-whatsapp-numbers">
            <h2 className="flex items-center gap-2 text-lg font-semibold text-neutral-900">
                <FaWhatsapp aria-hidden="true" className="text-emerald-600" /> WhatsApp das equipas
            </h2>
            <p className="mb-3 text-sm text-neutral-600">
                Um número por equipa, além do crédito. <strong>Modo de simulação:</strong> por agora nada é enviado aos clientes.
            </p>
            <div className="grid gap-3 md:grid-cols-2">
                {teams.map((t) => (
                    <div key={t.team} className="rounded-lg border border-neutral-200 p-3">
                        <label htmlFor={`team-wa-phone-${t.team}`} className="block text-sm font-bold text-neutral-800">{t.label}</label>
                        <input
                            id={`team-wa-phone-${t.team}`}
                            value={rows[t.team]?.phone ?? ""}
                            onChange={(e) => set(t.team, { phone: e.target.value })}
                            placeholder="+351 9xx xxx xxx"
                            inputMode="tel"
                            maxLength={20}
                            className="mt-1 min-h-[44px] w-full rounded-lg border border-neutral-300 px-3 text-sm"
                        />
                        {errors[`teams.${t.team}.phone`] && <p role="alert" className="mt-1 text-xs text-danger">{errors[`teams.${t.team}.phone`]}</p>}
                        <label className="mt-2 flex min-h-[44px] items-center gap-2 text-sm text-neutral-700">
                            <input type="checkbox" checked={!!rows[t.team]?.active} onChange={(e) => set(t.team, { active: e.target.checked })} />
                            Ativo
                        </label>
                    </div>
                ))}
            </div>
            <div className="mt-3 flex justify-end">
                <button type="submit" disabled={saving} className="min-h-[44px] rounded-full bg-emerald-600 px-5 text-sm font-bold text-white disabled:opacity-50">
                    {saving ? "A guardar…" : "Guardar números"}
                </button>
            </div>
        </form>
    );
}
