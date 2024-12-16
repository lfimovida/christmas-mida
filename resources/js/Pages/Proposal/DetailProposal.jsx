import React, { useEffect, useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, useForm } from "@inertiajs/react";
import { IoMdDownload } from "react-icons/io";
import CheckBox from "@/Components/Proposals/Checkbox";
import DetailModal from "./Modal/DetailModal";

export default function DetailProposal({ auth, proposal_id }) {

    const { data, setData, post, get, processing, errors } = useForm();

    const [isModalOpen, setIsModalOpen] = useState(false);

    const openModal = () => setIsModalOpen(true);
    const closeModal = () => setIsModalOpen(false);

    const goToReview = () => {
        get(route('proposal.review'))
    }

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Detail Proposal
                </h2>
            }
        >
            <Head title="Revisar Proposta" />

            <div className="pt-12 px-40">

                <div className="flex flex-row min-h-screen">
                    {/* Coluna Esquerda */}
                    <div className="w-1/2 p-8 rounded-lg">
                        <p className="uppercase text-sm text-lf-orange">
                            Detalhes da Proposta
                        </p>
                        <p className="uppercase font-black text-lg text-lf-orange">
                            Nº {proposal_id}
                        </p>
                        <h2 className="uppercase mb-6 mt-6 font-black text-5xl text-lf-blue">
                            Revisão da Proposta
                        </h2>
                        <div className="bg-lf-blue text-white p-8 rounded-3xl">
                            <div className="space-y-6">
                                <div>
                                    <label className="text-xs font-bold">
                                        NOME OU NÚMERO DE AGENTE (C/ML)
                                    </label>
                                    <input
                                        type="text"
                                        value="NOME APELIDO"
                                        disabled
                                        className="mt-2 w-full rounded-lg bg-lf-light-blue text-lf-orange p-3"
                                    />
                                </div>
                                <div>
                                    <label className="text-xs font-bold">
                                        NOME DO DIRETOR DE EQUIPA
                                    </label>
                                    <input
                                        type="text"
                                        value="JOAQUIM BERNARDO FELICIANO"
                                        disabled
                                        className="mt-2 w-full rounded-lg bg-lf-light-blue text-lf-orange p-3"
                                    />
                                </div>
                                <div>
                                    <label className="text-xs font-bold">
                                        NOME DO DIRETOR DE DISTRITO JÚNIOR
                                    </label>
                                    <input
                                        type="text"
                                        value="SEM DDJ"
                                        disabled
                                        className="mt-2 w-full rounded-lg bg-lf-light-blue text-lf-orange p-3"
                                    />
                                </div>
                                <div>
                                    <h2 className="text-sm font-semibold mb-2">SETOR DE NEGÓCIO</h2>
                                    <div className="space-y-2">
                                        <CheckBox label="SEGUROS" checked={true} />
                                        <CheckBox label="FINANCIAMENTOS" />
                                        <CheckBox label="IMOBILIÁRIA" />
                                    </div>
                                </div>
                                <div>
                                    <h2 className="text-sm font-semibold mb-2">TIPO DE SEGURO</h2>
                                    <div className="space-y-2">
                                        <CheckBox label="SEGURO VIDA HABITAÇÃO" />
                                        <CheckBox label="SEGURO DE SAÚDE HOSPITALIZAÇÃO" checked={true} />
                                        <CheckBox label="SEGURO VIDA PLENO" />
                                    </div>
                                </div>
                                <div>
                                    <h2 className="text-sm font-semibold mb-2">
                                        O TOMADOR É A PRIMEIRA PESSOA SEGURA
                                    </h2>
                                    <div className="space-y-2">
                                        <CheckBox label="SIM" checked={true} />
                                        <CheckBox label="NÃO" />
                                    </div>
                                </div>
                                <div>
                                    <label className="text-xs font-bold">
                                        NOME COMPLETO DO TOMADOR
                                    </label>
                                    <input
                                        type="text"
                                        value="NOME DO TOMADOR"
                                        disabled
                                        className="mt-2 w-full rounded-lg bg-lf-light-blue text-lf-orange p-3"
                                    />
                                </div>
                            </div>
                            <div class="flex justify-center p-4">
                                <button
                                    onClick={openModal}
                                    className="px-6 py-2 bg-lf-blue text-white font-bold rounded-full hover:bg-lf-orange transition"
                                >
                                    Ver mais
                                </button>
                            </div>
                        </div>
                    </div>
                    <div className="w-1/2 p-8 rounded-3xl bg-white">
                        <div className="space-y-6">
                            <div>
                                <h2 className="text-sm font-semibold mb-2 text-lf-blue">ATRIBUIR ESTADO <span class="text-red-400">*</span></h2>
                                <div className="space-y-2">
                                    <CheckBox styled="gray" label="PENDENTE POR FALTA DE DADOS" checked={true} onclick={() => setOptions(1)} />
                                    <CheckBox styled="gray" label="PENDENTE DE ACEITAÇÃO" />
                                    <CheckBox styled="gray" label="PENDENTE POR UM MOTIVO NÃO DESCRITO" />
                                    <div class="uppercase bg-gray-100 p-5 rounded-2xl mt-2 text-lf-blue">
                                        SE TEM NOTAS ASOBRE A PENDÊNCIA DEVES COLOCÁ-LAS AQUI./nQUAL É O MOTIVO DE QUEM VEM A PENDÊNCIA SÃO ALGUNS EXEMPLOS
                                    </div>
                                    <CheckBox styled="gray" label="ATIVA" />
                                    <CheckBox styled="gray" label="RECUSADA" checked={true} />
                                </div>
                            </div>
                            <div>
                                <label className="uppercase text-xs font-bold text-lf-blue">
                                    Notas
                                </label>
                                <input
                                    type="text"
                                    value="SE TENS ALGO A ACRESCENTAR, FÁ-LO AQUI..."
                                    disabled
                                    className="mt-2 w-full rounded-lg bg-gray-100 text-lf-blue p-3"
                                />
                            </div>
                            <div>
                                <label className="uppercase text-xs font-bold text-lf-blue">
                                    Atribuir API Base <span class="text-red-400">*</span>
                                </label>
                                <input
                                    type="text"
                                    value="SE TENS ALGO A ACRESCENTAR, FÁ-LO AQUI..."
                                    disabled
                                    className="mt-2 w-full rounded-lg bg-gray-100 text-lf-blue p-3"
                                />
                            </div>
                            <div>
                                <label className="uppercase text-xs font-bold text-lf-blue">
                                    Atribuir API Complementar <span class="text-red-400">*</span>
                                </label>
                                <input
                                    type="text"
                                    value="API ATRIBUIDO PELA REAL VIDA SEGUROS..."
                                    disabled
                                    className="mt-2 w-full rounded-lg bg-gray-100 text-lf-blue p-3"
                                />
                            </div>
                            <div>
                                <label className="uppercase text-xs font-bold text-lf-blue">
                                    Atribuir Número de Apólice <span class="text-red-400">*</span>
                                </label>
                                <input
                                    type="text"
                                    value="NÚMERO DE APÓLICE ATRIBUÍDO PELA REAL..."
                                    disabled
                                    className="mt-2 w-full rounded-lg bg-gray-100 text-lf-blue p-3"
                                />
                            </div>
                            <div class="flex justify-end p-4">
                                <button className="px-6 py-2 bg-lf-blue text-white font-bold rounded-full hover:bg-lf-orange transition">
                                    CONFIRMAR
                                </button>
                            </div>
                            <div>
                                <label className="uppercase text-xs font-bold text-lf-blue">
                                    ENVIAR DOCUMENTOS
                                </label>
                                <div class="uppercase bg-gray-100 p-5 rounded-2xl mt-2 text-lf-blue">
                                    Estás a enviar e-mail para<br />
                                    <b>Cliente@email.com</b> com o e-mail<br />
                                    <b>Geral@lfimovida.pt</b> podes alterar os dados de envio <b class="text-lf-orange cursor-pointer">AQUI</b>
                                </div>
                            </div>
                            <div className="flex items-center space-x-2 text-gray-700">
                                {/* Ícone de Upload */}
                                <IoMdDownload className="text-blue-500" size={20} />

                                {/* Texto */}
                                <span className="text-sm font-medium">UPLOAD DE DOCUMENTOS</span>
                            </div>
                            <div class="flex justify-end p-4">
                                <button className="px-6 py-2 bg-lf-blue text-white font-bold rounded-full hover:bg-lf-orange transition">
                                    ENVIAR E-MAIL
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <DetailModal isOpen={isModalOpen} onClose={closeModal} goToReview={goToReview}></DetailModal>

            {/* {isOpen && (
                
            )} */}

        </AuthenticatedLayout>
    );
}
