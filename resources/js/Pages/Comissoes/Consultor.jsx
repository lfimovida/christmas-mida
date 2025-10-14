import ComissoesLayout from "@/Layouts/ComissoesLayout";
import ComissaoMonth from "@/Components/Comissoes/ComissaoMonth";

export default function ComissoesConsultor({ auth, role, reference, resultados, commissionPolicies, pendingReceipt, pendingPayment, paid, monthlySummaries }) {
    return (
        <ComissoesLayout auth={auth} news={true}>
            <ComissaoMonth 
                commissionPolicies={commissionPolicies}
                pendingReceipt={pendingReceipt}
                pendingPayment={pendingPayment}
                paid={paid}
                monthlySummaries={monthlySummaries}
            />
        </ComissoesLayout>
    );
}
