import DetailModal from "@/Components/Proposals/Review/Modal/DetailModal";
import { useState } from "react";
import InputReadOnly from "./InputReadOnly";
import FundingDetailModal from "./Modal/FundingDetailModal";

export default function FundingDetailsProposal({ proposal }) {
    const [isModalOpen, setIsModalOpen] = useState(false);

    const openModal = () => setIsModalOpen(true);
    const closeModal = () => setIsModalOpen(false);

    return (
        <div className={`relative ${isModalOpen ? "overflow-hidden" : ""}`}>
            <p className="uppercase text-sm text-accent-ink">
                Detalhes do Financiamento
            </p>
            <p className="uppercase font-black text-lg text-accent-ink">
                Nº {proposal.id}
            </p>
            <h2 className="uppercase mb-6 mt-6 font-black text-2xl md:text-3xl lg:text-4xl text-primary break-words">
                Revisão do Financiamento
            </h2>
            <div className="bg-primary text-white p-8 rounded-3xl">
                <div className="space-y-6">
                    <InputReadOnly
                        title="NOME DE AGENTE"
                        value={proposal.creator.name}
                    />
                    <InputReadOnly
                        title={
                            proposal.supervisor
                                ? proposal.supervisor.role
                                : "Supervisor"
                        }
                        value={
                            proposal.supervisor
                                ? proposal.supervisor.name
                                : "Não tem"
                        }
                    />

                    <InputReadOnly
                        title="SETOR DE NEGÓCIO"
                        value={proposal.business_sector.name}
                    />

                    <InputReadOnly
                        title="Primeiro Titular"
                        value={
                            proposal.proposal_details?.account_holders?.[0]?.name ||
                            "N/A"
                        }
                    />
                </div>
                <div className="mt-6 flex justify-center">
                    <button
                        onClick={(e) => {
                            e.target.blur();
                            openModal();
                        }}
                        className="px-6 py-2 text-accent-foreground font-bold rounded-full bg-accent transition"
                    >
                        Ver mais
                    </button>
                </div>
            </div>

            <FundingDetailModal
                proposal={proposal}
                isOpen={isModalOpen}
                onClose={closeModal}
            />
        </div>
    );
}
