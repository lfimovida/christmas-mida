import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import StaffRegistrationsCard from "../ResponsibilityCards/StaffRegistrations";
import DocumentsManagementCard from "../ResponsibilityCards/DocumentsManagement";
import SimulateCard from "../ResponsibilityCards/Simulate";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import BancosMutuantesCard from "../ResponsibilityCards/BancosMutuantes";
import RealEstateProcessesCard from "../ResponsibilityCards/RealEstateProcesses";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";
import ModulesCard from "../ResponsibilityCards/Modules";
import { hasDocumentsManagementAccess } from "@/Utils/permissions";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import OrganizationalChartCard from "../ResponsibilityCards/OrganizationalChart";

export default function AdministrativeCoordinatorResponsibilities({ user }) {
    const getAdministrationDashboardTile = () => (
        <>
            Dashboard<br></br>Administrativa
        </>
    );

    return (
        <div className="flex flex-wrap justify-center gap-4 sm:gap-6 md:gap-8 px-4">
            {<DashboardCard
                title={getAdministrationDashboardTile()}
                specificRoute="dashboard.analyse"
                invertColors
            />}
            <SimulateCard invertColors />
            <EmitProposalsCard invertColors />
            {/* LF-1403 — um só «Rever» (seguros + crédito); a quem só entra em
                /processos continua a mostrar «Processos de Crédito». */}
            <ReviewProposalsCard invertColors withCredit />
            {/* LF-1102 — o Administrativo mantém as predefinições da empresa dos bancos. */}
            <BancosMutuantesCard invertColors />
            <RealEstateProcessesCard invertColors />
            <StaffRegistrationsCard invertColors />
            {/* LF-100195 — guarda-se sozinho (routeAccess.organograma). */}
            <OrganizationalChartCard invertColors />
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
            {hasDocumentsManagementAccess(user) && <DocumentsManagementCard invertColors />}
            <NationalRankingCard invertColors />
            <AcademyCandidatesCard onClick={route("academy.candidates.index")} invertColors />
            <ModulesCard onClick={route("academy.modules.index")} invertColors />
        </div>
    );
}
