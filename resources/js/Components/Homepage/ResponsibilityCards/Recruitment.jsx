import { usePage } from "@inertiajs/react";
import ResponsibilityCard from "../ResponsibilityCard";
import { RecruitmentIcon } from "@/Components/Icons";
import { hasRecruitmentAccess } from "@/Utils/permissions";

// LF-1398 — «Recrutamento» abre a lista de candidatos (+ adicionar) para toda a
// hierarquia que recruta (DE, DDJ, Coordenadores, CEO, …); «em breve» fica só
// para quem não tem direitos de recrutamento.
export default function RecruitmentCard({ user, ...props }) {
    const pageUser = usePage().props?.auth?.user;
    const target = hasRecruitmentAccess(user ?? pageUser)
        ? route("academy.candidates.index")
        : `${route("coming-soon")}?feature=${encodeURIComponent("Recrutamento")}`;

    return (
        <ResponsibilityCard
            Icon={RecruitmentIcon}
            title="Recrutamento"
            onClick={props.onClick || target}
            {...props}
        />
    );
}
