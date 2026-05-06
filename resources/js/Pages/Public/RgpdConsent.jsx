import { router, useForm } from "@inertiajs/react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import PrimaryButton from "@/Components/PrimaryButton";
import SeoHead from "@/Components/SeoHead";

export default function RgpdConsent({ state, token, clientName, signedAt, rejectedAt }) {
    const { post, processing } = useForm();

    const submit = (e) => {
        e.preventDefault();
        post(route("public.rgpd.accept", { token }));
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

            <div className="w-full max-w-xl bg-white rounded-2xl shadow-md p-8">
                <div className="flex justify-center mb-6">
                    <ApplicationLogo className="h-14" />
                </div>

                {state === "pending" && (
                    <div>
                        <h1 className="text-2xl font-bold text-gray-800 mb-4">
                            Consentimento RGPD
                        </h1>
                        {clientName && (
                            <p className="text-gray-700 mb-2">Olá <strong>{clientName}</strong>,</p>
                        )}
                        <p className="text-gray-700 mb-4">
                            Para podermos analisar a sua proposta de financiamento, precisamos
                            do seu consentimento expresso para o tratamento dos seus dados
                            pessoais nos termos do Regulamento Geral de Proteção de Dados (RGPD).
                        </p>
                        <p className="text-gray-700 mb-6">
                            Ao clicar em <strong>Aceito o RGPD</strong>, autoriza o Grupo L&amp;F a
                            tratar os seus dados para efeitos da sua proposta. Pode retirar o
                            consentimento a qualquer momento contactando o seu consultor.
                        </p>

                        <form onSubmit={submit}>
                            <PrimaryButton
                                type="submit"
                                disabled={processing}
                                className="w-full justify-center"
                            >
                                {processing ? "A registar..." : "Aceito o RGPD"}
                            </PrimaryButton>
                        </form>
                    </div>
                )}

                {state === "accepted" && (
                    <div className="text-center">
                        <h1 className="text-2xl font-bold text-gray-800 mb-4">
                            Consentimento registado
                        </h1>
                        <p className="text-gray-700 mb-2">
                            Obrigado{clientName ? `, ${clientName}` : ""}. O seu consentimento
                            foi registado com sucesso.
                        </p>
                        {signedAt && (
                            <p className="text-gray-500 text-sm mt-4">
                                Registado em {formatDate(signedAt)}
                            </p>
                        )}
                    </div>
                )}

                {state === "expired" && (
                    <div className="text-center">
                        <h1 className="text-2xl font-bold text-gray-800 mb-4">
                            Pedido expirado
                        </h1>
                        <p className="text-gray-700 mb-2">
                            Este pedido de consentimento já expirou. A proposta foi
                            automaticamente recusada.
                        </p>
                        <p className="text-gray-700">
                            Se ainda pretende prosseguir, contacte o seu consultor para
                            iniciar um novo processo.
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
