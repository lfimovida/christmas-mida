import React from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router } from "@inertiajs/react";
import { IoMdDownload } from "react-icons/io";
import { Trash2 } from "lucide-react";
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
import CCDocumentDisplay from "@/Components/Proposals/CCDocumentDisplay";
import DeleteConfirmationDialog from "@/Components/DeleteConfirmationDialog";
import { handleToast } from "@/Components/toast";

export default function ReviewFundingProposal({
    auth,
    proposal,
    statuses,
    statusHistory,
    banks = [],
    userRole,
    canEdit = true,
    ccDocuments = [],
}) {
    const [isModalOpen, setIsModalOpen] = useState(false);
    const [isDeleteDialogOpen, setIsDeleteDialogOpen] = useState(false);
    const [isDeleting, setIsDeleting] = useState(false);

    // Determine if editing should be disabled
    const isReadOnly = !canEdit;
    
    // Check if user is CEO - check both userRole prop and auth.user.roles
    // Handle both array of strings and array of objects
    const checkCEO = () => {
        if (userRole === 'CEO') return true;
        if (auth?.user?.roles) {
            if (Array.isArray(auth.user.roles)) {
                return auth.user.roles.some(role => 
                    (typeof role === 'string' && role === 'CEO') || 
                    (typeof role === 'object' && role?.name === 'CEO')
                );
            }
        }
        return false;
    };
    const isCEO = checkCEO();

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
        if (isReadOnly) {
            return;
        }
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
                throw new Error(`Error: ${response.statusText}`);
            }

            const result = await response.json();
            setData("number", result.number);
        } catch (error) {
            console.error('Error generating proposal number:', error);
        }
    };

    const handleDelete = () => {
        setIsDeleting(true);
        router.delete(route('proposal.delete-funding', { id: proposal.id }), {
            preserveScroll: true,
            onSuccess: () => {
                handleToast({
                    message: 'Proposta eliminada com sucesso',
                    type: 'success',
                });
                router.visit(route('proposal.review'));
            },
            onError: (errors) => {
                handleToast({
                    message: errors.message || 'Erro ao eliminar proposta',
                    type: 'error',
                });
                setIsDeleting(false);
            },
            onFinish: () => {
                setIsDeleteDialogOpen(false);
            },
        });
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div className="flex justify-between items-center w-full">
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                        Rever Proposta
                    </h2>
                    {/* Delete Button - CEO Only */}
                    {isCEO && (
                        <button
                            type="button"
                            onClick={() => setIsDeleteDialogOpen(true)}
                            className="flex items-center gap-2 px-4 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-full transition-colors"
                        >
                            <Trash2 size={18} />
                            Eliminar Proposta
                        </button>
                    )}
                </div>
            }
        >
            <Head title="Rever Proposta" />

            <DeleteConfirmationDialog
                isOpen={isDeleteDialogOpen}
                onClose={() => setIsDeleteDialogOpen(false)}
                onConfirm={handleDelete}
                title="Eliminar Proposta de Financiamento"
                itemName={proposal.number || `Proposta #${proposal.id}`}
                itemType="proposta de financiamento"
                loading={isDeleting}
            />

            <div className="pt-6 sm:pt-8 md:pt-12 px-4 sm:px-6 md:px-12 lg:px-20 xl:px-40">
                {/* Mock Mode Banner */}
                {proposal.is_mock && (
                    <div className="mb-6 bg-orange-100 border-2 border-orange-400 rounded-lg p-4">
                        <div className="flex items-center gap-2 mb-2">
                            <span className="text-2xl">⚠️</span>
                            <h3 className="text-lg font-black text-orange-800 uppercase">
                                Modo de Treino - Dados não são reais
                            </h3>
                        </div>
                        <p className="text-sm text-orange-700">
                            Esta proposta foi criada no modo de treino. Todas as ações são simuladas e não afetam dados reais do sistema.
                        </p>
                    </div>
                )}
                
                <div className="flex flex-col lg:flex-row min-h-screen gap-4 lg:gap-8">
                    <StatusHistoryModal
                        statusHistory={statusHistory}
                        isOpen={isModalOpen}
                        onClose={() => setIsModalOpen(false)}
                    />

                    {/* Coluna Esquerda */}
                    <div className="w-full lg:w-1/2 lg:pr-8 rounded-lg space-y-4">
                        <FundingDetailsProposal proposal={proposal} />
                        
                        {/* CC Documents Section */}
                        {ccDocuments && ccDocuments.length > 0 && (
                            <div className="bg-white p-4 sm:p-6 lg:p-8 rounded-3xl">
                                <h2 className="text-xl font-bold text-primary mb-6 uppercase">
                                    Cartões de Cidadão
                                </h2>
                                <div className="space-y-4">
                                    {ccDocuments.map((ccDocGroup, index) => (
                                        <CCDocumentDisplay
                                            key={index}
                                            documents={ccDocGroup.documents}
                                            titularName={ccDocGroup.titular_name}
                                            titularType={ccDocGroup.titular_type}
                                            canDelete={canEdit}
                                            proposalId={proposal.id}
                                        />
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>

                    <div className="w-full lg:w-1/2 p-4 sm:p-6 lg:p-8 rounded-3xl bg-white flex flex-col">
                        <form onSubmit={submit}>
                            <div className="flex flex-col">
                                <button
                                    type="button"
                                    className="cursor-pointer text-accent font-semibold text-xs underline text-end"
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
                                        disabled={isReadOnly}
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
                                        disabled={isReadOnly}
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
                                                className={`mt-2 rounded-lg bg-primary-light text-center w-full  ${
                                                    errors.number
                                                        ? "border border-red-500 focus:border-red-500 focus:ring-0"
                                                        : "border-none focus:border-none focus:ring-0"
                                                }`}
                                                readOnly
                                            />
                                        </div>
                                    </div>
                                </div>
                                {!proposal.number && !isReadOnly && (
                                    <div
                                        className="flex justify-end mt-2"
                                        onClick={getProposalNumber}
                                    >
                                        <PrimaryButton type="button">
                                            Gerar número
                                        </PrimaryButton>
                                    </div>
                                )}

                                <span className="mt-10 underline font-bold text-primary mb-5 uppercase">
                                    Preencher em caso de escriturado
                                </span>

                                <div className="space-y-6">
                                    <DateInput
                                        className="rounded-lg"
                                        title="Data da Escritura"
                                        disabled={isReadOnly || !statusIsApproved()}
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
                                        disabled={isReadOnly || !statusIsApproved()}
                                        optional={!statusIsApproved()}
                                        value={data.deed_amount}
                                    />
                                    <div>
                                        <TitleWithErrorInput
                                            title="Banco"
                                            errorMessage={
                                                errors.bank && "Insira o banco"
                                            }
                                            disabled={isReadOnly || !statusIsApproved()}
                                            optional={!statusIsApproved()}
                                        />

                                        <select
                                            className={`rounded-lg h-full block w-full bg-primary-light text-black disabled:opacity-100 ${
                                                errors.bank
                                                    ? "border border-red-500 focus:border-red-500 focus:ring-0 " // Keep red border on focus
                                                    : "border-none focus:border-none focus:ring-0 "
                                            }`}
                                            disabled={isReadOnly || !statusIsApproved()}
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

                                    <div className="flex flex-col sm:flex-row justify-end gap-2 sm:gap-0 p-4">
                                        <Link href={route("proposal.review")}>
                                            <button className="w-full sm:w-auto px-6 py-2 bg-accent text-white font-bold rounded-full hover:bg-accent transition">
                                                Voltar
                                            </button>
                                        </Link>

                                        {!isReadOnly && (
                                            <button
                                                type="submit"
                                                disabled={processing}
                                                className="w-full sm:w-auto sm:ml-2 px-6 py-2 bg-primary text-white font-bold rounded-full hover:bg-accent transition disabled:opacity-50 disabled:cursor-not-allowed"
                                            >
                                                CONFIRMAR
                                            </button>
                                        )}
                                        {isReadOnly && (
                                            <div className="w-full sm:w-auto sm:ml-2 px-6 py-2 bg-gray-300 text-gray-500 font-bold rounded-full cursor-not-allowed text-center">
                                                Financiamento já criado - Edição bloqueada
                                            </div>
                                        )}
                                    </div>
                                    {false && (
                                        <>
                                            <div>
                                                <label className="uppercase text-xs font-bold text-primary">
                                                    ENVIAR DOCUMENTOS
                                                </label>
                                                <div className="uppercase bg-gray-100 p-5 rounded-2xl mt-2 text-primary">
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
                                                    <b className="text-accent cursor-pointer">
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
                                                    className="px-6 py-2 bg-primary text-white font-bold rounded-full hover:bg-accent transition"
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
