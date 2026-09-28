import { Head, Link } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";

export default function SimulationView({ auth, simulation, micrositeConsultorName = null, micrositeConsultorActive = false }) {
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
            <Head title={`Simulação - ${getSimulationTypeName(simulation.simulation_type)}`} />
            <AuthenticatedLayout
                user={auth.user}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Detalhes da Simulação
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                        <div className="mb-6">
                            <Link
                                href={route("simulations.index")}
                                className="text-primary hover:text-accent-ink font-bold"
                            >
                                ← Voltar à lista
                            </Link>
                        </div>

                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <div className="p-6 text-neutral-900">
                                <h1 className="text-3xl font-bold text-primary mb-6">
                                    {getSimulationTypeName(simulation.simulation_type)}
                                </h1>
                                
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">
                                    <div>
                                        <p className="text-sm text-neutral-700 mb-1">Data da Simulação</p>
                                        <p className="font-semibold text-primary">
                                            {formatDate(simulation.created_at)}
                                        </p>
                                    </div>
                                    {simulation.email && (
                                        <div>
                                            <p className="text-sm text-neutral-700 mb-1">Email</p>
                                            <p className="font-semibold text-primary">{simulation.email}</p>
                                        </div>
                                    )}
                                    {simulation.phone && (
                                        <div>
                                            <p className="text-sm text-neutral-700 mb-1">Telefone</p>
                                            <p className="font-semibold text-primary">{simulation.phone}</p>
                                        </div>
                                    )}
                                    {simulation.is_public && (
                                        <div>
                                            <p className="text-sm text-neutral-700 mb-1">Deseja ser contactado?</p>
                                            <p className="font-semibold text-primary">
                                                {simulation.wants_contact ? (
                                                    <span className="text-green-600">✓ Sim</span>
                                                ) : (
                                                    <span className="text-neutral-600">✗ Não</span>
                                                )}
                                            </p>
                                        </div>
                                    )}
                                </div>

                                {(simulation.premium_total || simulation.premium_fractioned) && (
                                    <div className="border-t pt-6 mb-6">
                                        <h3 className="text-lg font-bold text-primary mb-4">Resumo Financeiro</h3>
                                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                            {simulation.premium_total && (
                                                <div>
                                                    <p className="text-sm text-neutral-700 mb-1">Prémio Total Anual</p>
                                                    <p className="text-xl font-bold text-primary">
                                                        {formatCurrency(simulation.premium_total)}
                                                    </p>
                                                </div>
                                            )}
                                            {simulation.premium_fractioned && (
                                                <div>
                                                    <p className="text-sm text-neutral-700 mb-1">Prémio Fracionado</p>
                                                    <p className="text-xl font-bold text-primary">
                                                        {formatCurrency(simulation.premium_fractioned)}
                                                    </p>
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                )}

                                {/* LF-100331 — a simulação veio do microsite de um
                                    consultor: o nome dele (resolvido no servidor),
                                    numa linha própria, fora dos dados do cliente. */}
                                {micrositeConsultorName && (
                                    <div className="border-t pt-6 mb-6">
                                        <p className="text-sm text-neutral-700 mb-1">Consultor do microsite</p>
                                        <p className="font-semibold text-primary">
                                            {micrositeConsultorName}
                                            {!micrositeConsultorActive && (
                                                <span className="ml-1 font-normal text-neutral-600">(já não é consultor)</span>
                                            )}
                                        </p>
                                    </div>
                                )}

                                <div className="border-t pt-6">
                                    <h3 className="text-lg font-bold text-primary mb-4">Dados do Formulário</h3>
                                    <div className="bg-neutral-50 rounded-lg p-4">
                                        {Object.keys(formData).length > 0 ? (
                                            <div className="space-y-3">
                                                {Object.entries(formData).map(([key, value]) => {
                                                    // Skip null, empty strings, and empty arrays
                                                    if (value === null || value === '' || (Array.isArray(value) && value.length === 0)) {
                                                        return null;
                                                    }
                                                    
                                                    // Format the key name
                                                    const formatKey = (k) => {
                                                        return k
                                                            .replace(/([A-Z])/g, ' $1')
                                                            .replace(/^./, str => str.toUpperCase())
                                                            .trim();
                                                    };
                                                    
                                                    // Format the value
                                                    const formatValue = (v) => {
                                                        if (v === null || v === undefined) return 'N/A';
                                                        if (typeof v === 'boolean') return v ? 'Sim' : 'Não';
                                                        if (Array.isArray(v)) {
                                                            if (v.length === 0) return 'Nenhum';
                                                            return v.join(', ');
                                                        }
                                                        if (typeof v === 'object') {
                                                            return JSON.stringify(v, null, 2);
                                                        }
                                                        // Format dates
                                                        if (typeof v === 'string' && v.match(/^\d{4}-\d{2}-\d{2}/)) {
                                                            try {
                                                                return formatDate(v);
                                                            } catch {
                                                                return v;
                                                            }
                                                        }
                                                        return String(v);
                                                    };
                                                    
                                                    return (
                                                        <div key={key} className="border-b border-neutral-100 pb-2 last:border-b-0">
                                                            <p className="text-sm font-semibold text-neutral-800 mb-1">
                                                                {formatKey(key)}:
                                                            </p>
                                                            <p className="text-sm text-neutral-900 ml-4">
                                                                {formatValue(value)}
                                                            </p>
                                                        </div>
                                                    );
                                                })}
                                            </div>
                                        ) : (
                                            <p className="text-sm text-neutral-600">Nenhum dado disponível</p>
                                        )}
                                    </div>
                                </div>

                                {apiResponse && Object.keys(apiResponse).length > 0 && (
                                    <div className="border-t pt-6 mt-6">
                                        <h3 className="text-lg font-bold text-primary mb-4">Resposta da API</h3>
                                        <div className="bg-neutral-50 rounded-lg p-4">
                                            <pre className="text-xs overflow-auto">
                                                {JSON.stringify(apiResponse, null, 2)}
                                            </pre>
                                        </div>
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}



