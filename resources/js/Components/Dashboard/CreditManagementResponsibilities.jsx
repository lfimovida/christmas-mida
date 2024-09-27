import ResponsibilityContainer from "./ResponsibilityContainer";
import ResponsibilitiesCard from "./ResponsibilitiesCard";
import { DashboardIcon, PeopleIcon } from "@/Components/Icons";

export default function CreditManagementResponsibilities({ isOpen }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <ResponsibilitiesCard
                Icon={DashboardIcon}
                title="Dashboard"
            ></ResponsibilitiesCard>
            <ResponsibilitiesCard
                Icon={PeopleIcon}
                title="Clientes"
            ></ResponsibilitiesCard>
        </ResponsibilityContainer>
    );
}
