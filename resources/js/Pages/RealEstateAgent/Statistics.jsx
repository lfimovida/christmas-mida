import { Head } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Link } from "@inertiajs/react";
//import { route } from "ziggy-js";

export default function Statistics({ auth, statistics, seesAllAgents = false }) {
    const stats = statistics || {};

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Estatísticas - Agente Imobiliário" />

            <div className="py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="mb-6">
                        <Link
                            href={route('homepage')}
                            className="text-primary hover:text-accent-ink font-semibold"
                        >
                            ← Voltar à Página Inicial
                        </Link>
                    </div>

                    {/* LF-100326 — o título vive no corpo: o AuthenticatedLayout não
                        aceita a prop `header` (ignorava-a e o título nunca aparecia).
                        O Gestor(a) de Imobiliário vê os números de todos os agentes. */}
                    <h2 className="mb-6 font-semibold text-xl text-neutral-900 leading-tight">
                        {seesAllAgents ? "Estatísticas de todos os agentes" : "Estatísticas"}
                    </h2>

                    <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                        {/* Total Houses Card */}
                        <div className="bg-white rounded-2xl p-6 shadow-sm">
                            <h3 className="text-lg font-bold text-neutral-700 mb-2">Total de Casas</h3>
                            <p className="text-4xl font-black text-primary">{stats.total_houses || 0}</p>
                        </div>

                        {/* Pending Houses Card */}
                        <div className="bg-white rounded-2xl p-6 shadow-sm border-l-4 border-yellow-500">
                            <h3 className="text-lg font-bold text-neutral-700 mb-2">Pendentes</h3>
                            <p className="text-4xl font-black text-yellow-600">{stats.pending_houses || 0}</p>
                            <p className="text-sm text-neutral-600 mt-2">Aguardando aprovação</p>
                        </div>

                        {/* Approved Houses Card */}
                        <div className="bg-white rounded-2xl p-6 shadow-sm border-l-4 border-green-500">
                            <h3 className="text-lg font-bold text-neutral-700 mb-2">Aprovadas</h3>
                            <p className="text-4xl font-black text-green-600">{stats.approved_houses || 0}</p>
                        </div>

                        {/* Active Houses Card */}
                        <div className="bg-white rounded-2xl p-6 shadow-sm border-l-4 border-blue-500">
                            <h3 className="text-lg font-bold text-neutral-700 mb-2">Ativas</h3>
                            <p className="text-4xl font-black text-blue-600">{stats.active_houses || 0}</p>
                            <p className="text-sm text-neutral-600 mt-2">Visíveis no site</p>
                        </div>

                        {/* Total Inquiries Card */}
                        <div className="bg-white rounded-2xl p-6 shadow-sm border-l-4 border-purple-500">
                            <h3 className="text-lg font-bold text-neutral-700 mb-2">Total de Inquéritos</h3>
                            <p className="text-4xl font-black text-purple-600">{stats.total_inquiries || 0}</p>
                            <Link
                                href={route('real-estate-agent.leads')}
                                className="text-sm text-primary hover:text-accent-ink font-semibold mt-2 inline-block"
                            >
                                Ver Leads →
                            </Link>
                        </div>

                        {/* Recent Inquiries Card */}
                        <div className="bg-white rounded-2xl p-6 shadow-sm border-l-4 border-orange-500">
                            <h3 className="text-lg font-bold text-neutral-700 mb-2">Inquéritos Recentes</h3>
                            <p className="text-4xl font-black text-orange-600">{stats.recent_inquiries || 0}</p>
                            <p className="text-sm text-neutral-600 mt-2">Últimos 30 dias</p>
                        </div>
                    </div>

                    <div className="mt-8 bg-white rounded-2xl p-6 shadow-sm">
                        <h3 className="text-xl font-bold text-primary mb-4">Ações Rápidas</h3>
                        <div className="flex flex-wrap gap-4">
                            <Link
                                href={route('admin.houses.create')}
                                className="bg-primary text-accent-foreground px-6 py-3 rounded-lg font-bold hover:bg-accent transition-colors"
                            >
                                Criar Nova Casa
                            </Link>
                            <Link
                                href={route('admin.houses.index')}
                                className="bg-neutral-100 text-primary px-6 py-3 rounded-lg font-bold hover:bg-neutral-200 transition-colors"
                            >
                                Gerir Casas
                            </Link>
                            <Link
                                href={route('real-estate-agent.leads')}
                                className="bg-accent text-accent-foreground px-6 py-3 rounded-lg font-bold hover:bg-primary transition-colors"
                            >
                                Gerir Leads
                            </Link>
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}




