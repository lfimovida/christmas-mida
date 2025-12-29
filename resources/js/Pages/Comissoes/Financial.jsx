import ComissoesLayout from "@/Layouts/ComissoesLayout";
import FinancialCommissionList from "@/Components/Comissoes/FinancialCommissionList";

export default function ComissoesFinancial({ auth, commissions, users, filters }) {
    return (
        <ComissoesLayout auth={auth} news={true}>
            <FinancialCommissionList 
                commissions={commissions || []}
                users={users || []}
                initialFilters={filters || {}}
            />
        </ComissoesLayout>
    );
}





