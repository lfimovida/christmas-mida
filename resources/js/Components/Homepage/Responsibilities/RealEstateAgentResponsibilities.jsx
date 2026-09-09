import { router } from "@inertiajs/react";
import ResponsibilityContainer from "../ResponsibilityContainer";
import HousesCard from "../ResponsibilityCards/Houses";
import RealEstateProcessesCard from "../ResponsibilityCards/RealEstateProcesses";
import CreditSimulatorCard from "../ResponsibilityCards/CreditSimulator";

export default function RealEstateAgentResponsibilities({ isOpen = true, user }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <HousesCard />
            <RealEstateProcessesCard />
            <div
                onClick={() => router.visit(route('real-estate-agent.statistics'))}
                className="bg-white rounded-3xl p-6 cursor-pointer hover:shadow-lg transition-shadow flex items-center justify-center"
            >
                <div className="text-center">
                    <h3 className="text-xl font-black text-primary mb-2">Estatísticas</h3>
                    <p className="text-sm text-gray-600">Ver estatísticas das minhas casas</p>
                </div>
            </div>
            <div
                onClick={() => router.visit(route('real-estate-agent.leads'))}
                className="bg-white rounded-3xl p-6 cursor-pointer hover:shadow-lg transition-shadow flex items-center justify-center"
            >
                <div className="text-center">
                    <h3 className="text-xl font-black text-primary mb-2">Leads</h3>
                    <p className="text-sm text-gray-600">Gerir potenciais compradores</p>
                </div>
            </div>
            <CreditSimulatorCard />
        </ResponsibilityContainer>
    );
}



