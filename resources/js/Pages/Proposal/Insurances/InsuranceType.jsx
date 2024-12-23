import InputError from "@/Components/InputError";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import TitleSection from "@/Components/TitleSection";
import CheckboxInput from "@/Components/CheckboxInput";
import BackButton from "@/Components/BackButton";
import { useEffect } from "react";

export default function InsuranceType({ auth, insurances, stepData, previousRoute }) {
    console.log(stepData);
    const { data, setData, post, processing, errors } = useForm({
        insurance: stepData?.insurance || "",
    });

    const handleChange = (e) => {
        const newData = e.target.value != data.insurance ? e.target.value : "";
        setData("insurance", newData);
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.insurance-type-post"));
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Propostas
                </h2>
            }
        >
            <Head title="Propostas" />

            <div className="pt-12 px-40">
                <TitleSection
                    title="Emitir Proposta"
                    subtitle="Aqui estás a emitir uma proposta para seguros"
                />

                <section className="mt-10 pt-5 flex flex-col bg-lf-blue rounded-3xl">
                    <div className="ml-10 flex flex-col gap-1 ">
                        <span className="text-white uppercase font-bold text-xl">
                            QUAL É A PROPOSTA DE SEGURO?
                        </span>
                        <span className="text-white text-xs">
                            Relembramos ser possível vendermos mais produtos
                            fazendo venda cruzada, assim protegemos ainda mais o
                            nosso cliente.
                        </span>
                    </div>
                    <section className="mt-5 p-10 flex-col bg-white rounded-3xl">
                        <div className="inline-flex">
                            <span className="text-lf-blue uppercase font-bold">
                                Tipo de Seguro
                            </span>
                            <span className="text-lf-orange uppercase font-bold">
                                *
                            </span>
                        </div>

                        <form onSubmit={submit}>
                            <InputError
                                className="mt-1"
                                message={
                                    errors.insurance &&
                                    "Escolha um tipo de seguro"
                                }
                            />

                            <div className="mt-2">
                                {insurances.map((item, i) => (
                                    <div key={i}>
                                        <CheckboxInput
                                            checked={
                                                data.insurance == item.id
                                            }
                                            value={item.id}
                                            onChange={handleChange}
                                            name={item.name}
                                        />
                                    </div>
                                ))}
                            </div>

                            <BackButton previousRoute={previousRoute}/>


                            <PrimaryButton
                                disabled={processing}
                                className="mt-5 ml-2"
                            >
                                Seguinte
                            </PrimaryButton>
                        </form>
                    </section>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
