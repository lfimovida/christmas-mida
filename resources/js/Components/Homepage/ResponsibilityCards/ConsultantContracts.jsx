import { ContractsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

// LF-1653 — «Contratos» da Diretora Financeira: abre a Consulta de Contratos
// (/painel/consulta-contratos) e só se desenha a quem o `role:` dessa rota
// deixa entrar (routeAccess.consultantContracts). O cartão «Contratos» do CEO
// (Contracts.jsx) abre o separador do painel, de onde os blocos levam à mesma
// página; o separador Contratos da Financeira não tem esses blocos.
export default function ConsultantContractsCard({ ...props }) {
    if (!useRouteAccess("consultantContracts")) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={ContractsIcon}
            title="Contratos"
            onClick={route("consultant-contracts.index")}
            {...props}
        />
    );
}
