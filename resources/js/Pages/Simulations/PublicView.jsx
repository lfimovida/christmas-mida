import { Head, Link } from "@inertiajs/react";
import GuestLayout from "@/Layouts/GuestLayout";

export default function PublicSimulationView({ simulation }) {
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

    const formatCurrency = (value) => {
        if (!value) return "N/A";
        return new Intl.NumberFormat("pt-PT", {
            style: "currency",
            currency: "EUR",
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        }).format(value);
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

    const formData = simulation.form_data || {};
    const apiResponse = simulation.api_response || {};

    return (
        <>
            <Head title={`Simulação - ${getSimulationTypeName(simulation.simulation_type)}`}>
                {/* LF-100369 G5 — URL com token: fora dos índices. */}
                <meta name="robots" content="noindex, nofollow" />
            </Head>
            <GuestLayout title="Detalhes da Simulação">
                <div className="pt-6 md:pt-12 px-4 md:px-8 lg:px-40">
                    <div className="mb-6">
                        <Link
                            href={route("simulations.public")}
                            className="text-primary hover:text-accent-ink font-bold"
                        >
                            ← Voltar à pesquisa
                        </Link>
                    </div>

                    <section className="flex justify-center mb-8">
                        <div className="w-full flex justify-between items-center">
                            <h1 className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                                DETALHES DA SIMULAÇÃO
                            </h1>
                        </div>
                    </section>

                    <div className="bg-white rounded-3xl p-6 md:p-8 mb-6">
                        <h2 className="text-xl md:text-2xl font-bold text-primary mb-6">
                            {getSimulationTypeName(simulation.simulation_type)}
                        </h2>
                        
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">
                            <div>
                                <p className="text-sm text-gray-600 mb-1">Data da Simulação</p>
                                <p className="font-semibold text-primary">
                                    {formatDate(simulation.created_at)}
                                </p>
                            </div>
                            {simulation.email && (
                                <div>
                                    <p className="text-sm text-gray-600 mb-1">Email</p>
                                    <p className="font-semibold text-primary">{simulation.email}</p>
                                </div>
                            )}
                            {simulation.phone && (
                                <div>
                                    <p className="text-sm text-gray-600 mb-1">Telefone</p>
                                    <p className="font-semibold text-primary">{simulation.phone}</p>
                                </div>
                            )}
                        </div>

                        {(simulation.premium_total || simulation.premium_fractioned) && (
                            <div className="border-t pt-6 mb-6">
                                <h3 className="text-lg font-bold text-primary mb-4">Resumo Financeiro</h3>
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    {simulation.premium_total && (
                                        <div>
                                            <p className="text-sm text-gray-600 mb-1">Prémio Total Anual</p>
                                            <p className="text-xl font-bold text-primary">
                                                {formatCurrency(simulation.premium_total)}
                                            </p>
                                        </div>
                                    )}
                                    {simulation.premium_fractioned && (
                                        <div>
                                            <p className="text-sm text-gray-600 mb-1">Prémio Fracionado</p>
                                            <p className="text-xl font-bold text-primary">
                                                {formatCurrency(simulation.premium_fractioned)}
                                            </p>
                                        </div>
                                    )}
                                </div>
                            </div>
                        )}

                        <div className="border-t pt-6">
                            <h3 className="text-lg font-bold text-primary mb-4">Dados do Formulário</h3>
                            <div className="bg-gray-50 rounded-lg p-4">
                                <pre className="text-xs overflow-auto">
                                    {JSON.stringify(formData, null, 2)}
                                </pre>
                            </div>
                        </div>

                        {apiResponse && Object.keys(apiResponse).length > 0 && (
                            <div className="border-t pt-6 mt-6">
                                <h3 className="text-lg font-bold text-primary mb-4">Resposta da API</h3>
                                <div className="bg-gray-50 rounded-lg p-4">
                                    <pre className="text-xs overflow-auto">
                                        {JSON.stringify(apiResponse, null, 2)}
                                    </pre>
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            </GuestLayout>
        </>
    );
}










