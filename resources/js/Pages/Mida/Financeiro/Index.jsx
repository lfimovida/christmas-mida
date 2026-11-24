import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import MeetingCosts from "@/Components/Mida/MeetingCosts";
import MeetingNavigation from "@/Components/Mida/MeetingNavigation";
import MonthlyLimit from "@/Components/Mida/MonthlyLimit";
import { Head, router } from "@inertiajs/react";

export default function MidaFinanceiroIndex({ auth, finance }) {
    return (
        <>
            <Head title="Financeiro das reuniões da Mida" />
            <AuthenticatedLayout user={auth.user} news={false}>
                <div className="py-10 max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                    <MeetingNavigation active="finance" />
                    <h1 className="text-3xl font-bold text-primary mb-3">Financeiro das reuniões da Mida</h1>
                    <p className="text-neutral-600 mb-6">
                        Consulta agregada de consumo e custos, sem detalhes privados das reuniões.
                        Valores conhecidos, importações e estados de reconciliação do período selecionado.
                    </p>
                    <label className="block text-sm text-neutral-600 mb-3">
                        Mês (UTC)
                        <input type="month" className="ml-3 rounded-lg border-neutral-300 text-sm"
                            value={finance.from.slice(0, 7)}
                            onChange={(e) => e.target.value && router.get(route("mida-meetings.finance"), { month: e.target.value }, { preserveScroll: true })} />
                    </label>
                    <MonthlyLimit finance={finance} />
                    <MeetingCosts finance={finance} dashboard title="Estimativa mensal de custos" />
                </div>
            </AuthenticatedLayout>
        </>
    );
}
