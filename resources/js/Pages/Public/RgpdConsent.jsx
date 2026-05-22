import { router, useForm } from "@inertiajs/react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import SeoHead from "@/Components/SeoHead";

export default function RgpdConsent({ state, token, clientName, signedAt, rejectedAt, rejectedExplicit }) {
    const { post, processing } = useForm();

    const submit = (e) => {
        e.preventDefault();
        post(route("public.rgpd.accept", { token }));
    };

    const handleReject = () => {
        const ok = window.confirm(
            "Tens a certeza que pretendes RECUSAR o consentimento RGPD?\n\n" +
            "Esta acção não pode ser anulada e a tua proposta será imediatamente recusada."
        );
        if (!ok) return;
        post(route("public.rgpd.reject", { token }));
    };

    const formatDate = (iso) => {
        if (!iso) return "";
        try {
            return new Date(iso).toLocaleString("pt-PT");
        } catch {
            return iso;
        }
    };

    return (
        <div className="min-h-screen bg-[#B8E6F5] flex flex-col items-center justify-center px-4 py-10">
            <SeoHead title="Consentimento RGPD" />

            <div className="w-full max-w-2xl bg-white rounded-2xl shadow-md p-8 sm:p-12">
                <div className="flex justify-center mb-8">
                    <ApplicationLogo className="h-14" />
                </div>

                {state === "pending" && (
                    <div className="text-center">
                        <h1 className="text-2xl sm:text-3xl font-extrabold text-black mb-8">
                            A tua privacidade é importante para nós
                        </h1>

                        <h2 className="text-xl sm:text-2xl font-bold text-black mb-6">
                            Olá{clientName ? `, ${clientName}` : ""}!
                        </h2>

                        <p className="text-gray-700 leading-relaxed mb-6">
                            Para podermos analisar e dar seguimento ao teu pedido de
                            análise de crédito, precisamos da tua autorização para
                            tratar os teus dados pessoais.
                        </p>

                        {/* Lista de dados (transparência RGPD Art. 13) */}
                        <p className="text-gray-700 mb-3">
                            Lista de dados que vais consentir que tratemos:
                        </p>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 max-w-md mx-auto mb-8">
                            {["Nome", "Email", "NIF", "Contacto Telefónico"].map((label) => (
                                <div
                                    key={label}
                                    className="bg-gray-200 rounded-full px-6 py-2.5 text-sm text-gray-800"
                                >
                                    {label}
                                </div>
                            ))}
                        </div>

                        <form onSubmit={submit}>
                            <button
                                type="submit"
                                disabled={processing}
                                className="bg-[#C5933A] text-black font-bold px-10 py-4 rounded-full hover:bg-[#B5832E] transition-colors disabled:opacity-50 disabled:cursor-not-allowed text-base"
                            >
                                {processing ? "A registar…" : "Autorizar e avançar"}
                            </button>
                        </form>

                        <p className="text-xs sm:text-sm text-gray-600 leading-relaxed mt-8">
                            Ao clicar em "Autorizar e avançar", permites que a{" "}
                            <strong className="text-black">Liberdade Financeira Lda.</strong> utilize
                            as tuas informações exclusivamente para os fins desta proposta de crédito
                            — incluindo a partilha com os mutuantes parceiros indicados no rodapé —
                            de acordo com a nossa{" "}
                            <a
                                href={route("privacy-policy")}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="text-[#C5933A] font-bold underline"
                            >
                                Política de Privacidade
                            </a>.
                        </p>

                        <p className="text-xs sm:text-sm text-gray-600 leading-relaxed mt-4">
                            Poderás{" "}
                            <strong className="text-[#C5933A]">retirar o teu consentimento</strong>{" "}
                            através do email de confirmação ou contactando o consultor responsável
                            pelo teu processo.
                        </p>

                        <button
                            type="button"
                            onClick={handleReject}
                            disabled={processing}
                            className="mt-6 text-[#C5933A] underline text-sm font-semibold hover:opacity-80 disabled:opacity-50 disabled:cursor-not-allowed"
                        >
                            Não autorizo
                        </button>
                    </div>
                )}

                {state === "accepted" && (
                    <div className="text-center">
                        <h1 className="text-2xl sm:text-3xl font-extrabold text-black mb-6">
                            Consentimento registado
                        </h1>
                        <p className="text-gray-700 mb-2">
                            Obrigado{clientName ? `, ${clientName}` : ""}! O teu consentimento
                            foi registado com sucesso.
                        </p>
                        {signedAt && (
                            <p className="text-gray-500 text-sm mt-4">
                                Registado em {formatDate(signedAt)}
                            </p>
                        )}

                        {/* Bloco destacado da retirada do consentimento (RGPD Art. 7.3) */}
                        <div className="border-2 border-[#C5933A] rounded-lg p-4 sm:p-5 mt-8 text-left">
                            <p className="text-gray-900 text-sm leading-relaxed m-0">
                                <strong className="text-[#C5933A]">Direito de retirada:</strong>{" "}
                                podes retirar o teu consentimento a qualquer momento, contactando
                                o consultor responsável pelo teu processo. A retirada não afeta
                                a licitude do tratamento já efetuado com base no consentimento
                                anteriormente dado.
                            </p>
                        </div>
                    </div>
                )}

                {state === "expired" && (
                    <div className="text-center">
                        <h1 className="text-2xl sm:text-3xl font-extrabold text-black mb-6">
                            {rejectedExplicit ? "Consentimento recusado" : "Pedido expirado"}
                        </h1>
                        <p className="text-gray-700 mb-2">
                            {rejectedExplicit
                                ? "A tua recusa do consentimento RGPD foi registada. A proposta foi recusada."
                                : "Este pedido de consentimento já expirou. A proposta foi automaticamente recusada."}
                        </p>
                        <p className="text-gray-700">
                            Se mudaste de ideias e ainda pretendes prosseguir, contacta o teu
                            consultor para iniciar um novo processo.
                        </p>
                        {rejectedAt && (
                            <p className="text-gray-500 text-sm mt-4">
                                Recusada em {formatDate(rejectedAt)}
                            </p>
                        )}
                    </div>
                )}
            </div>
        </div>
    );
}
