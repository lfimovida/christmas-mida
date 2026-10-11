import { DocumentsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

/**
 * LF-1161 — «O Meu Contrato» para quem já foi formando e foi convertido: o
 * contrato assinado e o registo de que a cópia do BI/CC foi eliminada, em
 * leitura. Só aparece quando `routeAccess.myContract` é true — a mesma regra
 * que a página aplica (App\Support\ConsultantContractAccess).
 */
export default function MyContractCard({ ...props }) {
    if (!useRouteAccess("myContract")) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={DocumentsIcon}
            title="O Meu Contrato"
            onClick={route("academy.trainee.contract")}
            {...props}
        />
    );
}
