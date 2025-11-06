import React from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head } from "@inertiajs/react";
import { IoMdDownload } from "react-icons/io";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import TextAreaInput from "@/Components/TextAreaInput";
import { useForm, Link } from "@inertiajs/react";
import TitleWithErrorInput from "@/Components/TitleWithErrorInput";
import { useState } from "react";
import StatusHistoryModal from "@/Components/Proposals/Review/Modal/StatusHistoryModal";
import DateInput from "@/Components/DateInput";
import FundingDetailsProposal from "@/Components/Proposals/Review/FundingDetails";
import PrimaryButton from "@/Components/PrimaryButton";
import MonetaryInputWithEuro from "@/Components/MonetaryInputWithEuro";

export default function ReviewFundingProposal({
    auth,
    proposal,
    statuses,
    statusHistory,
    banks,
}) {
    const [isModalOpen, setIsModalOpen] = useState(false);

    const { data, setData, post, processing, errors } = useForm({
        new_status: proposal.status.id,
        number: proposal.number || "",
        notes: "",
        deed_amount: "",
        deed_date: "",
        bank: "",
    });

    const submit = (e) => {
        e.preventDefault();
        post(
            route("proposal.review-funding-specific-post", { id: proposal.id })
        );
    };

    const statusIsApproved = () => {
        const approvedStatus = statuses.find(
            (status) => status.slug === "funding-deeded"
        );

        return approvedStatus.id.toString() === data.new_status;
    };

    const onStatusChanged = (value) => {
        setData("new_status", value);
    };

    const getProposalNumber = async () => {
        try {
            const response = await fetch(route("generate-proposal-number"));
            if (!response.ok) {
                setLoading(false);
                throw new Error(`Error: ${response.statusText}`);
            }

            const result = await response.json();
            setData("number", result.number);
        } catch (error) {}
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
                        <FundingDetailsProposal proposal={proposal} />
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
                                              (statusHistory && statusHistory[0]?.description) ??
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
                                    <div className="w-full">
                                        <TitleWithErrorInput
                                            title={`${
                                                !proposal.number
                                                    ? "Atribuir "
                                                    : ""
                                            }Número do Processo`}
                                            optional={!statusIsApproved()}
                                            errorMessage={
                                                errors.number &&
                                                "Gere o número do processo"
                                            }
                                        />
                                        <div className="flex space-x-2 w-full">
                                            <input
                                                value={data.number}
                                                className={`mt-2 rounded-lg bg-lf-light-gray text-center w-full  ${
                                                    errors.number
                                                        ? "border border-red-500 focus:border-red-500 focus:ring-0"
                                                        : "border-none focus:border-none focus:ring-0"
                                                }`}
                                                readOnly
                                            />
                                        </div>
                                    </div>
                                </div>
                                {!proposal.number && (
                                    <div
                                        className="flex justify-end mt-2"
                                        onClick={getProposalNumber}
                                    >
                                        <PrimaryButton type="button">
                                            Gerar número
                                        </PrimaryButton>
                                    </div>
                                )}

                                <span className="mt-10 underline font-bold text-lf-blue mb-5 uppercase">
                                    Preencher em caso de escriturado
                                </span>

                                <div className="space-y-6">
                                    <DateInput
                                        className="rounded-lg"
                                        title="Data da Escritura"
                                        disabled={!statusIsApproved()}
                                        optional={!statusIsApproved()}
                                        onChange={(e) =>
                                            setData("deed_date", e.target.value)
                                        }
                                        value={data.deed_date}
                                        errorMessage={
                                            errors.deed_date &&
                                            "Insira a data da escritura"
                                        }
                                    />

                                    <MonetaryInputWithEuro
                                        title="Valor escriturado"
                                        className="mt-2 rounded-lg"
                                        onChange={(e) =>
                                            setData(
                                                "deed_amount",
                                                e.target.value
                                            )
                                        }
                                        errorMessage={
                                            errors.deed_amount &&
                                            "Insira o valor escriturado"
                                        }
                                        disabled={!statusIsApproved()}
                                        optional={!statusIsApproved()}
                                        value={data.deed_amount}
                                    />
                                    <div>
                                        <TitleWithErrorInput
                                            title="Banco"
                                            errorMessage={
                                                errors.bank && "Insira o banco"
                                            }
                                            disabled={!statusIsApproved()}
                                            optional={!statusIsApproved()}
                                        />

                                        <select
                                            className={`rounded-lg h-full block w-full bg-lf-light-gray text-black disabled:opacity-100 ${
                                                errors.bank
                                                    ? "border border-red-500 focus:border-red-500 focus:ring-0 " // Keep red border on focus
                                                    : "border-none focus:border-none focus:ring-0 "
                                            }`}
                                            disabled={!statusIsApproved()}
                                            onChange={(e) =>
                                                setData("bank", e.target.value)
                                            }
                                            value={data.bank}
                                        >
                                            <option value=""></option>
                                            {banks.map((banks, i) => (
                                                <option
                                                    key={i}
                                                    value={banks.id}
                                                >
                                                    {banks.name}
                                                </option>
                                            ))}
                                        </select>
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
