import { useForm } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";

export default function RgpdConsent({ state, token, clientName, clientData, signedAt, rejectedAt, rejectedExplicit }) {
    const { data, setData, post, processing, errors } = useForm({
        name: clientData?.name || "",
        email: clientData?.email || "",
        nif: clientData?.nif || "",
        phone: clientData?.phone || "",
    });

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

    const pillClass =
        "w-full rounded-full bg-[#E6E6E6] px-6 py-3 text-center text-sm text-black placeholder-neutral-500 focus:outline-none focus:ring-2 focus:ring-[#E2A90C]";

    return (
        <div className="relative flex min-h-screen w-full items-center justify-center overflow-hidden bg-[#E6E6E6] px-4 py-10 font-sans">
            <SeoHead title="Consentimento RGPD" />

            {/* Logo dourado a sangrar no canto inferior direito do ecrã, por trás do cartão */}
            <img
                src="/img/rgpd-flame.webp"
                alt=""
                aria-hidden="true"
                className="pointer-events-none absolute bottom-0 right-[2%] z-0 w-[42%] max-w-[560px] translate-y-[16%] select-none"
            />

            {/* Cartão branco */}
            <div className="relative z-10 mx-auto w-full max-w-4xl rounded-[20px] bg-white px-6 py-12 text-center shadow-[0_12px_40px_rgba(0,0,0,0.08)] sm:px-16 sm:py-16">

                    {state === "pending" && (
                        <>
                            <h1 className="mb-8 text-2xl font-black text-black sm:text-4xl">
                                A tua privacidade é importante para nós
                            </h1>

                            <h2 className="mb-6 text-xl font-bold text-black sm:text-2xl">
                                Olá{clientName ? `, ${clientName}` : ""}!
                            </h2>

                            <p className="mx-auto mb-6 max-w-lg leading-relaxed text-neutral-700">
                                Para podermos analisar e dar seguimento ao teu pedido de
                                análise de crédito, precisamos da tua autorização para
                                tratar os teus dados pessoais.
                            </p>

                            <p className="mb-4 text-neutral-700">
                                Lista de dados que vais consentir que tratemos:
                            </p>

                            <form onSubmit={submit}>
                                <div className="mx-auto grid max-w-lg grid-cols-1 gap-3 sm:grid-cols-2">
                                    <div>
                                        <input
                                            id="name"
                                            type="text"
                                            aria-label="Nome"
                                            placeholder="Nome"
                                            required
                                            value={data.name}
                                            onChange={(e) => setData("name", e.target.value)}
                                            className={pillClass}
                                        />
                                        {errors.name && <p className="mt-1 px-3 text-left text-xs text-red-600">{errors.name}</p>}
                                    </div>

                                    <div>
                                        <input
                                            id="email"
                                            type="email"
                                            aria-label="Email"
                                            placeholder="Email"
                                            required
                                            value={data.email}
                                            onChange={(e) => setData("email", e.target.value)}
                                            className={pillClass}
                                        />
                                        {errors.email && <p className="mt-1 px-3 text-left text-xs text-red-600">{errors.email}</p>}
                                    </div>

                                    <div>
                                        <input
                                            id="nif"
                                            type="text"
                                            inputMode="numeric"
                                            maxLength={9}
                                            minLength={9}
                                            aria-label="NIF"
                                            placeholder="NIF"
                                            required
                                            title="O NIF deve ter 9 dígitos."
                                            value={data.nif}
                                            onChange={(e) => setData("nif", e.target.value.replace(/\D/g, ""))}
                                            className={pillClass}
                                        />
                                        {errors.nif && <p className="mt-1 px-3 text-left text-xs text-red-600">{errors.nif}</p>}
                                    </div>

                                    <div>
                                        <input
                                            id="phone"
                                            type="tel"
                                            aria-label="Contacto Telefónico"
                                            placeholder="Contacto Telefónico"
                                            required
                                            value={data.phone}
                                            onChange={(e) => setData("phone", e.target.value)}
                                            className={pillClass}
                                        />
                                        {errors.phone && <p className="mt-1 px-3 text-left text-xs text-red-600">{errors.phone}</p>}
                                    </div>
                                </div>

                                <button
                                    type="submit"
                                    disabled={processing}
                                    className="mt-7 rounded-full bg-[#E2A90C] px-10 py-3.5 text-base font-bold text-black transition-colors hover:bg-[#c8950a] disabled:cursor-not-allowed disabled:opacity-50"
                                >
                                    {processing ? "A registar…" : "Autorizar e avançar"}
                                </button>
                            </form>

                            <p className="mx-auto mt-7 max-w-xl text-xs leading-relaxed text-neutral-500">
                                Ao clicar em "Autorizar e avançar", permites que a{" "}
                                <strong className="font-bold text-black">Liberdade Financeira Lda.</strong> utilize
                                as tuas informações exclusivamente para os fins desta proposta de crédito
                                — incluindo a partilha com os mutuantes parceiros indicados no rodapé —
                                de acordo com a nossa{" "}
                                <a
                                    href={route("privacy-policy")}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="font-bold text-[#E2A90C] underline"
                                >
                                    Política de Privacidade
                                </a>.
                            </p>

                            <p className="mx-auto mt-3 max-w-xl text-xs leading-relaxed text-neutral-500">
                                Poderás{" "}
                                <strong className="font-bold text-[#E2A90C]">retirar o teu consentimento</strong>{" "}
                                através do email de confirmação ou contactando o consultor responsável
                                pelo teu processo.
                            </p>

                            <button
                                type="button"
                                onClick={handleReject}
                                disabled={processing}
                                className="mt-6 text-sm font-semibold text-[#E2A90C] underline hover:opacity-80 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                Não autorizo
                            </button>
                        </>
                    )}

                    {state === "accepted" && (
                        <>
                            <h1 className="mb-6 text-2xl font-black text-black sm:text-4xl">
                                Consentimento registado
                            </h1>
                            <h2 className="mb-5 text-xl font-bold text-black sm:text-2xl">
                                Obrigado{clientName ? `, ${clientName}` : ""}!
                            </h2>
                            <p className="mx-auto max-w-lg leading-relaxed text-neutral-700">
                                O teu consentimento foi registado com sucesso.
                            </p>

                            {/* Dados consentidos — prova do que o cliente autorizou tratar */}
                            <div className="mx-auto mt-7 max-w-md rounded-2xl bg-[#E6E6E6] p-5 text-left sm:p-6">
                                <p className="mb-3 text-center text-sm font-bold text-black">Dados que autorizaste a tratar</p>
                                <dl className="space-y-2 text-sm text-black">
                                    {clientData?.name && (
                                        <div><dt className="inline font-bold">Nome: </dt><dd className="inline">{clientData.name}</dd></div>
                                    )}
                                    {clientData?.email && (
                                        <div><dt className="inline font-bold">Email: </dt><dd className="inline break-all">{clientData.email}</dd></div>
                                    )}
                                    {clientData?.nif && (
                                        <div><dt className="inline font-bold">NIF: </dt><dd className="inline">{clientData.nif}</dd></div>
                                    )}
                                    {clientData?.phone && (
                                        <div><dt className="inline font-bold">Contacto Telefónico: </dt><dd className="inline">{clientData.phone}</dd></div>
                                    )}
                                </dl>
                            </div>

                            {/* Retirada do consentimento (RGPD Art. 7.3) — texto fino, como no design */}
                            <p className="mx-auto mt-6 max-w-xl text-xs leading-relaxed text-neutral-500">
                                Podes{" "}
                                <strong className="font-bold text-[#E2A90C]">retirar o teu consentimento</strong>{" "}
                                a qualquer momento a partir deste link, através do email de confirmação
                                ou contactando o consultor responsável pelo teu processo.
                            </p>

                            {signedAt && (
                                <p className="mt-10 text-sm text-neutral-400">
                                    Registado em {formatDate(signedAt)}
                                </p>
                            )}
                        </>
                    )}

                    {state === "expired" && (
                        <>
                            <h1 className="mb-6 text-2xl font-black text-black sm:text-4xl">
                                {rejectedExplicit ? "Consentimento recusado" : "Pedido expirado"}
                            </h1>
                            <p className="mx-auto mb-2 max-w-lg leading-relaxed text-neutral-700">
                                {rejectedExplicit
                                    ? "A tua recusa do consentimento RGPD foi registada. A proposta foi recusada."
                                    : "Este pedido de consentimento já expirou. A proposta foi automaticamente recusada."}
                            </p>
                            <p className="mx-auto max-w-lg leading-relaxed text-neutral-700">
                                Se mudaste de ideias e ainda pretendes prosseguir, contacta o teu
                                consultor para iniciar um novo processo.
                            </p>
                            {rejectedAt && (
                                <p className="mt-6 text-sm text-neutral-400">
                                    Recusada em {formatDate(rejectedAt)}
                                </p>
                            )}
                        </>
                    )}
                </div>
        </div>
    );
}
