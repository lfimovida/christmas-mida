import { ReviewProposals } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { usePage } from "@inertiajs/react";

export default function ReviewProposalsCard({ ...props }) {
    // LF-100272 — o cartão só existe para quem a rota deixa entrar. A decisão
    // vem do servidor (routeAccess.reviewProposals = ReviewProposalsAccess::allows,
    // a mesma regra que ProposalsController::reviewProposals aplica, incluindo
    // o muro dos utilizadores só-crédito). Nada de lista de papéis aqui: era a
    // falta dela que desenhava o cartão ao Diretor de Operações e ao SuperAdmin,
    // a quem a rota devolve 404. Sem a prop, não se desenha — um cartão a mais
    // leva a um erro, um a menos não.
    const canReview = usePage().props?.routeAccess?.reviewProposals === true;
    if (!canReview) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={ReviewProposals}
            title={props.title ? props.title : "Rever Propostas"}
            onClick={route("proposal.review")}
            {...props}
        />
    );
}
