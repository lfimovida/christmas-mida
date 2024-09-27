import InputError from "@/Components/InputError";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, useForm } from "@inertiajs/react";
import { IoMdArrowDropdown } from "react-icons/io";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";

export default function FirstInsuredPersonForm({ auth, genders }) {
    const { data, setData, post, processing, errors } = useForm({
        starting_date: '',
        add_new_insured_person: null,
        payment_splitting : ''
    });

    const handleNewInsuredPersonChoice = (e) => {
        if (e.target.value == "SIM") {
            setData(
                "add_new_insured_person",
                data.add_new_insured_person == true ? null : true
            );
        } else if (e.target.value == "NÃO") {
            setData(
                "add_new_insured_person",
                data.add_new_insured_person == false ? null : false
            );
        }
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("proposals.first-insured-person-post"));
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
                <section className="flex justify-center">
                    <div className="w-full flex justify-between items-center">
                        <div className="flex flex-col">
                            <span className="uppercase font-black text-5xl text-lf-blue">
                                Emitir Proposta
                            </span>
                            <span>
                                Aqui estás a emitir uma proposta para seguros
                            </span>
                        </div>
                        <div className="inline-flex items-center bg-white rounded-lg px-4">
                            <span className="uppercase  text-black text-base">
                                Contactar suporte
                            </span>
                            <IoMdArrowDropdown color="#00A4DF"></IoMdArrowDropdown>
                        </div>
                    </div>
                </section>

                <section className="mt-10 pt-5 flex flex-col bg-lf-blue rounded-3xl">
                    <span className="ml-10 text-white uppercase font-bold text-xl">
                        Seguro Saúde Hospitalização
                    </span>
                    <section className="mt-5 p-10 flex-col bg-white rounded-3xl">
                        <form onSubmit={submit}>
                            <div className="flex flex-col gap-10">

                                <TextInput
                                    id="starting_date"
                                    type="text"
                                    name="starting_date"
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="DATA DE INÍCIO *"
                                    isFocused={true}
                                    onChange={(e) =>
                                        setData("starting_date", e.target.value)
                                    }
                                    errorMessage={
                                        errors.email && "Insira a data de início"
                                    }
                                />

                                <div className="mt-2">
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
                                                errors.add_new_insured_person &&
                                                "Escolha uma das opções"
                                            }
                                        />
                                        <div className="inline-flex items-center gap-2">
                                            <input
                                                className="rounded-sm border-none  bg-lf-light-gray size-5 opacity-60"
                                                type="checkbox"
                                                checked={
                                                    data.add_new_insured_person ==
                                                    true
                                                }
                                                value="SIM"
                                                onChange={
                                                    handleNewInsuredPersonChoice
                                                }
                                            />
                                            <span className="text-normal text-black">
                                                SIM
                                            </span>
                                        </div>
                                        <div className="inline-flex items-center gap-2">
                                            <input
                                                className="rounded-sm border-none  bg-lf-light-gray size-5 opacity-60"
                                                type="checkbox"
                                                checked={
                                                    data.add_new_insured_person ==
                                                    false
                                                }
                                                value="NÃO"
                                                onChange={
                                                    handleNewInsuredPersonChoice
                                                }
                                            />
                                            <span className="text-normal text-black">
                                                NÃO
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <Link
                                href={route("proposals.policyholder-question")}
                            >
                                <SecondaryButton>Anterior</SecondaryButton>
                            </Link>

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
