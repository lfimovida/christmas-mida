import useEffect from "react";

import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import InputError from "@/Components/InputError";
import { Link, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";

export default function HomeLifeInsuranceStep1Form({
    auth,
    payment_splittings,
    coverages,
}) {
    const { data, setData, post, processing, errors } = useForm({
        is_new_insurance: null,
        starting_date: "",
        funding_deadline: "",
        payment_splitting: "",
        credit_amount: "",
        creditor_bank: "",
        number_of_credits: "",
        policies_numbers: "",
        iban: "",
        selected_coverages: [],
        notes: "",
    });

    const handlePaymentSplittingChange = (e) => {
        const newData =
            e.target.value != data.payment_splitting ? e.target.value : "";
        setData("payment_splitting", newData);
    };

    const handleInitialInsuranceOptionChange = (e) => {
        if (e.target.value == "NOVO") {
            setData(
                "is_new_insurance",
                data.is_new_insurance == true ? null : true
            );
        } else if (e.target.value == "TRANSFERÊNCIA") {
            setData(
                "is_new_insurance",
                data.is_new_insurance == false ? null : false
            );
        }
    };

    const handleCoveragesChange = (e) => {
        const value = e.target.value;
        const isChecked = e.target.checked;

        let previousCoverages = [...data.selected_coverages];

        if (isChecked) {
            setData("selected_coverages", [...previousCoverages, value]);
        } else {
            const newCoverages = previousCoverages.filter(function (item) {
                return item !== value;
            });
            setData("selected_coverages", newCoverages);
        }
    };

    const isCoverageChecked = (coverage) => {
        return data.selected_coverages.includes(coverage);
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.home-life-insurance-step-1-post"));
    };

    return (
        <InsuranceProposalsLayout
            auth={auth}
            formTitle="Seguro de Vida Habitação"
        >
            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
                    <div className="flex flex-col">
                        <div className="inline-flex">
                            <span className="text-lf-blue uppercase font-bold">
                                É TRANSFERÊNCIA OU SEGURO NOVO
                            </span>
                            <span className="text-lf-orange uppercase font-bold">
                                *
                            </span>
                        </div>

                        <InputError
                            className="mt-1"
                            message={
                                errors.is_new_insurance &&
                                "Escolha se é transferência ou um novo seguro"
                            }
                        />

                        <div className="mt-2">
                            <div>
                                <div className="inline-flex items-center gap-2">
                                    <input
                                        className="rounded-sm border-none  bg-lf-light-gray size-6 opacity-60"
                                        type="checkbox"
                                        checked={data.is_new_insurance == false}
                                        value="TRANSFERÊNCIA"
                                        onChange={
                                            handleInitialInsuranceOptionChange
                                        }
                                    />
                                    <span className="text-normal text-black">
                                        TRANSFERÊNCIA
                                    </span>
                                </div>
                                </div>
                                <div>
                                <div className="inline-flex items-center gap-2">
                                    <input
                                        className="rounded-sm border-none  bg-lf-light-gray size-6 opacity-60"
                                        type="checkbox"
                                        checked={data.is_new_insurance == true}
                                        value="NOVO"
                                        onChange={
                                            handleInitialInsuranceOptionChange
                                        }
                                    />
                                    <span className="text-normal text-black">
                                        NOVO
                                    </span>
                                </div>
                                </div>
                        </div>
                    </div>

                    <TextInput
                        id="starting_date"
                        type="text"
                        name="starting_date"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="DATA DE INÍCIO *"
                        onChange={(e) =>
                            setData("starting_date", e.target.value)
                        }
                        errorMessage={
                            errors.starting_date && "Insira a data de início"
                        }
                    />

                    <TextInput
                        id="funding_deadline"
                        type="text"
                        name="funding_deadline"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="PRAZO PARA O FINAL DO EMPRÉSTIMO *"
                        onChange={(e) =>
                            setData("funding_deadline", e.target.value)
                        }
                        errorMessage={
                            errors.funding_deadline &&
                            "Insira o prazo para o final do empréstimo"
                        }
                    />

                    <div className="flex flex-col">
                        <div className="inline-flex">
                            <span className="text-lf-blue uppercase font-bold">
                                Fracionamento
                            </span>
                            <span className="text-lf-orange uppercase font-bold">
                                *
                            </span>
                        </div>

                        <InputError
                            className="mt-1"
                            message={
                                errors.payment_splitting &&
                                "Escolha o fracionamento pretendido"
                            }
                        />

                        <div className="mt-2">
                            {payment_splittings.map((item, i) => (
                                <div key={i}>
                                    <div className="inline-flex items-center gap-2">
                                        <input
                                            className="rounded-sm border-none  bg-lf-light-gray size-6 opacity-60"
                                            type="checkbox"
                                            checked={
                                                data.payment_splitting ==
                                                item.name
                                            }
                                            value={item.name}
                                            onChange={
                                                handlePaymentSplittingChange
                                            }
                                        />
                                        <span className="text-normal text-black uppercase">
                                            {item.name}
                                        </span>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>

                    <TextInput
                        id="credit_amount"
                        type="text"
                        name="credit_amount"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="VALOR DO CRÉDITO EM DÍVIDA *"
                        onChange={(e) =>
                            setData("credit_amount", e.target.value)
                        }
                        errorMessage={
                            errors.credit_amount &&
                            "Insira o valor do crédito em dívida"
                        }
                    />

                    <TextInput
                        id="creditor_bank"
                        type="text"
                        name="creditor_bank"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="BANCO CREDOR *"
                        onChange={(e) =>
                            setData("creditor_bank", e.target.value)
                        }
                        errorMessage={
                            errors.creditor_bank && "Insira o banco credor"
                        }
                    />

                    <TextInput
                        id="number_of_credits"
                        type="text"
                        name="number_of_credits"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="NÚMERO DO(S) CRÉDITOS"
                        onChange={(e) =>
                            setData("number_of_credits", e.target.value)
                        }
                        errorMessage={
                            errors.number_of_credits &&
                            "Insira o número do(s) créditos"
                        }
                    />

                    <TextInput
                        id="policies_numbers"
                        type="text"
                        name="policies_numbers"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="NÚMERO DA(S) APÓLICES"
                        onChange={(e) =>
                            setData("policies_numbers", e.target.value)
                        }
                        errorMessage={
                            errors.policies_numbers &&
                            "Insira o número da(s) apólices"
                        }
                    />

                    <TextInput
                        id="iban"
                        type="text"
                        name="iban"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="IBAN *"
                        onChange={(e) => setData("iban", e.target.value)}
                        errorMessage={errors.iban && "Insira o IBAN"}
                    />

                    <div className="flex flex-col">
                        <div className="inline-flex">
                            <span className="text-lf-blue uppercase font-bold">
                                Cobertura
                            </span>
                            <span className="text-lf-orange uppercase font-bold">
                                *
                            </span>
                        </div>

                        <InputError
                            className="mt-1"
                            message={
                                errors.selected_coverages &&
                                "Escolha uma das coberturas"
                            }
                        />

                        <div className="mt-2">
                            {coverages.map((item, i) => (
                                <div key={i}>
                                    <div className="inline-flex items-center gap-2">
                                        <input
                                            className="rounded-sm border-none  bg-lf-light-gray size-6 opacity-60"
                                            type="checkbox"
                                            checked={isCoverageChecked(item)}
                                            value={item}
                                            onChange={handleCoveragesChange}
                                        />
                                        <span className="text-normal text-black">
                                            {item}
                                        </span>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>

                    <TextInput
                        id="notes"
                        type="text"
                        name="notes"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="NOTAS (EX: DESCONTO APLICADO; MELHOR HORA PARA ENTRAR EM CONTACTO COM O CLIENTE, USO E PORTE DE ARMA, ETC)"
                        onChange={(e) => setData("notes", e.target.value)}
                        errorMessage={
                            errors.notes && "Insira as notas em falta"
                        }
                    />
                </div>

                <Link href={route("proposal.insurance-type")}>
                    <SecondaryButton>Anterior</SecondaryButton>
                </Link>

                <PrimaryButton disabled={processing} className="mt-5 ml-2">
                    Seguinte
                </PrimaryButton>
            </form>
        </InsuranceProposalsLayout>
    );
}
