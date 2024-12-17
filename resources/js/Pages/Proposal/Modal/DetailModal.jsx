import React, { useState } from "react";
import CheckBox from "@/Components/Proposals/Checkbox";
import { IoClose } from "react-icons/io5";

export default function DetailModal({ isOpen, onClose, goToReview }) {

    if (!isOpen) return null;

    return (
        <>
            {/* Modal */}
            {isOpen && (
                <div className="fixed inset-0 flex justify-center text-white bg-lf-blue overflow-auto">
                    <div className="pt-12 px-10 scroll-m-4">
                        <div className="flex justify-end">
                            <div onClick={onClose} className="flex cursor-pointer items-center space-x-2 ">
                                <IoClose size={20} />
                                <span className="text-sm font-medium">Fechar</span>
                            </div>
                        </div>

                        <div className="flex flex-row">
                            <div className="w-1/2 p-8 rounded-lg">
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
                            </div>
                            <div className="w-1/2 p-8 rounded-lg">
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
                            </div>
                        </div>
                        <div class="flex justify-center p-4 pb-14">
                            <button
                                onClick={goToReview}
                                className="px-6 uppercase py-2 bg-lf-orange text-white font-bold rounded-full hover:bg-lf-orange-light transition"
                            >
                                Voltar
                            </button>
                            <button
                                onClick={onClose}
                                className="px-6 uppercase py-2 bg-white text-lf-blue ml-4 font-bold rounded-full hover:bg-gray-200 transition"
                            >
                                Seguinte
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </>
    );
}
