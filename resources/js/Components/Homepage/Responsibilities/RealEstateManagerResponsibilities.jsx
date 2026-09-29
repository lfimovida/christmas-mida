import { usePage } from "@inertiajs/react";
import ResponsibilityContainer from "../ResponsibilityContainer";
import RealEstateProcessesCard from "../ResponsibilityCards/RealEstateProcesses";
import HousesCard from "../ResponsibilityCards/Houses";
import RealEstateSettingsCard from "../ResponsibilityCards/RealEstateSettings";
import RealEstateAnalyticsCard from "../ResponsibilityCards/RealEstateAnalytics";
import RealEstateAgentLeadsCard from "../ResponsibilityCards/RealEstateAgentLeads";
import RealEstateAgentStatisticsCard from "../ResponsibilityCards/RealEstateAgentStatistics";
import SimulateCard from "../ResponsibilityCards/Simulate";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";

// LF-100326 — Gestor(a) de Imobiliário. Os três cartões do Imobiliário abrem
// rotas guardadas por HousingManagementAccess; só se desenham quando o servidor
// diz que essa guarda deixa entrar (routeAccess.housingManagement, a mesma
// regra que o middleware aplica). Leads e Estatísticas dos agentes abrem
// rotas role:RealEstateAgent|RealEstateManager (decisão do André, 24/09: o
// gestor vê as leads dos agentes). Os outros quatro abrem rotas sem guarda de
// papel. A lista de rotas desenhadas está em
// tests/fixtures/homepage_role_cards.json, verificada dos dois lados.
export default function RealEstateManagerResponsibilities() {
    const canManageHousing = usePage().props?.routeAccess?.housingManagement === true;

    return (
        <ResponsibilityContainer isOpen>
            {/* LF-1166 — the module's hub; guards itself with routeAccess.realEstateProcesses. */}
            <RealEstateProcessesCard invertColors />
            {canManageHousing && <HousesCard invertColors />}
            {canManageHousing && <RealEstateSettingsCard invertColors />}
            {canManageHousing && <RealEstateAnalyticsCard invertColors />}
            <RealEstateAgentLeadsCard invertColors />
            <RealEstateAgentStatisticsCard invertColors />
            <SimulateCard invertColors />
            <DocumentsCard invertColors />
            <CalendarCard invertColors />
            <NationalRankingCard invertColors />
        </ResponsibilityContainer>
    );
}
