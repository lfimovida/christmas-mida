import { Head } from "@inertiajs/react";
import GuestLayout from "@/Layouts/GuestLayout";
import { Link } from "@inertiajs/react";
import TextInput from "@/Components/TextInput";
import { useState } from "react";
import { Button } from "@headlessui/react";

export default function PublicSimulationsIndex({ simulations: grantedSimulations = null, accessPending = false, accessLinkInvalid = false, accessNeedsCookies = false }) {
    const [email, setEmail] = useState("");
    // LF-100637 — a lista só chega depois de usado o link enviado por email
    // (ou, ao voltar de um detalhe, o que esta sessão já abriu).
    const [simulations, setSimulations] = useState(
        grantedSimulations && grantedSimulations.length > 0 ? grantedSimulations : null
    );
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(
        accessNeedsCookies
            ? "Para abrir o link, o seu navegador tem de aceitar cookies deste site. Ative os cookies e abra novamente o link do email."
            : accessLinkInvalid ? "Este link já foi usado ou expirou. Peça um novo link abaixo." : ""
    );
    const [message, setMessage] = useState("");
    const [pendingLink, setPendingLink] = useState(accessPending);

    const handleSearch = async (e) => {
        e.preventDefault();
        setLoading(true);
        setError("");
        setMessage("");

        try {
            const response = await window.axios.post(route("simulations.public"), { email });

            const result = response.data;

            if (result.success) {
                setMessage(result.message || "");
            } else {
                setError(result.error || "Erro ao pedir o link de acesso.");
            }
        } catch (err) {
            setError(err.response?.data?.error || "Erro ao pedir o link de acesso. Tente novamente.");
        } finally {
            setLoading(false);
        }
    };

    // LF-100637 — abrir o link não o gasta (os leitores de email abrem-no
    // antes da pessoa); é este botão que o usa.
    const handleUseLink = async () => {
        setLoading(true);
        setError("");

        try {
            const response = await window.axios.post(route("simulations.public.access.use"));
            setSimulations(response.data.simulations || []);
        } catch (err) {
            setError(err.response?.data?.error || "Erro ao abrir as simulações. Tente novamente.");
        } finally {
            setPendingLink(false);
            setLoading(false);
        }
    };

    const formatDate = (dateString) => {
        if (!dateString) return "";
        try {
            return new Date(dateString).toLocaleDateString("pt-PT", {
                day: "2-digit",
                month: "2-digit",
                year: "numeric",
                hour: "2-digit",
                minute: "2-digit",
            });
        } catch {
            return dateString;
        }
    };

    const getSimulationTypeName = (type) => {
        const types = {
            vp: "Vida Pleno",
            vh: "Vida Habitação",
            health: "Saúde",
            "personal-accidents": "Acidentes Pessoais",
        };
        return types[type] || type;
    };

    return (
        <>
            <Head title="Consultar Simulações" />
            <GuestLayout title="Consultar Simulações">
                <div className="pt-6 md:pt-12 px-4 md:px-8 lg:px-40">
                    {/* LF-100369 F2 — o título é o <h1> do GuestLayout; o repetido saiu. */}

                    {pendingLink && (
                        <div className="bg-white rounded-2xl p-6 md:p-8 mb-8 text-center">
                            <p className="text-neutral-700 mb-6">
                                Clique no botão para ver as simulações associadas ao seu email.
                            </p>
                            <Button
                                type="button"
                                onClick={handleUseLink}
                                disabled={loading}
                                className="bg-accent hover:bg-accent-hover text-accent-foreground p-3 md:p-4 text-lg md:text-2xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto disabled:opacity-50"
                            >
                                {loading ? "A ABRIR..." : "VER AS MINHAS SIMULAÇÕES"}
                            </Button>
                        </div>
                    )}

                    <form onSubmit={handleSearch} className="mb-8">
                        <div className="bg-white rounded-2xl p-6 md:p-8">
                            {/* LF-100637 — só o email: é para ele que vai o link de acesso. */}
                            <div className="mb-6">
                                <TextInput
                                    name="email"
                                    title="EMAIL"
                                    className="bg-neutral-100 text-primary p-4"
                                    value={email}
                                    onChange={(e) => setEmail(e.target.value)}
                                    type="email"
                                    required
                                />
                            </div>
                            {error && (
                                <div className="mb-4 p-4 bg-red-100 text-red-700 rounded-lg">
                                    {error}
                                </div>
                            )}
                            {message && (
                                <div className="mb-4 p-4 bg-neutral-100 text-primary rounded-lg" role="status">
                                    {message}
                                </div>
                            )}
                            <div className="flex justify-center">
                                <Button
                                    type="submit"
                                    disabled={loading}
                                    className="bg-accent hover:bg-accent-hover text-accent-foreground p-3 md:p-4 text-lg md:text-2xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto disabled:opacity-50"
                                >
                                    {loading && !pendingLink ? "A ENVIAR..." : "RECEBER LINK DE ACESSO"}
                                </Button>
                            </div>
                        </div>
                    </form>

                    {simulations && (
                        <div className="bg-white rounded-2xl p-6 md:p-8">
                            <h2 className="text-xl md:text-2xl font-bold text-primary mb-6">
                                Simulações Encontradas ({simulations.length})
                            </h2>
                            {simulations.length === 0 ? (
                                <p className="text-neutral-700">Nenhuma simulação encontrada para este email.</p>
                            ) : (
                                <div className="space-y-4">
                                    {simulations.map((simulation) => (
                                        <div
                                            key={simulation.id}
                                            className="border-2 border-neutral-100 rounded-lg p-4 hover:border-primary transition-colors"
                                        >
                                            <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                                                <div>
                                                    <h3 className="font-bold text-lg text-primary">
                                                        {getSimulationTypeName(simulation.simulation_type)}
                                                    </h3>
                                                    <p className="text-sm text-neutral-700">
                                                        Criada em: {formatDate(simulation.created_at)}
                                                    </p>
                                                    {simulation.premium_fractioned && (
                                                        <p className="text-sm text-neutral-700">
                                                            Prémio: {new Intl.NumberFormat("pt-PT", {
                                                                style: "currency",
                                                                currency: "EUR",
                                                            }).format(simulation.premium_fractioned)}
                                                        </p>
                                                    )}
                                                </div>
                                                {/* LF-100143 — a listagem já não recebe o public_token
                                                    (é a credencial permanente da simulação): abre-se
                                                    pelo id, autorizado pela própria sessão que fez a
                                                    consulta. */}
                                                <Link
                                                    href={route("simulations.public.lookup-view", simulation.id)}
                                                    className="bg-primary hover:bg-primary-hover text-white px-6 py-2 rounded-full font-bold transition-colors"
                                                >
                                                    VER DETALHES
                                                </Link>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}
                </div>
            </GuestLayout>
        </>
    );
}










