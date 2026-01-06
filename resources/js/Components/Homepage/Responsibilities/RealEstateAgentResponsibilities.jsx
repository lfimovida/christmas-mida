import ResponsibilityContainer from "../ResponsibilityContainer";
import HousesCard from "../ResponsibilityCards/Houses";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";
// import { route } from "ziggy-js";

export default function RealEstateAgentResponsibilities({ isOpen = true, user }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <HousesCard />
            <div
                onClick={() => window.location.href = route('real-estate-agent.statistics')}
                className="bg-white rounded-3xl p-6 cursor-pointer hover:shadow-lg transition-shadow flex items-center justify-center"
            >
                <div className="text-center">
                    <h3 className="text-xl font-black text-primary mb-2">Estatísticas</h3>
                    <p className="text-sm text-gray-600">Ver estatísticas das minhas casas</p>
                </div>
            </div>
            <div
                onClick={() => window.location.href = route('real-estate-agent.leads')}
                className="bg-white rounded-3xl p-6 cursor-pointer hover:shadow-lg transition-shadow flex items-center justify-center"
            >
                <div className="text-center">
                    <h3 className="text-xl font-black text-primary mb-2">Leads</h3>
                    <p className="text-sm text-gray-600">Gerir potenciais compradores</p>
                </div>
            </div>
            <AcademyCandidatesCard onClick={route("academy.candidates.index")} />
        </ResponsibilityContainer>
    );
}



