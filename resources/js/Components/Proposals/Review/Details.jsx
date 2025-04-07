import DetailModal from "@/Components/Proposals/Review/Modal/DetailModal";
import { useState } from "react";
import OptionsReadOnly from "./OptionsReadOnly";
import InputReadOnly from "./InputReadOnly";

export default function DetailsProposal({ proposal }) {
    const [isModalOpen, setIsModalOpen] = useState(false);

    const openModal = () => setIsModalOpen(true);
    const closeModal = () => setIsModalOpen(false);

    console.log(proposal);

    return (
        <div className={`relative ${isModalOpen ? "overflow-hidden" : ""}`}>
            <p className="uppercase text-sm text-lf-orange">
                Detalhes da Proposta
            </p>
            <p className="uppercase font-black text-lg text-lf-orange">
                Nº {proposal.id}
            </p>
            <h2 className="uppercase mb-6 mt-6 font-black text-5xl text-lf-blue">
                Revisão da Proposta
            </h2>
            <div className="bg-lf-blue text-white p-8 rounded-3xl">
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
                        title="TIPO DE SEGURO"
                        value={proposal.proposal_details.insurance_type.name}
                    />

                    <InputReadOnly
                        title="O TOMADOR É A PRIMEIRA PESSOA SEGURA"
                        value={
                            proposal.proposal_details.policyholder_first_insured
                                ? "Sim"
                                : "Não"
                        }
                    />

                    <InputReadOnly
                        title="NOME COMPLETO DO TOMADOR"
                        value={proposal.proposal_details.policy_holder.name}
                    />
                </div>
                <div className="mt-6 flex justify-center">
                    <button
                        onClick={(e) => {
                            e.target.blur();
                            openModal();
                        }}
                        className="px-6 py-2 text-white font-bold rounded-full bg-lf-orange transition"
                    >
                        Ver mais
                    </button>
                </div>
            </div>

            <DetailModal
                proposal={proposal}
                isOpen={isModalOpen}
                onClose={closeModal}
            />
        </div>
    );
}
