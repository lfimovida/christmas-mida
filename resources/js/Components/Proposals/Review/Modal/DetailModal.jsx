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
                value={proposal.specific.specific.type.name}
            />

            <InputReadOnly
                title="Prazo para o final do empréstimo"
                value={`${proposal.specific.specific.loan_deadline} anos`}
            />

            <InputReadOnly
                title="Valor do crédito em dívida"
                value={proposal.specific.specific.credit_amount}
            />

            <InputReadOnly
                title="Banco Credor"
                value={proposal.specific.specific.creditor_bank}
            />

            <AreaInputReadOnly
                title="NÚMERO DO(S) CRÉDITOS"
                value={proposal.specific.specific.credits_number}
            />

            <AreaInputReadOnly
                title="NÚMERO DA(S) APÓLICES"
                value={proposal.specific.specific.policies_number}
            />
        </>
    );
};

export default function DetailModal({
    proposal,
    businessSectorNames,
    insuranceNames,
    isOpen,
    onClose,
}) {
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

    const insuredPeople = proposal.specific.insured_people;
    const hasInsuredPeople =
        (!proposal.specific.policyholder_first_insured &&
            insuredPeople.length > 0) ||
        (proposal.specific.policyholder_first_insured &&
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
                                    value={
                                        proposal.specific.insurance_type.name
                                    }
                                />

                                <OptionsReadOnly
                                    title="O TOMADOR É A PRIMEIRA PESSOA SEGURA"
                                    options={["Sim", "Não"]}
                                    value={
                                        proposal.specific
                                            .policyholder_first_insured
                                            ? "Sim"
                                            : "Não"
                                    }
                                />

                                <PersonInfo
                                    title="Dados Tomador"
                                    person={proposal.specific.policy_holder}
                                />

                                {hasInsuredPeople && (
                                    <>
                                        {proposal.specific.insured_people.map(
                                            (person, i) => {
                                                if (
                                                    proposal.specific
                                                        .policyholder_first_insured &&
                                                    i === 0
                                                ) {
                                                    return null;
                                                }

                                                const adjustedIndex = proposal
                                                    .specific
                                                    .policyholder_first_insured
                                                    ? i
                                                    : i + 1;

                                                return (
                                                    <div key={person.id}>
                                                        <PersonInfo
                                                            title={`Dados
                                                                 da ${currentInsuredPerson}ª pessoa segura${adjustedIndex}`}
                                                            person={person}
                                                        />
                                                    </div>
                                                );
                                            }
                                        )}
                                    </>
                                )}

                                {proposal.specific.insurance_type.slug ==
                                    "home-life" && (
                                    <HomeLifeInsurance proposal={proposal} />
                                )}

                                <InputReadOnly
                                    title="Fracionamento"
                                    value={
                                        proposal.specific.payment_splitting.name
                                    }
                                />

                                <InputReadOnly
                                    title="IBAN"
                                    value={proposal.specific.iban}
                                />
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
