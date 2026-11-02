import { CreditCardIcon, ReviewProposals } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { usePage } from "@inertiajs/react";
import { reviewTabsAccess } from "@/Components/Proposals/ReviewTabs";

export default function ReviewProposalsCard({ withCredit = false, ...props }) {
    // LF-100272 — o cartão só existe para quem a rota deixa entrar. A decisão
    // vem do servidor (routeAccess.reviewProposals = ReviewProposalsAccess::allows,
    // a mesma regra que ProposalsController::reviewProposals aplica, incluindo
    // o muro dos utilizadores só-crédito). Nada de lista de papéis aqui: era a
    // falta dela que desenhava o cartão ao Diretor de Operações e ao SuperAdmin,
    // a quem a rota devolve 404. Sem a prop, não se desenha — um cartão a mais
    // leva a um erro, um a menos não.
    //
    // LF-1403 — um só «Rever» para seguros e crédito. Quem entra nas DUAS
    // rotas (routeAccess.reviewProposals e routeAccess.processes) vê «Rever»,
    // que abre a revisão de seguros com o separador «Crédito» ao lado
    // (ReviewTabs). As páginas inicias que tinham os dois cartões lado a lado
    // passam `withCredit` e deixam de desenhar «Processos de Crédito»: aí,
    // quem só entra em /processos (as contas só-crédito) continua a ver o
    // mesmo cartão «Processos de Crédito» de antes. Sem `withCredit` (a «Área
    // Administrativa», o Coordenador Nacional) nunca se desenha um cartão de
    // crédito novo: nenhum papel ganha uma entrada que não tinha.
    const page = usePage().props;
    const { insurance, credit } = reviewTabsAccess(page);

    if (insurance && credit) {
        return (
            <ResponsibilityCard
                Icon={ReviewProposals}
                title={props.title ? props.title : "Rever"}
                onClick={route("proposal.review")}
                {...props}
            />
        );
    }

    if (insurance) {
        return (
            <ResponsibilityCard
                Icon={ReviewProposals}
                title={props.title ? props.title : "Rever Propostas"}
                onClick={route("proposal.review")}
                {...props}
            />
        );
    }

    if (withCredit && credit) {
        return (
            <ResponsibilityCard
                Icon={CreditCardIcon}
                title="Processos de Crédito"
                onClick={route("processes")}
                {...props}
            />
        );
    }

    return null;
}
