import DetailModal from "@/Components/Proposals/Review/Modal/DetailModal";
import { useState } from "react";
import OptionsReadOnly from "./OptionsReadOnly";
import InputReadOnly from "./InputReadOnly";

export default function DetailsProposal({ proposal_id }) {
    const [isModalOpen, setIsModalOpen] = useState(false);

    const openModal = () => setIsModalOpen(true);
    const closeModal = () => setIsModalOpen(false);

    return (
        <>
            <p className="uppercase text-sm text-lf-orange">
                Detalhes da Proposta
            </p>
            <p className="uppercase font-black text-lg text-lf-orange">
                Nº {proposal_id}
            </p>
            <h2 className="uppercase mb-6 mt-6 font-black text-5xl text-lf-blue">
                Revisão da Proposta
            </h2>
            <div className="bg-lf-blue text-white p-8 rounded-3xl">
                <div className="space-y-6">
                    <InputReadOnly
                        title="NOME OU NÚMERO DE AGENTE (C/ML)"
                        value="Nome apelido"
                    />
                    <InputReadOnly
                        title="NOME DO DIRETOR DE DISTRITO JÚNIOR"
                        value="SEM DDJ"
                    />

                    <OptionsReadOnly
                        title="SETOR DE NEGÓCIO"
                        options={["SEGUROS", "FINANCIAMENTOS"]}
                        value="SEGUROS"
                    />

                    <OptionsReadOnly
                        title="TIPO DE SEGURO"
                        options={[
                            "SEGURO VIDA HABITAÇÃO",
                            "SEGURO DE SAÚDE HOSPITALIZAÇÃO",
                            "SEGURO VIDA PLENO",
                        ]}
                        value="SEGURO DE SAÚDE HOSPITALIZAÇÃO"
                    />

                    <OptionsReadOnly
                        title="O TOMADOR É A PRIMEIRA PESSOA SEGURA"
                        options={["SIM", "NÃO"]}
                        value="SIM"
                    />

                    <InputReadOnly
                        title="NOME COMPLETO DO TOMADOR"
                        value="NOME DO TOMADOR"
                    />
                </div>
                <div className="mt-6 flex justify-center">
                    <button
                        onClick={openModal}
                        className="px-6 py-2 text-white font-bold rounded-full bg-lf-orange transition"
                    >
                        Ver mais
                    </button>
                </div>
            </div>

            <DetailModal isOpen={isModalOpen} onClose={closeModal} />
        </>
    );
}
