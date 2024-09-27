import ResponsibilityContainer from "./ResponsibilityContainer";
import ResponsibilitiesCard from "./ResponsibilitiesCard";
import {
    DashboardIcon,
    CustomerSupport,
    ReviewProposals,
    ContractsIcon,
} from "@/Components/Icons";

export default function AdministrationResponsibilities({ isOpen }) {
    const getAdministrationDashboardTile = () => (
        <>
            Dashboard<br></br>Administrativa
        </>
    );
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <ResponsibilitiesCard
                Icon={DashboardIcon}
                title={getAdministrationDashboardTile()}
            ></ResponsibilitiesCard>

            <ResponsibilitiesCard
                Icon={CustomerSupport}
                title="Apoio ao Cliente"
            ></ResponsibilitiesCard>

            <ResponsibilitiesCard
                Icon={ReviewProposals}
                title="Rever Propostas"
            ></ResponsibilitiesCard>

            <ResponsibilitiesCard
                Icon={ContractsIcon}
                title="Contratos"
            ></ResponsibilitiesCard>
        </ResponsibilityContainer>
    );
}
