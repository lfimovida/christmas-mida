import { DocumentsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import ResponsibilityContainer from "../ResponsibilityContainer";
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

/**
 * LF-1161 (ronda 4) — o cartão segue a flag, não o cargo: quem foi convertido e
 * depois promovido (Coordenador, qualquer cargo) continua a tê-lo. Por isso vive
 * no HomepageLayout, que todas as homepages usam, e não na grelha de um cargo.
 * A página do formando desenha o seu próprio «O Meu Contrato» e desliga este.
 */
export function MyContractSection() {
    if (!useRouteAccess("myContract")) {
        return null;
    }

    return (
        <section className="mt-10 flex flex-col items-center">
            <ResponsibilityContainer isOpen>
                <MyContractCard invertColors />
            </ResponsibilityContainer>
        </section>
    );
}
