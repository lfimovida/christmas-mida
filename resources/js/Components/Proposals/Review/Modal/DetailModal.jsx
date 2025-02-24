import React from "react";
import { IoClose } from "react-icons/io5";
import InputReadOnly from "../InputReadOnly";
import OptionsReadOnly from "../OptionsReadOnly";
import { useEffect } from "react";
import useEscapeKey from "@/Components/useEscapeKey";
import PersonInfo from "./PersonInfo";
import AreaInputReadOnly from "../AreaInputReadOnly";

const HomeLifeInsurance = ({ proposal }) => {
    return (
        <>
            <InputReadOnly
                title="É transferência ou seguro novo"
                value={proposal.proposal_details.insurance_details.type.name}
            />

            <InputReadOnly
                title="Prazo para o final do empréstimo"
                value={`${proposal.proposal_details.insurance_details.loan_deadline} anos`}
            />

            <InputReadOnly
                title="Valor do crédito em dívida"
                value={
                    proposal.proposal_details.insurance_details.credit_amount
                }
            />

            <InputReadOnly
                title="Banco Credor"
                value={
                    proposal.proposal_details.insurance_details.creditor_bank
                }
            />

            <AreaInputReadOnly
                title="NÚMERO DO(S) CRÉDITOS"
                value={
                    proposal.proposal_details.insurance_details.credits_number
                }
            />

            <AreaInputReadOnly
                title="NÚMERO DA(S) APÓLICES"
                value={
                    proposal.proposal_details.insurance_details.policies_number
                }
            />
        </>
    );
};

export default function DetailModal({ proposal, isOpen, onClose }) {
    console.log(proposal);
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

    const insuredPeople = proposal.proposal_details.insured_people;
    const hasInsuredPeople =
        (!proposal.proposal_details.policyholder_first_insured &&
            insuredPeople.length > 0) ||
        (proposal.proposal_details.policyholder_first_insured &&
            insuredPeople.length > 1);

    return (
        <>
            {/* Modal */}
            {isOpen && (
                <div className="fixed inset-0 flex justify-center text-white bg-lf-blue overflow-auto z-50">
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
                            <div className="w-1/2 p-8 rounded-lg">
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
                                        value={
                                            proposal.proposal_details
                                                .insurance_type.name
                                        }
                                    />

                                    <InputReadOnly
                                        title="O TOMADOR É A PRIMEIRA PESSOA SEGURA"
                                        value={
                                            proposal.proposal_details
                                                .policyholder_first_insured
                                                ? "Sim"
                                                : "Não"
                                        }
                                    />

                                    <PersonInfo
                                        title="Dados Tomador"
                                        person={
                                            proposal.proposal_details
                                                .policy_holder
                                        }
                                    />
                                    {hasInsuredPeople && (
                                        <>
                                            {proposal.proposal_details.insured_people.map(
                                                (person, i) => {
                                                    if (
                                                        proposal
                                                            .proposal_details
                                                            .policyholder_first_insured &&
                                                        i === 0
                                                    ) {
                                                        return null;
                                                    }

                                                    const adjustedIndex =
                                                        proposal
                                                            .proposal_details
                                                            .policyholder_first_insured
                                                            ? i
                                                            : i + 1;

                                                    return (
                                                        <div key={person.id}>
                                                            <PersonInfo
                                                                title={`Dados
                                                                 da ${adjustedIndex}ª pessoa segura`}
                                                                person={person}
                                                            />
                                                        </div>
                                                    );
                                                }
                                            )}
                                        </>
                                    )}
                                </div>
                            </div>
                            <div className="w-1/2 p-8 rounded-lg">
                                <div className="space-y-6">
                                    {proposal.proposal_details.insurance_type
                                        .slug == "home-life" && (
                                        <HomeLifeInsurance
                                            proposal={proposal}
                                        />
                                    )}
                                    <InputReadOnly
                                        title="Fracionamento"
                                        value={
                                            proposal.proposal_details
                                                .payment_splitting.name
                                        }
                                    />
                                    <InputReadOnly
                                        title="IBAN"
                                        value={proposal.proposal_details.iban}
                                    />
                                    {proposal.proposal_details.insurance_details
                                        .plan && (
                                        <InputReadOnly
                                            title="Plano de coberturas"
                                            value={
                                                proposal.proposal_details
                                                    .insurance_details.plan.name
                                            }
                                        />
                                    )}
                                    {proposal.proposal_details.insurance_details
                                        .risk && (
                                        <InputReadOnly
                                            title="Risco a abranger pelas coberturas"
                                            value={
                                                proposal.proposal_details
                                                    .insurance_details.risk.name
                                            }
                                        />
                                    )}
                                    {proposal.proposal_details
                                        .insurance_coverages && (
                                        <OptionsReadOnly
                                            title="Coberturas contratadas"
                                            options={(
                                                proposal.proposal_details
                                                    .insurance_coverages || []
                                            ).map((coverage) => coverage.name)}
                                            value={(
                                                proposal.proposal_details
                                                    .insurance_coverages || []
                                            ).map((coverage) => coverage.name)}
                                        />
                                    )}
                                </div>
                            </div>
                        </div>

                        <div className="flex justify-center p-4 pb-14">
                            <button
                                onClick={onClose}
                                className="px-6 uppercase py-2 bg-lf-orange text-white font-bold rounded-full hover:bg-lf-orange-light transition"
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
