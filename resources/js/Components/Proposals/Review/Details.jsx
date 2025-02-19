import DetailModal from "@/Components/Proposals/Review/Modal/DetailModal";
import { useState } from "react";
import OptionsReadOnly from "./OptionsReadOnly";
import InputReadOnly from "./InputReadOnly";

export default function DetailsProposal({
    proposal,
    businessSectors,
    insuranceTypes,
}) {
    const [isModalOpen, setIsModalOpen] = useState(false);

    const openModal = () => setIsModalOpen(true);
    const closeModal = () => setIsModalOpen(false);
    const insuranceNames = insuranceTypes.map((item) => item.name);
    const businessSectorNames = businessSectors.map((item) => item.name);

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

                    <OptionsReadOnly
                        title="SETOR DE NEGÓCIO"
                        options={businessSectorNames}
                        value={proposal.business_sector.name}
                    />

                    <OptionsReadOnly
                        title="TIPO DE SEGURO"
                        options={insuranceNames}
                        value={proposal.specific.insurance_type.name}
                    />

                    <OptionsReadOnly
                        title="O TOMADOR É A PRIMEIRA PESSOA SEGURA"
                        options={["Sim", "Não"]}
                        value={
                            proposal.specific.policyholder_first_insured
                                ? "Sim"
                                : "Não"
                        }
                    />

                    <InputReadOnly
                        title="NOME COMPLETO DO TOMADOR"
                        value={proposal.specific.policy_holder.name}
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
                businessSectorNames={businessSectorNames}
                insuranceNames={insuranceNames}
                isOpen={isModalOpen}
                onClose={closeModal}
            />
        </div>
    );
}
