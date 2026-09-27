import React from "react";
import { IoClose } from "react-icons/io5";
import InputReadOnly from "../InputReadOnly";
import OptionsReadOnly from "../OptionsReadOnly";
import { useEffect } from "react";
import useEscapeKey from "@/Components/useEscapeKey";
import PersonInfo from "./InsurancePersonInfo";
import AreaInputReadOnly from "../AreaInputReadOnly";
import FundingHolderInfo from "./FundingHolderInfo";

export default function FundingDetailModal({ proposal, isOpen, onClose }) {
    useEscapeKey(onClose);

    useEffect(() => {
        if (isOpen) {
            document.body.style.overflow = "hidden";
        } else {
            document.body.style.overflow = "";
        }

        return () => {
            document.body.style.overflow = "";
            window.scrollTo({ top: 0, behavior: "smooth" });
        };
    }, [isOpen]);

    if (!isOpen) return null;

    return (
        <>
            {/* Modal */}
            {isOpen && (
                <div className="fixed inset-0 flex justify-center text-white bg-primary overflow-auto z-50">
                    <div className="pt-12 px-10 scroll-m-4">
                        <div className="flex justify-end">
                            <div
                                onClick={onClose}
                                className="flex cursor-pointer items-center space-x-2 "
                            >
                                <IoClose size={20} />
                                <span className="text-sm font-medium">
                                    Fechar
                                </span>
                            </div>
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
                            <button
                                onClick={onClose}
                                className="px-6 uppercase py-2 bg-accent text-accent-foreground font-bold rounded-full hover:bg-accent-hover transition"
                            >
                                Voltar
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </>
    );
}
