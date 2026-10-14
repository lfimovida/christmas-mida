import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import MeetingCosts from "@/Components/Mida/MeetingCosts";
import { Head, router, Link, usePage } from "@inertiajs/react";

export default function MidaFinanceiroIndex({ auth, finance }) {
    const { routeAccess = {} } = usePage().props;
    return (
        <>
            <Head title="Financeiro das reuniões da Mida" />
            <AuthenticatedLayout user={auth.user} news={false}>
                <div className="py-10 max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                    <h1 className="text-3xl font-bold text-primary mb-3">Financeiro das reuniões da Mida</h1>
                    <p className="text-gray-600 mb-6">
                        Consulta agregada de consumo e custos, sem detalhes privados das reuniões.
                        Valores conhecidos, importações e estados de reconciliação do período selecionado.
                    </p>
                    {routeAccess.midaMeetings && <Link className="text-sm text-primary underline mb-4 inline-block" href={route("mida-meetings.index")}>Abrir reuniões da Mida</Link>}
                    <label className="block text-sm text-gray-600 mb-3">
                        Mês (UTC)
                        <input type="month" className="ml-3 rounded-md border-gray-300 text-sm"
                            value={finance.from.slice(0, 7)}
                            onChange={(e) => e.target.value && router.get(route("mida-meetings.finance"), { month: e.target.value }, { preserveScroll: true })} />
                    </label>
                    <MeetingCosts finance={finance} dashboard title="Estimativa mensal de custos" />
                </div>
            </AuthenticatedLayout>
        </>
    );
}
