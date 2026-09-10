import { Users } from "lucide-react";
import ResponsibilityCard from "../ResponsibilityCard";

// LF-1131 — porta de entrada para as leads do simulador de crédito público.
// O acesso é validado no servidor (CreditLeadsManagementAccess); este cartão só
// aparece a quem o pode abrir.
export default function CreditLeadsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={Users}
            title="Leads do Simulador"
            onClick={route("admin.credit-leads.index")}
            {...props}
        />
    );
}
