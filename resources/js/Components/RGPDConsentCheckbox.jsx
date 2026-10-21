import { Link } from "@inertiajs/react";

export default function RGPDConsentCheckbox({
    checked,
    onChange,
    error,
    className = ""
}) {
    return (
        <div className={`space-y-3 ${className}`}>
            {/* Consent Checkbox */}
            <div className="flex items-start gap-3">
                <input
                    type="checkbox"
                    id="rgpd_consent"
                    checked={checked}
                    onChange={(e) => onChange(e.target.checked)}
                    className="mt-1 h-4 w-4 rounded-none border-neutral-200 text-accent-ink focus:ring-accent cursor-pointer"
                    required
                />
                <label htmlFor="rgpd_consent" className="text-sm text-neutral-700 leading-relaxed cursor-pointer">
                    Ao submeter este formulário, aceito o tratamento dos meus dados pessoais pelo{" "}
                    <span className="font-medium">GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA</span>, em conformidade com o RGPD.
                    Li e aceito a{" "}
                    <Link
                        href={route("privacy-policy")}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="text-accent-ink hover:underline font-medium"
                    >
                        Política de Privacidade
                    </Link>.
                </label>
            </div>

            {/* Error message */}
            {error && (
                <p className="text-sm text-red-600">{error}</p>
            )}

            {/* Explanatory text */}
            <p className="text-xs text-neutral-600 leading-relaxed">
                Após o envio deste formulário, a nossa equipa entrará em contacto consigo através dos meios indicados (telefone ou email) para dar seguimento ao seu pedido.
            </p>
        </div>
    );
}
