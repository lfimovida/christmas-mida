import { router } from "@inertiajs/react";
import { useState } from "react";

import InputError from "@/Components/InputError";

/**
 * LF-1164 — «Canal das notificações automáticas» no detalhe do processo.
 *
 * A Gestora de Crédito escolhe se as notificações automáticas ao cliente
 * (pedido e lembretes de RGPD e de documentos, respostas dos bancos, …) saem só
 * por email ou por email + WhatsApp. O servidor manda o estado inteiro
 * (ProcessNotificationChannels::stateFor): a escolha, o que sai de facto e
 * porque é que o WhatsApp não pode ser escolhido — nada disto é recalculado aqui.
 */
export const CHANNEL_OPTIONS = [
    { value: "email", label: "Email" },
    { value: "email_whatsapp", label: "Email + WhatsApp" },
];

export function whatsappBlockedMessage(reason) {
    switch (reason) {
        case "whatsapp_off":
            return "Indisponível — o WhatsApp está desligado na plataforma.";
        case "no_consent":
            return "Indisponível — nenhum titular autorizou o WhatsApp (pode autorizar ao assinar o RGPD, ou regista a autorização no cartão do titular).";
        default:
            return null;
    }
}

export function effectiveLine(state) {
    if (!state) return null;
    if (state.effective === "email_whatsapp") {
        return "Hoje: email a todos os titulares e WhatsApp a quem o autorizou.";
    }
    if (state.choice === "email_whatsapp") {
        return "Hoje: só email — o WhatsApp está escolhido mas indisponível.";
    }
    return "Hoje: só email, mesmo para quem autorizou o WhatsApp.";
}

export default function NotificationChannelCard({ proposalId, state }) {
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);

    if (!state) return null;

    const blockedMessage = whatsappBlockedMessage(state.whatsapp_blocked_reason);

    const choose = (value) => {
        if (!state.can_edit || saving || value === state.choice) return;
        if (value === "email_whatsapp" && state.whatsapp_blocked_reason) return;
        setSaving(true);
        setError(null);
        router.put(
            route("process.notification-channel.update", proposalId),
            { channel: value },
            {
                preserveScroll: true,
                onError: (errors) => setError(errors.channel || "Não foi possível guardar o canal."),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <section
            id="notification-channel"
            className="mb-6 sm:mb-8 rounded-lg border border-neutral-200 bg-white p-4 sm:p-5"
            aria-labelledby="notification-channel-title"
        >
            <h3 id="notification-channel-title" className="font-semibold text-neutral-900">
                Canal das notificações automáticas
            </h3>
            <p className="mt-1 text-sm text-neutral-600">
                Por onde o cliente recebe os pedidos e lembretes de RGPD e de
                documentos e as restantes notificações automáticas deste
                processo.
            </p>

            <div role="radiogroup" aria-label="Canal das notificações automáticas" className="mt-4 flex flex-col sm:flex-row gap-2 sm:gap-3">
                {CHANNEL_OPTIONS.map(({ value, label }) => {
                    const selected = state.choice === value;
                    const blocked = value === "email_whatsapp" && !!state.whatsapp_blocked_reason;
                    const disabled = !state.can_edit || saving || blocked;
                    return (
                        <button
                            key={value}
                            type="button"
                            role="radio"
                            aria-checked={selected}
                            aria-disabled={disabled}
                            disabled={disabled && !selected}
                            title={blocked ? blockedMessage : undefined}
                            onClick={() => choose(value)}
                            className={`rounded-lg border px-4 py-2 text-sm font-medium text-left transition-colors ${
                                selected
                                    ? "border-accent bg-accent text-accent-foreground"
                                    : "border-neutral-200 bg-neutral-50 text-neutral-800 hover:bg-neutral-100"
                            } ${disabled && !selected ? "opacity-50 cursor-not-allowed" : ""}`}
                        >
                            {label}
                        </button>
                    );
                })}
            </div>

            {blockedMessage && (
                <p className="mt-3 text-sm text-neutral-600" data-testid="notification-channel-blocked">
                    Email + WhatsApp: {blockedMessage}
                </p>
            )}
            <p className="mt-2 text-sm text-neutral-800" data-testid="notification-channel-effective">
                {effectiveLine(state)}
            </p>
            {state.set_by && state.set_at && (
                <p className="mt-1 text-xs text-neutral-500">
                    Escolhido por {state.set_by} a {state.set_at}.
                </p>
            )}
            {!state.can_edit && (
                <p className="mt-1 text-xs text-neutral-500">
                    Só a gestão de crédito muda este canal.
                </p>
            )}
            <InputError message={error} />
        </section>
    );
}
