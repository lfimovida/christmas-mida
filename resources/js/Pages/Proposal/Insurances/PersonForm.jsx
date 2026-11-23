import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head } from "@inertiajs/react";
import TitleSection from "@/Components/TitleSection";
import Person from "@/Components/Proposals/Person";
import { useRef } from "react";
import TestFillButton from "@/Components/TestFillButton";


export default function PersonForm({
    auth,
    genders,
    allowMoreInsuredPersons,
    stepData,
    previousRoute,
    currentInsuredPerson = 0,
    isPolicyHolder = false,
    policyHolderIsAnInsuredPerson = false,
    familyRelationships = [],
    insuranceTypeId = null,
    policyHolderIsCompany = false,
    ccFirst = null,
    asksContactConsent = false,
}) {
    const personRef = useRef(null);

    const getFormTitle = () => {
        if (isPolicyHolder) {
            return `Dados pessoais do tomador`;
        } else {
            return `Dados pessoais da ${currentInsuredPerson}ª pessoa segura`;
        }
    };

    const handleFillTestData = () => {
        if (personRef.current && personRef.current.fillTestData) {
            personRef.current.fillTestData();
        }
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                    Propostas
                </h2>
            }
        >
            <Head title="Propostas" />

            <div className="pt-6 sm:pt-8 md:pt-12 px-4 sm:px-6 md:px-8 lg:px-16 xl:px-40">
                <TitleSection
                    title="Emitir Proposta"
                    subtitle="Aqui estás a emitir uma proposta para seguros"
                />

                <section className="mt-10 pt-5 flex flex-col bg-primary rounded-2xl">
                    <div className="mx-4 sm:mx-6 lg:mx-10 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                        <span className="text-white uppercase font-bold text-xl">
                            {getFormTitle()}
                        </span>
                        <TestFillButton onClick={handleFillTestData} />
                    </div>
                    <section className="mt-5 p-4 sm:p-6 lg:p-10 flex-col bg-white rounded-2xl">
                        <Person
                            ref={personRef}
                            key={
                                isPolicyHolder
                                    ? "policyHolder"
                                    : `insured-${currentInsuredPerson}`
                            }
                            genders={genders}
                            allowMoreInsuredPersons={allowMoreInsuredPersons}
                            stepData={stepData}
                            previousRoute={previousRoute}
                            currentInsuredPerson={currentInsuredPerson}
                            isPolicyHolder={isPolicyHolder}
                            policyHolderIsAnInsuredPerson={policyHolderIsAnInsuredPerson}
                            familyRelationships={familyRelationships}
                            insuranceTypeId={insuranceTypeId}
                            policyHolderIsCompany={policyHolderIsCompany}
                            asksContactConsent={asksContactConsent}
                            ccFirst={ccFirst}
                        />
                    </section>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
