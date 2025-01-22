import React from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head } from "@inertiajs/react";
import { IoMdDownload } from "react-icons/io";
import CheckBox from "@/Components/Proposals/Checkbox";
import DetailsProposal from "@/Components/Proposals/Review/Details";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import TextInput from "@/Components/TextInput";


const InputReader = () => {
    return {

    }
}

export default function ReviewProposal({ auth, proposal_id, statuses }) {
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
                <div className="flex flex-row min-h-screen">
                    {/* Coluna Esquerda */}
                    <div className="w-1/2 pr-8 rounded-lg">
                        <DetailsProposal proposal_id={proposal_id} />
                    </div>

                    <div className="w-1/2 p-8 rounded-3xl bg-white">
                        <div className="space-y-6">

                            <SingleSelectionInput
                                title="Atribuir estado"
                                options={statuses}
                                onChange={() => console.log("HERE")}
                                eloquent
                                />

                            <div>
                                <label className="uppercase text-xs font-bold text-lf-blue">
                                    Notas
                                </label>
                                <input
                                    type="textarea"
                                    value="SE TENS ALGO A ACRESCENTAR, FÁ-LO AQUI..."
                                    className="mt-2 w-full rounded-lg bg-gray-100 text-lf-blue p-3"
                                />
                            </div>


                            <div>
                            <TextInput
                            title="Atribuir API Base" optional />
                            </div>
                            <div>
                                <label className="uppercase text-xs font-bold text-lf-blue">
                                    Atribuir API Complementar{" "}
                                    <span className="text-red-400">*</span>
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
                                    Atribuir Número de Apólice{" "}
                                    <span className="text-red-400">*</span>
                                </label>
                                <input
                                    type="text"
                                    value="NÚMERO DE APÓLICE ATRIBUÍDO PELA REAL..."
                                    disabled
                                    className="mt-2 w-full rounded-lg bg-gray-100 text-lf-blue p-3"
                                />
                            </div>
                            <div className="flex justify-end p-4">
                                <button className="px-6 py-2 bg-lf-blue text-white font-bold rounded-full hover:bg-lf-orange transition">
                                    CONFIRMAR
                                </button>
                            </div>
                            <div>
                                <label className="uppercase text-xs font-bold text-lf-blue">
                                    ENVIAR DOCUMENTOS
                                </label>
                                <div className="uppercase bg-gray-100 p-5 rounded-2xl mt-2 text-lf-blue">
                                    Estás a enviar e-mail para
                                    <br />
                                    <b>Cliente@email.com</b> com o e-mail
                                    <br />
                                    <b>Geral@lfimovida.pt</b> podes alterar os
                                    dados de envio{" "}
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
                                <button className="px-6 py-2 bg-lf-blue text-white font-bold rounded-full hover:bg-lf-orange transition">
                                    ENVIAR E-MAIL
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
