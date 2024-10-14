import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import InputError from "@/Components/InputError";
import { Link, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";

export default function FullLifeInsuranceStep1Form({
    auth,
    payment_splittings,
    coverages,
}) {
    const { data, setData, post, processing, errors } = useForm({
        starting_date: "",
        insured_amount: "",
        payment_splitting: "",
        iban: "",
        selected_coverages: [],
        notes: "",
    });

    const handlePaymentSplittingChange = (e) => {
        const newData =
            e.target.value != data.payment_splitting ? e.target.value : "";
        setData("payment_splitting", newData);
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
        post(route("proposal.full-life-insurance-step-1-post"));
    };

    return (
        <InsuranceProposalsLayout
            auth={auth}
            formTitle="SEGURO DE VIDA PLENO"
        >
            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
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
                        id="insured_amount"
                        type="text"
                        name="insured_amount"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="CAPITAL SEGURO *"
                        onChange={(e) =>
                            setData("insured_amount", e.target.value)
                        }
                        errorMessage={
                            errors.insured_amount && "Insira o capital seguro"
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

                    <div className="flex flex-col">
                        <div className="inline-flex">
                            <span className="text-lf-blue uppercase font-bold">
                                Coberturas contratadas
                            </span>
                            <span className="text-lf-orange uppercase font-bold">
                                *
                            </span>
                        </div>

                        <InputError
                            className="mt-1"
                            message={
                                errors.selected_coverages &&
                                "Escolha as coberturas contratadas"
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
                        id="iban"
                        type="text"
                        name="iban"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="IBAN *"
                        onChange={(e) => setData("iban", e.target.value)}
                        errorMessage={errors.iban && "Insira o IBAN"}
                    />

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
