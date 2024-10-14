import InputError from "@/Components/InputError";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, useForm } from "@inertiajs/react";
import { IoMdArrowDropdown } from "react-icons/io";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TitleSection from "@/Components/TitleSection";

export default function PolicyholderQuestion({ auth }) {
    const { data, setData, post, processing, errors } = useForm({
        is_first_insured: null,
    });

    const handleChange = (e) => {
        if (e.target.value == "SIM") {
            setData(
                "is_first_insured",
                data.is_first_insured == true ? null : true
            );
        } else if (e.target.value == "NÃO") {
            setData(
                "is_first_insured",
                data.is_first_insured == false ? null : false
            );
        }
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.policyholder-question-post"));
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
                    <span className="ml-10 text-white uppercase font-bold text-xl">
                        A TUA CARTEIRA ESTÁ A AUMENTAR, PARABÉNS!
                    </span>
                    <section className="mt-5 p-10 flex-col bg-white rounded-3xl">
                        <div className="inline-flex">
                            <span className="text-lf-blue uppercase font-bold">
                                O tomador é a primeira pessoa segura?
                            </span>
                            <span className="text-lf-orange uppercase font-bold">
                                *
                            </span>
                        </div>

                        <form onSubmit={submit}>
                            <InputError
                                className="mt-1"
                                message={
                                    errors.is_first_insured &&
                                    "Escolha uma das opções"
                                }
                            />

                            <div className="mt-2">
                                <div className="flex flex-col">
                                    <div className="inline-flex items-center gap-2">
                                        <input
                                            className="rounded-sm border-none  bg-lf-light-gray size-5 opacity-60"
                                            type="checkbox"
                                            checked={
                                                data.is_first_insured == true
                                            }
                                            value="SIM"
                                            onChange={handleChange}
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
                                                data.is_first_insured == false
                                            }
                                            value="NÃO"
                                            onChange={handleChange}
                                        />
                                        <span className="text-normal text-black">
                                            NÃO
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <Link href={route("proposal.insurance-type")}>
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
