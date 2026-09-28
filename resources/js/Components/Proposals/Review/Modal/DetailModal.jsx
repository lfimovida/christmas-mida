import React from "react";
import { IoClose } from "react-icons/io5";
import { Button } from "@/Components/ui/button";
import InputReadOnly from "../InputReadOnly";
import OptionsReadOnly from "../OptionsReadOnly";
import { useEffect } from "react";
import Modal from "@/Components/Modal";
import AreaInputReadOnly from "../AreaInputReadOnly";
import InsurancePersonInfo from "./InsurancePersonInfo";

const HomeLifeInsurance = ({ proposal }) => {
    const insuranceDetails = proposal.proposal_details?.insurance_details;
    if (!insuranceDetails) return null;
    
    return (
        <>
            <InputReadOnly
                title="É transferência ou seguro novo"
                value={insuranceDetails.type?.name || 'N/A'}
            />

            <InputReadOnly
                title="Prazo para o final do empréstimo"
                value={insuranceDetails.loan_deadline ? `${insuranceDetails.loan_deadline} anos` : 'N/A'}
            />

            <InputReadOnly
                title="Valor do crédito em dívida"
                value={insuranceDetails.credit_amount || 'N/A'}
            />

            <InputReadOnly
                title="Banco Credor"
                value={insuranceDetails.creditor_bank || 'N/A'}
            />

            {insuranceDetails.credits_number && (
                <AreaInputReadOnly
                    title="NÚMERO DO(S) CRÉDITOS"
                    value={insuranceDetails.credits_number}
                />
            )}

            {insuranceDetails.policies_number && (
                <AreaInputReadOnly
                    title="NÚMERO DA(S) APÓLICES"
                    value={insuranceDetails.policies_number}
                />
            )}
        </>
    );
};

// Modal partilhado (LF-100369 B4): role=dialog com nome, Esc, foco preso e
// devolvido a quem abriu, scroll da página bloqueado pelo Headless UI. O
// painel continua escuro, como o ecrã inteiro de antes, para os campos só de
// leitura (texto herdado) não mudarem.
export default function DetailModal({ proposal, isOpen, onClose }) {
    // Como antes: ao abrir e ao fechar, a página volta ao topo.
    useEffect(() => () => {
        window.scrollTo({ top: 0, behavior: "smooth" });
    }, [isOpen]);

    return (
        <Modal
            show={Boolean(isOpen)}
            onClose={onClose}
            maxWidth="7xl"
            labelledBy="detail-modal-title"
            panelClassName="mb-0 max-h-[calc(100dvh-3rem)] overflow-y-auto bg-primary text-white"
        >
            <DetailModalContent {...{ proposal, isOpen, onClose }} />
        </Modal>
    );
}

function DetailModalContent({ proposal, isOpen, onClose }) {
    const insuredPeople = proposal.proposal_details?.insured_people || [];
    // Convert policyholder_first_insured to boolean to handle string "0" or "1"
    const isPolicyholderFirstInsured = !!proposal.proposal_details?.policyholder_first_insured && 
        proposal.proposal_details.policyholder_first_insured !== "0" &&
        proposal.proposal_details.policyholder_first_insured !== 0;
    const hasInsuredPeople =
        (!isPolicyholderFirstInsured &&
            insuredPeople.length > 0) ||
        (isPolicyholderFirstInsured &&
            insuredPeople.length > 1);

    return (
        <>
                    <div className="pt-12 px-10 scroll-m-4">
                        <h2 id="detail-modal-title" className="sr-only">Detalhes da proposta</h2>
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
                            <div className="w-1/2 p-8 rounded-lg">
                                <div className="space-y-6">
                                    <InputReadOnly
                                        title="NOME DE AGENTE"
                                        value={proposal.creator?.name || 'N/A'}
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
                                        value={proposal.business_sector?.name || 'N/A'}
                                    />

                                    <InputReadOnly
                                        title="TIPO DE SEGURO"
                                        value={
                                            proposal.proposal_details
                                                ?.insurance_type?.name || 'N/A'
                                        }
                                    />

                                    <InputReadOnly
                                        title="O TOMADOR É A PRIMEIRA PESSOA SEGURA"
                                        value={
                                            proposal.proposal_details
                                                ?.policyholder_first_insured
                                                ? "Sim"
                                                : "Não"
                                        }
                                    />

                                    {proposal.proposal_details?.policy_holder && (
                                        <InsurancePersonInfo
                                            title="Dados Tomador"
                                            person={
                                                proposal.proposal_details
                                                    .policy_holder
                                            }
                                            // O tomador (que pode ser a 1ª pessoa segura) também deve
                                            // mostrar o histórico de problemas de saúde — inclusive nas
                                            // propostas de saúde. A condição anterior escondia-o
                                            // exatamente em "health-hospitalization".
                                            showHealthFields={true}
                                            isCompany={
                                                proposal.proposal_details
                                                    .policy_holder
                                                    ?.entity_type === "company"
                                            }
                                        />
                                    )}
                                    {hasInsuredPeople && (
                                        <>
                                            {insuredPeople.map(
                                                (person, i) => {
                                                    // Convert policyholder_first_insured to boolean to handle string "0" or "1"
                                                    const isPolicyholderFirstInsured = !!proposal.proposal_details?.policyholder_first_insured &&
                                                        proposal.proposal_details.policyholder_first_insured !== "0" &&
                                                        proposal.proposal_details.policyholder_first_insured !== 0;

                                                    if (isPolicyholderFirstInsured && i === 0) {
                                                        return null;
                                                    }

                                                    const adjustedIndex = i + 1;

                                                    const isHealthInsurance =
                                                        proposal.proposal_details
                                                            ?.insurance_type
                                                            ?.slug ===
                                                        "health-hospitalization";
                                                    const policyHolderIsCompany =
                                                        proposal.proposal_details
                                                            ?.policy_holder
                                                            ?.entity_type === "company";

                                                    return (
                                                        <div key={person?.id || i}>
                                                            <InsurancePersonInfo
                                                                title={`Dados
                                                                 da ${adjustedIndex}ª pessoa segura`}
                                                                person={person}
                                                                showFamilyRelationship={isHealthInsurance && !policyHolderIsCompany}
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
                                    {proposal.proposal_details?.insurance_type
                                        ?.slug == "home-life" && (
                                        <HomeLifeInsurance
                                            proposal={proposal}
                                        />
                                    )}
                                    <InputReadOnly
                                        title="Fracionamento"
                                        value={
                                            proposal.proposal_details
                                                ?.payment_splitting?.name || 'N/A'
                                        }
                                    />
                                    <InputReadOnly
                                        title="IBAN"
                                        value={proposal.proposal_details?.iban || 'N/A'}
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
                                    {proposal.proposal_details?.insurance_details
                                        ?.plan && (
                                        <InputReadOnly
                                            title="Plano de coberturas"
                                            value={
                                                proposal.proposal_details
                                                    ?.insurance_details?.plan?.name || 'N/A'
                                            }
                                        />
                                    )}
                                    {proposal.proposal_details?.insurance_details
                                        ?.risk && (
                                        <InputReadOnly
                                            title="Risco a abranger pelas coberturas"
                                            value={
                                                proposal.proposal_details
                                                    ?.insurance_details?.risk?.name || 'N/A'
                                            }
                                        />
                                    )}
                                    {proposal.proposal_details?.insurance_details
                                        ?.insured_amount != null && proposal.proposal_details.insurance_details.insured_amount !== '' && (
                                        <InputReadOnly
                                            title="Capital Seguro"
                                            value={proposal.proposal_details.insurance_details.insured_amount}
                                        />
                                    )}
                                    {proposal.proposal_details
                                        ?.insurance_coverages && proposal.proposal_details.insurance_coverages.length > 0 && (
                                        <OptionsReadOnly
                                            title="Coberturas contratadas"
                                            options={(
                                                proposal.proposal_details
                                                    .insurance_coverages || []
                                            ).map((coverage) => coverage?.name || 'N/A')}
                                            value={(
                                                proposal.proposal_details
                                                    .insurance_coverages || []
                                            ).map((coverage) => coverage?.name || 'N/A')}
                                        />
                                    )}
                                    {proposal.proposal_details?.notes && (
                                        <AreaInputReadOnly
                                            title="NOTAS"
                                            value={proposal.proposal_details.notes}
                                        />
                                    )}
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
