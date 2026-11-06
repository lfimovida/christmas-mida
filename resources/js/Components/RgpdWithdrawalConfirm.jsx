import { useEffect } from "react";
import { useForm } from "@inertiajs/react";
import { Button } from "@/Components/ui/button";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

/**
 * LF-100642 — o passo que confirma a retirada do consentimento RGPD, comum ao
 * crédito e ao imobiliário: o código de uso único enviado ao titular ou, onde o
 * código não pode chegar (tipo de email desligado, sem endereço válido, envio
 * falhado), o NIF escrito à mão. Quem decide é o servidor (`confirmation.method`).
 */
export default function RgpdWithdrawalConfirm({ confirmation, submitUrl, sendCodeUrl, helpContact, onCancel, onSuccess, onBusyChange, nifHint }) {
    const form = useForm({ code: "", nif: "" });
    const sendForm = useForm({});

    const usesCode = confirmation?.method === "code";
    const codeSent = usesCode && confirmation?.codeSent;

    const sendCode = () => {
        form.clearErrors();
        sendForm.post(sendCodeUrl, { preserveScroll: true, preserveState: true });
    };

    const submit = (e) => {
        e.preventDefault();
        form.post(submitUrl, { preserveScroll: true, preserveState: true, onSuccess });
    };

    const error = form.errors.code || form.errors.nif || form.errors.rgpd_withdraw || sendForm.errors.code;
    const busy = form.processing || sendForm.processing;

    useEffect(() => { onBusyChange?.(busy); }, [busy, onBusyChange]);

    return (
        <form onSubmit={submit}>
            {usesCode && !codeSent && (
                <p id="rgpd-withdraw-hint" className="mb-4 text-xs leading-relaxed text-neutral-600">
                    Para confirmar que é o próprio, enviamos um código de uso único para {confirmation.emailHint}.
                </p>
            )}
            {codeSent && (
                <>
                    <p id="rgpd-withdraw-hint" className="mb-4 text-xs leading-relaxed text-neutral-600">
                        Enviámos um código de 6 dígitos para {confirmation.emailHint}. É válido durante 15 minutos e só pode ser utilizado uma vez.
                    </p>
                    <input
                        type="text"
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        maxLength={6}
                        placeholder="Código (6 dígitos)"
                        aria-label="Código de confirmação"
                        aria-describedby="rgpd-withdraw-hint"
                        aria-invalid={error ? true : undefined}
                        value={form.data.code}
                        onChange={(e) => form.setData("code", e.target.value.replace(/\D/g, ""))}
                        className={cn(fieldClass({ size: "lg", invalid: !!error }), "bg-white w-full text-center")}
                        required
                        autoFocus
                        data-autofocus
                    />
                </>
            )}
            {!usesCode && (
                <>
                    {confirmation?.sendFailed && (
                        <p className="mb-2 text-xs leading-relaxed text-neutral-600">
                            Não foi possível enviar o código por email neste momento. Para confirmar a retirada, indique o seu NIF.
                        </p>
                    )}
                    <p id="rgpd-withdraw-hint" className="mb-4 text-xs leading-relaxed text-neutral-600">{nifHint}</p>
                    <input
                        type="text"
                        inputMode="numeric"
                        maxLength={9}
                        placeholder="NIF (9 dígitos)"
                        aria-label="NIF"
                        aria-describedby="rgpd-withdraw-hint"
                        aria-invalid={error ? true : undefined}
                        value={form.data.nif}
                        onChange={(e) => form.setData("nif", e.target.value.replace(/\D/g, ""))}
                        className={cn(fieldClass({ size: "lg", invalid: !!error }), "bg-white w-full text-center")}
                        required
                        autoFocus
                        data-autofocus
                    />
                </>
            )}
            {error && <p className="mt-2 text-center text-xs text-danger">{error}</p>}
            {codeSent && (
                <p className="mt-3 text-center">
                    <button type="button" onClick={sendCode} disabled={busy} className="text-xs text-accent-ink underline hover:opacity-80 disabled:opacity-50">
                        Reenviar código
                    </button>
                </p>
            )}
            <p className="mt-3 text-xs leading-relaxed text-neutral-600">
                Já não tem acesso a este email? {helpContact} A equipa confirma a sua identidade e corrige o email do processo, para poder pedir um novo código.
            </p>
            <div className="mt-5 flex flex-col gap-2 sm:flex-row sm:justify-end">
                <Button variant="secondary" type="button" onClick={onCancel} disabled={busy}>
                    Cancelar
                </Button>
                {usesCode && !codeSent ? (
                    <Button variant="primary" type="button" onClick={sendCode} disabled={busy}>
                        {sendForm.processing ? "A enviar…" : "Enviar código"}
                    </Button>
                ) : (
                    <Button
                        type="submit"
                        variant="danger"
                        disabled={busy || (usesCode ? form.data.code.length !== 6 : form.data.nif.length !== 9)}
                    >
                        {form.processing ? "A retirar…" : "Confirmar retirada"}
                    </Button>
                )}
            </div>
        </form>
    );
}
