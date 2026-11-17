import DashboardLayout from "@/Layouts/DashboardLayout";
import SeoHead from "@/Components/SeoHead";
import ConsultantDashboard from "@/Components/Dashboard/Consultant";
import TeamDirectorDashboard from "@/Components/Dashboard/TeamDirectorDashboard";
import CoordinatorDashboard from "@/Components/Dashboard/CoordinatorDashboard";
import AdministrativeCoordinatorDashboard from "@/Components/Dashboard/AdministrativeCoordinator";
import FinancialDirectorDashboard from "@/Components/Dashboard/FinancialDirectorDashboard";
import JuniorDistrictDirectorDashboard from "@/Components/Dashboard/JuniorDistrictDirectorDashboard";
import NationalCoordinatorDashboard from "@/Components/Dashboard/NationalCoordinatorDashboard";
import MarketingDashboard from "@/Components/Dashboard/MarketingDashboard";
import CEODashboard from "@/Components/Dashboard/CEODashboard";
import CreditManagerDashboard from "@/Components/Dashboard/CreditManagerDashboard";
import OperationsDirectorDashboard from "@/Components/Dashboard/OperationsDirectorDashboard";

export default function Dashboard({ auth, role, reference, resultados }) {
    return (
        <>
            <SeoHead
                title="Dashboard"
                noindex={true}
            />
            <DashboardLayout auth={auth} news={true}>
            {role === "Consultant" && (
                <ConsultantDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}

            {role === "TeamDirector" && (
                <TeamDirectorDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}

            {role === "JuniorDistrictDirector" && (
                <JuniorDistrictDirectorDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}

            {/* LF-100341: os Coordenadores Norte / Sul usam o painel do Coordenador. */}
            {["Coordinator", "NorthCoordinator", "SouthCoordinator"].includes(role) && (
                <CoordinatorDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}
            {role === "NationalCoordinator" && (
                <NationalCoordinatorDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}
            {role === "AdministrativeCoordinator" && (
                <AdministrativeCoordinatorDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}

            {role === "FinancialDirector" && (
                <FinancialDirectorDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}
            {role == "MarketingDirector" && (
                <MarketingDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}
            {/* LF-1795 / LF-100269 — o SuperAdmin herda o painel do CEO (decisão do
                André, 22/09). Antes caía no de Consultor, que não desenha os 8
                separadores que a rota lhe abre: página em branco com 200. O
                CEODashboard esconde os separadores cuja rota lhe é recusada. */}
            {["CEO", "SuperAdmin"].includes(role) && (
                <CEODashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}
            {role === "CreditManager" && (
                <CreditManagerDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}
            {/* LF-1380 — até aqui o Diretor de Operações caía no de Consultor. */}
            {role === "OperationsDirector" && (
                <OperationsDirectorDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}
            {/* Default dashboard for roles without specific handling */}
            {!["Consultant", "TeamDirector", "JuniorDistrictDirector", "Coordinator", "NorthCoordinator", "SouthCoordinator", "NationalCoordinator", "AdministrativeCoordinator", "FinancialDirector", "MarketingDirector", "CEO", "SuperAdmin", "CreditManager", "OperationsDirector"].includes(role) && (
                <ConsultantDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}
        </DashboardLayout>
        </>
    );
}
