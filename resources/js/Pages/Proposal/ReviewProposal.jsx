import React from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head } from "@inertiajs/react";
import { IoMdDownload } from "react-icons/io";
import DetailsProposal from "@/Components/Proposals/Review/Details";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import TextAreaInput from "@/Components/TextAreaInput";
import MonetaryInput from "@/Components/MonetaryInput";
import { useForm, Link } from "@inertiajs/react";
import TitleWithErrorInput from "@/Components/TitleWithErrorInput";
import { useState } from "react";
import StatusHistoryModal from "@/Components/Proposals/Review/Modal/StatusHistoryModal";

export default function ReviewProposal({
    auth,
    proposal,
    businessSectors,
    insuranceTypes,
    statuses,
    statusHistory,
    plans,
    coverages,
    risks,
}) {
    console.log(statusHistory[0].description);

    const [isModalOpen, setIsModalOpen] = useState(false);

    const { data, setData, post, processing, errors } = useForm({
        new_status: proposal.status.id,
        base_api: "",
        complementary_api: "",
        number: "",
        notes: "",
    });

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.review-specific-post", { id: proposal.id }));
    };

    const statusIsApproved = () => {
        const approvedStatus = statuses.find(
            (status) => status.slug === "insurance-approved"
        );

        return approvedStatus.id.toString() === data.new_status;
    };

    const onStatusChanged = (value) => {
        setData("new_status", value);
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Rever Proposta
                </h2>
            }
        >
            <Head title="Rever Proposta" />

            <div className="pt-12 px-40">
                <div className="flex min-h-screen">
                    <StatusHistoryModal
                        statusHistory={statusHistory}
                        isOpen={isModalOpen}
                        onClose={() => setIsModalOpen(false)}
                    />

                    {/* Coluna Esquerda */}
                    <div className="w-1/2 pr-8 rounded-lg">
                        <DetailsProposal
                            proposal={proposal}
                            insuranceTypes={insuranceTypes}
                            businessSectors={businessSectors}
                            plans={plans}
                            coverages={coverages}
                            risks={risks}
                        />
                    </div>

                    <div className="w-1/2 p-8 rounded-3xl bg-white flex flex-col">
                        <form onSubmit={submit}>
                            <div className="flex flex-col">
                                <button
                                    type="button"
                                    className="cursor-pointer text-lf-orange font-semibold text-xs underline text-end"
                                    onClick={() => setIsModalOpen(true)}
                                >
                                    Ver atualizações de estado
                                </button>

                                <div className="space-y-6">
                                    <SingleSelectionInput
                                        title="Atribuir estado"
                                        value={data.new_status}
                                        options={statuses}
                                        onChange={onStatusChanged}
                                        eloquent
                                        errorMessage={
                                            errors.new_status &&
                                            "Insira um estado"
                                        }
                                    />

                                    <TextAreaInput
                                        title="Notas"
                                        optional
                                        placeholder={
                                            statusHistory[0].description ??
                                            "SE TENS ALGO A ACRESCENTAR, FÁ-LO AQUI..."
                                        }
                                        className="mt-2 rounded-lg bg-gray-100 "
                                        onChange={(e) =>
                                            setData("notes", e.target.value)
                                        }
                                        errorMessage={
                                            errors.notes &&
                                            "Insira uma descrição para o estado"
                                        }
                                    />
                                </div>

                                <span className="mt-10 underline font-bold text-lf-blue mb-5 uppercase">
                                    Preencher em caso de aprovação
                                </span>

                                <div className="space-y-6">
                                    <MonetaryInput
                                        title="Atribuir API Base"
                                        hideEuroIcon
                                        className="mt-2 rounded-lg"
                                        onChange={(e) =>
                                            setData("base_api", e.target.value)
                                        }
                                        errorMessage={
                                            errors.base_api &&
                                            "Insira o API base"
                                        }
                                        disabled={!statusIsApproved()}
                                        optional={!statusIsApproved()}
                                        value={data.base_api}
                                    />

                                    <MonetaryInput
                                        title="Atribuir API Complementar"
                                        hideEuroIcon
                                        className="mt-2 rounded-lg"
                                        onChange={(e) =>
                                            setData(
                                                "complementary_api",
                                                e.target.value
                                            )
                                        }
                                        errorMessage={
                                            errors.complementary_api &&
                                            "Insira o API complementar"
                                        }
                                        value={data.complementary_api}
                                        optional={!statusIsApproved()}
                                        disabled={!statusIsApproved()}
                                    />

                                    <div className="w-full">
                                        <TitleWithErrorInput
                                            title="Atribuir Número de Apólice"
                                            optional={!statusIsApproved()}
                                            disabled={!statusIsApproved()}
                                            errorMessage={
                                                errors.number &&
                                                "Insira o número da apólice"
                                            }
                                        />
                                        <div className="flex space-x-2 w-full">
                                            <input
                                                value={
                                                    proposal.proposal_details
                                                        .insurance_type.rv_code
                                                }
                                                disabled={!statusIsApproved()}
                                                className={`mt-2 rounded-lg bg-lf-light-gray p-3 text-center w-1/3 ${
                                                    errors.number
                                                        ? "border border-red-500 focus:border-red-500 focus:ring-0"
                                                        : "border-none focus:border-none focus:ring-0"
                                                }`}
                                                readOnly
                                            />
                                            <input
                                                type="text"
                                                className={`mt-2 rounded-lg bg-lf-light-gray p-3 w-full ${
                                                    errors.number
                                                        ? "border border-red-500 focus:border-red-500 focus:ring-0"
                                                        : "border-none focus:border-none focus:ring-0"
                                                }`}
                                                onChange={(e) =>
                                                    setData(
                                                        "number",
                                                        e.target.value
                                                    )
                                                }
                                                disabled={!statusIsApproved()}
                                            />
                                        </div>
                                    </div>

                                    <div className="flex justify-end p-4">
                                        <Link href={route("proposal.review")}>
                                            <button className="px-6 py-2 bg-lf-orange text-white font-bold rounded-full hover:bg-lf-orange transition">
                                                Voltar
                                            </button>
                                        </Link>

                                        <button className="ml-2 px-6 py-2 bg-lf-blue text-white font-bold rounded-full hover:bg-lf-orange transition">
                                            CONFIRMAR
                                        </button>
                                    </div>
                                    {false && (
                                        <>
                                            <div>
                                                <label className="uppercase text-xs font-bold text-lf-blue">
                                                    ENVIAR DOCUMENTOS
                                                </label>
                                                <div className="uppercase bg-gray-100 p-5 rounded-2xl mt-2 text-lf-blue">
                                                    Estás a enviar e-mail para
                                                    <br />
                                                    <b>Cliente@email.com</b> com
                                                    o e-mail
                                                    <br />
                                                    <b>
                                                        Geral@lfimovida.pt
                                                    </b>{" "}
                                                    podes alterar os dados de
                                                    envio{" "}
                                                    <b className="text-lf-orange cursor-pointer">
                                                        AQUI
                                                    </b>
                                                </div>
                                            </div>
                                            <div className="flex items-center space-x-2 text-gray-700">
                                                {/* Ícone de Upload */}
                                                <IoMdDownload
                                                    className="text-blue-500"
                                                    size={20}
                                                />

                                                {/* Texto */}
                                                <span className="text-sm font-medium">
                                                    UPLOAD DE DOCUMENTOS
                                                </span>
                                            </div>
                                            <div className="flex justify-end p-4">
                                                <button
                                                    className="px-6 py-2 bg-lf-blue text-white font-bold rounded-full hover:bg-lf-orange transition"
                                                    disabled
                                                >
                                                    ENVIAR E-MAIL
                                                </button>
                                            </div>
                                        </>
                                    )}
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
