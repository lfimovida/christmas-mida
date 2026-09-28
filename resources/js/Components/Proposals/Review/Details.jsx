import DetailModal from "@/Components/Proposals/Review/Modal/DetailModal";
import { useState } from "react";
import OptionsReadOnly from "./OptionsReadOnly";
import InputReadOnly from "./InputReadOnly";

export default function DetailsProposal({ proposal, isCoordinator = false }) {
    const [isModalOpen, setIsModalOpen] = useState(false);

    const openModal = () => setIsModalOpen(true);
    const closeModal = () => setIsModalOpen(false);

    return (
        <div className={`relative ${isModalOpen ? "overflow-hidden" : ""}`}>
            <p className="uppercase text-sm text-accent-ink">
                Detalhes da Proposta
            </p>
            <p className="uppercase font-black text-lg text-accent-ink">
                Nº {proposal.id}
            </p>
            <h2 className="uppercase mb-6 mt-6 font-black text-2xl md:text-3xl lg:text-4xl xl:text-5xl text-primary break-words">
                Revisão da Proposta
            </h2>
            <div className="bg-primary text-white p-8 rounded-2xl">
                <div className="space-y-6">
                    <InputReadOnly
                        title="NOME DE AGENTE"
                        value={proposal.assignee?.name || proposal.creator?.name || 'N/A'}
                    />
                    {proposal.created_at && (
                        <InputReadOnly
                            title="DATA E HORA DE EMISSÃO"
                            value={new Date(proposal.created_at).toLocaleString("pt-PT", {
                                day: '2-digit',
                                month: '2-digit',
                                year: 'numeric',
                                hour: '2-digit',
                                minute: '2-digit'
                            })}
                        />
                    )}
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
                        value={proposal.business_sector?.name || 'N/A'}
                    />

                    <InputReadOnly
                        title="TIPO DE SEGURO"
                        value={proposal.proposal_details?.insurance_type?.name || 'N/A'}
                    />

                    {proposal.proposal_details?.start_date && (
                        <InputReadOnly
                            title="DATA DE INÍCIO DO CONTRATO"
                            value={
                                proposal.proposal_details.start_date
                                    ? new Date(proposal.proposal_details.start_date).toLocaleDateString("pt-PT")
                                    : "N/A"
                            }
                        />
                    )}

                    <InputReadOnly
                        title="O TOMADOR É A PRIMEIRA PESSOA SEGURA"
                        value={
                            proposal.proposal_details?.policyholder_first_insured
                                ? "Sim"
                                : "Não"
                        }
                    />

                    <InputReadOnly
                        title="NOME COMPLETO DO TOMADOR"
                        value={
                            isCoordinator
                                ? (proposal.proposal_details.policy_holder?.anonymized_name ||
                                   (proposal.proposal_details.policy_holder?.name
                                       ? proposal.proposal_details.policy_holder.name.split(' ')[0] + ' (Anónimo)'
                                       : 'N/A'))
                                : (proposal.proposal_details.policy_holder?.name || 'N/A')
                        }
                    />
                </div>
                {/* Hide "Ver mais" button for Coordinators - they only see basic info */}
                {!isCoordinator && (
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
                )}
            </div>

            {!isCoordinator && (
                <DetailModal
                    proposal={proposal}
                    isOpen={isModalOpen}
                    onClose={closeModal}
                />
            )}
        </div>
    );
}
