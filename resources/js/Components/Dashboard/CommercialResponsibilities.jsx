import ResponsibilityContainer from "./ResponsibilityContainer";
import ResponsibilitiesCard from "./ResponsibilitiesCard";
import {
    DashboardIcon,
    SimulationIcon,
    SendProposalsIcon,
    RecruitmentIcon,
    OrganizationChartIcon,
    EvaluationsIcon,
    PeopleIcon,
    RankingIcon,
    CandidatesIcon,
} from "@/Components/Icons";

export default function CommercialResponsibilities({ isOpen }) {
    const getCommercialDashboardTitle = () => (
        <>
            Dashboard<br></br>Comercial
        </>
    );

    const getEmitProposalsTitle = () => (
        <>
            Emitir<br></br>Propostas
        </>
    );
    return (
        <>
            <ResponsibilityContainer isOpen={isOpen}>
                <ResponsibilitiesCard
                    Icon={SimulationIcon}
                    title="Simular"
                ></ResponsibilitiesCard>
                <ResponsibilitiesCard
                    Icon={OrganizationChartIcon}
                    title="Organograma"
                ></ResponsibilitiesCard>

                <ResponsibilitiesCard
                    Icon={SendProposalsIcon}
                    title={getEmitProposalsTitle()}
                    onClick={route("proposals.business-sector")}
                ></ResponsibilitiesCard>
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen={isOpen}>
                <ResponsibilitiesCard
                    Icon={RecruitmentIcon}
                    title="Recrutamento"
                ></ResponsibilitiesCard>
                <ResponsibilitiesCard
                    Icon={DashboardIcon}
                    title={getCommercialDashboardTitle()}
                ></ResponsibilitiesCard>
                <ResponsibilitiesCard
                    Icon={EvaluationsIcon}
                    title="Análise de Avaliações"
                ></ResponsibilitiesCard>
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen={isOpen}>
                <ResponsibilitiesCard
                    Icon={PeopleIcon}
                    title="Registos Internos"
                ></ResponsibilitiesCard>
                <ResponsibilitiesCard
                    Icon={CandidatesIcon}
                    title="Candidatos"
                ></ResponsibilitiesCard>
                <ResponsibilitiesCard
                    Icon={RankingIcon}
                    title="Ranking Nacional"
                ></ResponsibilitiesCard>
            </ResponsibilityContainer>
        </>
    );
}
