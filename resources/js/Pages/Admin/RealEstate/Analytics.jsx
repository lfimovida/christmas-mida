import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router } from "@inertiajs/react";
import { useState } from "react";
import DateRangePicker from "@/Components/Dashboard/DateRangePicker";
import { format } from "date-fns";

export default function RealEstateAnalytics({ auth, leadsPerAgent, leadsPerProperty, leadsBySource, leadsOverTime, totalLeads, startDate, endDate }) {
    const [isLoading, setIsLoading] = useState(false);

    const handleDateRangeChange = (range) => {
        if (range && range.startDate && range.endDate) {
            setIsLoading(true);
            
            router.get(route('admin.real-estate.analytics'), {
                start_date: format(range.startDate, 'yyyy-MM-dd'),
                end_date: format(range.endDate, 'yyyy-MM-dd'),
            }, {
                preserveState: true,
                preserveScroll: true,
                onFinish: () => setIsLoading(false),
            });
        }
    };

    const formatDateRange = () => {
        if (startDate && endDate) {
            const start = new Date(startDate);
            const end = new Date(endDate);
            return `${start.toLocaleDateString('pt-PT')} - ${end.toLocaleDateString('pt-PT')}`;
        }
        return 'Últimos 30 Dias';
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                    Estatísticas Imobiliário
                </h2>
            }
        >
            <Head title="Estatísticas Imobiliário" />

            <div className="py-12">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                        <div className="p-6 text-neutral-900">
                            {/* Date Range Picker */}
                            <div className="mb-6 flex items-center gap-4">
                                <label className="text-sm font-medium text-neutral-800">Período:</label>
                                <DateRangePicker
                                    onRangeSelect={handleDateRangeChange}
                                    initialStartDate={startDate}
                                    initialEndDate={endDate}
                                />
                                {isLoading && (
                                    <span className="text-sm text-neutral-600">A carregar...</span>
                                )}
                            </div>

                            <div className="mb-8">
                                <h3 className="text-2xl font-bold text-primary mb-2">Total de Leads</h3>
                                <p className="text-4xl font-bold">{totalLeads}</p>
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-2 gap-6 mb-8">
                                {/* Leads per Agent */}
                                <div className="bg-neutral-50 p-6 rounded-lg">
                                    <h4 className="text-xl font-bold text-primary mb-4">Leads por Agente</h4>
                                    {leadsPerAgent.length > 0 ? (
                                        <div className="space-y-3">
                                            {leadsPerAgent.map((item, index) => (
                                                <div key={item.agent_id || index} className="flex justify-between items-center border-b pb-2">
                                                    <div>
                                                        <p className="font-semibold">{item.agent_name}</p>
                                                        {item.agent_email && (
                                                            <p className="text-sm text-neutral-700">{item.agent_email}</p>
                                                        )}
                                                    </div>
                                                    <span className="text-lg font-bold text-primary">{item.total_leads}</span>
                                                </div>
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="text-neutral-700">Ainda não há leads registados.</p>
                                    )}
                                </div>

                                {/* Leads by Source */}
                                <div className="bg-neutral-50 p-6 rounded-lg">
                                    <h4 className="text-xl font-bold text-primary mb-4">Leads por Origem</h4>
                                    {leadsBySource.length > 0 ? (
                                        <div className="space-y-3">
                                            {leadsBySource.map((item, index) => (
                                                <div key={index} className="flex justify-between items-center border-b pb-2">
                                                    <span className="capitalize">{item.source.replace('_', ' ')}</span>
                                                    <span className="text-lg font-bold text-primary">{item.total_leads}</span>
                                                </div>
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="text-neutral-700">Ainda não há leads registados.</p>
                                    )}
                                </div>
                            </div>

                            {/* Leads per Property */}
                            <div className="bg-neutral-50 p-6 rounded-lg mb-8">
                                <h4 className="text-xl font-bold text-primary mb-4">Top 10 Propriedades com Mais Leads</h4>
                                {leadsPerProperty.length > 0 ? (
                                    <div className="space-y-3">
                                        {leadsPerProperty.map((item, index) => (
                                            <div key={item.house_id} className="flex justify-between items-center border-b pb-2">
                                                <div>
                                                    <p className="font-semibold">{item.house_title}</p>
                                                </div>
                                                <span className="text-lg font-bold text-primary">{item.total_leads}</span>
                                            </div>
                                        ))}
                                    </div>
                                ) : (
                                    <p className="text-neutral-700">Ainda não há leads registados.</p>
                                )}
                            </div>

                            {/* Leads Over Time */}
                            <div className="bg-neutral-50 p-6 rounded-lg">
                                <h4 className="text-xl font-bold text-primary mb-4">Leads por Dia ({formatDateRange()})</h4>
                                {leadsOverTime.length > 0 ? (
                                    <div className="space-y-2">
                                        {leadsOverTime.map((item, index) => (
                                            <div key={index} className="flex justify-between items-center">
                                                <span>{new Date(item.date).toLocaleDateString('pt-PT')}</span>
                                                <span className="font-semibold">{item.total_leads} leads</span>
                                            </div>
                                        ))}
                                    </div>
                                ) : (
                                    <p className="text-neutral-700">Ainda não há leads registados no período selecionado.</p>
                                )}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

