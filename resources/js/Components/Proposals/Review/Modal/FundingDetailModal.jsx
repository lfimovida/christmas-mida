import React from "react";
import { IoClose } from "react-icons/io5";
import { Button } from "@/Components/ui/button";
import InputReadOnly from "../InputReadOnly";
import OptionsReadOnly from "../OptionsReadOnly";
import { useEffect } from "react";
import Modal from "@/Components/Modal";
import PersonInfo from "./InsurancePersonInfo";
import AreaInputReadOnly from "../AreaInputReadOnly";
import FundingHolderInfo from "./FundingHolderInfo";

// Modal partilhado (LF-100369 B4): role=dialog com nome, Esc, foco preso e
// devolvido a quem abriu, scroll da página bloqueado pelo Headless UI. O
// painel continua escuro, como o ecrã inteiro de antes, para os campos só de
// leitura (texto herdado) não mudarem.
export default function FundingDetailModal({ proposal, isOpen, onClose }) {
    // Como antes: ao abrir e ao fechar, a página volta ao topo.
    useEffect(() => () => {
        window.scrollTo({ top: 0, behavior: "smooth" });
    }, [isOpen]);

    return (
        <Modal
            show={Boolean(isOpen)}
            onClose={onClose}
            maxWidth="7xl"
            labelledBy="funding-detail-modal-title"
            panelClassName="mb-0 max-h-[calc(100dvh-3rem)] overflow-y-auto bg-primary text-white"
        >
            <FundingDetailModalContent {...{ proposal, isOpen, onClose }} />
        </Modal>
    );
}

function FundingDetailModalContent({ proposal, isOpen, onClose }) {
    return (
        <>
                    <div className="pt-12 px-10 scroll-m-4">
                        <h2 id="funding-detail-modal-title" className="sr-only">Detalhes da proposta de financiamento</h2>
                        <div className="flex justify-end">
                            <button
                                type="button"
                                onClick={onClose}
                                className="flex items-center space-x-2 rounded-full px-2 py-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                            >
                                <IoClose size={20} aria-hidden="true" />
                                <span className="text-sm font-medium">
                                    Fechar
                                </span>
                            </button>
                        </div>

                        <div className="flex flex-row">
                            <div className="p-8 rounded-lg">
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

                                    {proposal.proposal_details?.account_holders?.map(
                                        (person, i) => {
                                            return (
                                                <div key={person.id}>
                                                    <FundingHolderInfo
                                                        title={`Dados
                                                                do ${
                                                                    i + 1
                                                                }º Titular`}
                                                        person={person}
                                                    />
                                                </div>);
                                        }
                                    ) || <div>Nenhum titular encontrado</div>}

                                    <InputReadOnly
                                        title="CAPITAL REQUISITADO"
                                        value={
                                            proposal.proposal_details?.requested_capital
                                                ? parseFloat(proposal.proposal_details.requested_capital)
                                                    .toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 4 }) + "€"
                                                : "N/A"
                                        }
                                    />
                                </div>
                            </div>
                        </div>

                        <div className="flex justify-center p-4 pb-14">
                            <Button
                                type="button"
                                size="lg"
                                onClick={onClose}
                                className="uppercase"
                            >
                                Voltar
                            </Button>
                        </div>
                    </div>
        </>
    );
}
