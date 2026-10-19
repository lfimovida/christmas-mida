import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";

export default function SimulationsIndex({ auth, simulations, activeTab = 'my', canAssign = false, users = [] }) {
    const isMockMode = auth?.user?.roles?.includes('Trainee') || false;
    // LF-1156 — o separador vem SEMPRE do servidor. Antes era estado local, que
    // mudava no clique enquanto `simulations` ainda eram as do separador anterior:
    // o cartão «público» chamava route(..., undefined) (sem token), o Ziggy lançava
    // e a página ficava em branco até recarregar.
    const currentTab = activeTab;
    const [assigningId, setAssigningId] = useState(null);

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

    const handleTabChange = (tab) => {
        if (tab === currentTab) return;
        router.get(route("simulations.index"), { tab }, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const handleAssign = (simulationId, userId) => {
        router.post(route("simulations.assign", simulationId), {
            assigned_id: userId || null,
        }, {
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => setAssigningId(null),
        });
    };

    const renderSimulationCard = (simulation) => (
        <div
            key={simulation.id}
            className="border-2 border-gray-200 rounded-lg p-4 hover:border-lf-blue transition-colors"
        >
            <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                <div className="flex-1">
                    <h3 className="font-bold text-lg text-primary">
                        {getSimulationTypeName(simulation.simulation_type)}
                    </h3>
                    <p className="text-sm text-gray-600">
                        Criada em: {formatDate(simulation.created_at)}
                    </p>
                    {simulation.premium_fractioned && (
                        <p className="text-sm text-gray-600">
                            Prémio: {formatCurrency(simulation.premium_fractioned)}
                        </p>
                    )}
                    {currentTab === 'public' && (
                        <>
                            {simulation.email && (
                                <p className="text-sm text-gray-600">
                                    Email: {simulation.email}
                                </p>
                            )}
                            {simulation.phone && (
                                <p className="text-sm text-gray-600">
                                    Telefone: {simulation.phone}
                                </p>
                            )}
                            <p className="text-sm text-gray-600">
                                Deseja ser contactado: {simulation.wants_contact ? (
                                    <span className="text-green-600 font-semibold">✓ Sim</span>
                                ) : (
                                    <span className="text-gray-500">✗ Não</span>
                                )}
                            </p>
                            {simulation.assigned_to && (
                                <p className="text-sm text-blue-600 font-medium mt-1">
                                    Atribuído a: {simulation.assigned_to.name}
                                </p>
                            )}
                            {canAssign && (
                                <div className="mt-2">
                                    {assigningId === simulation.id ? (
                                        <div className="flex items-center gap-2">
                                            <select
                                                className="text-sm border rounded px-2 py-1"
                                                defaultValue={simulation.assigned_id || ''}
                                                onChange={(e) => handleAssign(simulation.id, e.target.value)}
                                            >
                                                <option value="">Sem atribuição</option>
                                                {users.map(user => (
                                                    <option key={user.id} value={user.id}>{user.name}</option>
                                                ))}
                                            </select>
                                            <button
                                                onClick={() => setAssigningId(null)}
                                                className="text-gray-500 hover:text-gray-700 text-sm"
                                            >
                                                Cancelar
                                            </button>
                                        </div>
                                    ) : (
                                        <button
                                            onClick={() => setAssigningId(simulation.id)}
                                            className="text-sm text-blue-600 hover:text-blue-800 underline"
                                        >
                                            {simulation.assigned_id ? 'Alterar atribuição' : 'Atribuir'}
                                        </button>
                                    )}
                                </div>
                            )}
                        </>
                    )}
                </div>
                {(currentTab !== 'public' || simulation.public_token) && (
                    <Link
                        href={currentTab === 'public'
                            ? route("simulation.view.public", simulation.public_token)
                            : route("simulation.view", simulation.id)
                        }
                        className="bg-lf-blue hover:bg-lf-orange text-white px-6 py-2 rounded-full font-bold transition-colors text-center whitespace-nowrap"
                    >
                        VER DETALHES
                    </Link>
                )}
            </div>
        </div>
    );

    return (
        <>
            <Head title="Simulações" />
            <AuthenticatedLayout
                user={auth.user}
                header={
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                        Simulações
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                        {/* Mock Mode Banner */}
                        {isMockMode && (
                            <div className="mb-6 bg-orange-100 border-2 border-orange-400 rounded-lg p-4">
                                <div className="flex items-center gap-2 mb-2">
                                    <span className="text-2xl">⚠️</span>
                                    <h3 className="text-lg font-black text-orange-800 uppercase">
                                        Modo de Treino
                                    </h3>
                                </div>
                                <p className="text-sm text-orange-700">
                                    <strong>Dados não são reais.</strong> Todas as ações neste modo são simuladas e não afetarão dados reais do sistema.
                                </p>
                            </div>
                        )}
                        
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <div className="p-6 text-gray-900">
                                <h1 className="text-3xl font-bold text-primary mb-8">
                                    Simulações
                                </h1>

                                {/* Tabs */}
                                <div className="mb-6 border-b border-gray-200">
                                    <nav className="flex space-x-8" aria-label="Tabs">
                                        <button
                                            onClick={() => handleTabChange('my')}
                                            className={`py-4 px-1 border-b-2 font-medium text-sm ${
                                                currentTab === 'my'
                                                    ? 'border-lf-blue text-lf-blue'
                                                    : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300'
                                            }`}
                                        >
                                            As Minhas Simulações
                                        </button>
                                        <button
                                            onClick={() => handleTabChange('public')}
                                            className={`py-4 px-1 border-b-2 font-medium text-sm ${
                                                currentTab === 'public'
                                                    ? 'border-lf-blue text-lf-blue'
                                                    : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300'
                                            }`}
                                        >
                                            Simulações Públicas
                                        </button>
                                    </nav>
                                </div>

                                {/* Content */}
                                {simulations.data && simulations.data.length === 0 ? (
                                    <div className="text-center py-12">
                                        <p className="text-gray-600 mb-4">
                                            {currentTab === 'my' 
                                                ? "Ainda não realizou nenhuma simulação."
                                                : "Não existem simulações públicas disponíveis."
                                            }
                                        </p>
                                        {currentTab === 'my' && (
                                            <Link
                                                href={route("simulate")}
                                                className="inline-flex items-center rounded-full text-white text-sm font-bold bg-lf-blue uppercase px-6 py-3 hover:bg-lf-orange transition-colors"
                                            >
                                                Criar Simulação
                                            </Link>
                                        )}
                                    </div>
                                ) : (
                                    <div className="space-y-4">
                                        {simulations.data.map(renderSimulationCard)}

                                        {simulations.links && simulations.links.length > 3 && (
                                            <div className="mt-6 flex justify-center">
                                                <div className="flex gap-2">
                                                    {simulations.links.map((link, index) => {
                                                        const url = link.url ? (link.url.includes('?') ? `${link.url}&tab=${currentTab}` : `${link.url}?tab=${currentTab}`) : null;
                                                        return (
                                                            <Link
                                                                key={index}
                                                                href={url || "#"}
                                                                className={`px-4 py-2 rounded ${
                                                                    link.active
                                                                        ? "bg-lf-blue text-white"
                                                                        : "bg-gray-200 text-gray-700 hover:bg-gray-300"
                                                                } ${!url ? "opacity-50 cursor-not-allowed" : ""}`}
                                                                dangerouslySetInnerHTML={{ __html: link.label }}
                                                            />
                                                        );
                                                    })}
                                                </div>
                                            </div>
                                        )}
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



