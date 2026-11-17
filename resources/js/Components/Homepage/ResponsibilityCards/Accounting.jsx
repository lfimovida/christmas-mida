import { ReceiptIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

// LF-1656 — «Contabilidade» (pacote mensal para a contabilidade). Só quando
// `routeAccess.accounting` (AccountingAccess: flag ligada + CEO/DF, a mesma
// guarda das rotas): com a flag desligada não aparece a ninguém.
export default function AccountingCard({ ...props }) {
    if (!useRouteAccess("accounting")) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={ReceiptIcon}
            title="Contabilidade"
            onClick={route("accounting.index")}
            {...props}
        />
    );
}
