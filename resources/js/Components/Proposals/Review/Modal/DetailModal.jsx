import React from "react";
import { IoClose } from "react-icons/io5";
import InputReadOnly from "../InputReadOnly";
import OptionsReadOnly from "../OptionsReadOnly";

export default function DetailModal({ isOpen, onClose }) {
    if (!isOpen) return null;

    return (
        <>
            {/* Modal */}
            {isOpen && (
                <div className="fixed inset-0 flex justify-center text-white bg-lf-blue overflow-auto">
                    <div className="pt-12 px-10 scroll-m-4">
                        <div className="flex justify-end">
                            <div
                                onClick={onClose}
                                className="flex cursor-pointer items-center space-x-2 "
                            >
                                <IoClose size={20} />
                                <span className="text-sm font-medium">
                                    Fechar
                                </span>
                            </div>
                        </div>

                        <div className="flex flex-row">
                            <div className="w-1/2 p-8 rounded-lg">
                                <div className="space-y-6">
                                    <InputReadOnly
                                        title="NOME OU NÚMERO DE AGENTE (C/ML)"
                                        value="NOME APELIDO"
                                    />

                                    <InputReadOnly
                                        title="NOME DO DIRETOR DE EQUIPA"
                                        value="JOAQUIM BERNARDO FELICIANO"
                                    />

                                    <InputReadOnly
                                        title="NOME DO DIRETOR DE DISTRITO JÚNIOR"
                                        value="SEM DDJ"
                                    />

                                    <OptionsReadOnly
                                        title="SETOR DE NEGÓCIO"
                                        options={["SEGUROS", "FINANCIAMENTOS"]}
                                        value="SEGUROS"
                                    />
                                    <OptionsReadOnly
                                        title="TIPO DE SEGURO"
                                        options={[
                                            "SEGURO VIDA HABITAÇÃO",
                                            "SEGURO DE SAÚDE HOSPITALIZAÇÃO",
                                            "SEGURO VIDA PLENO",
                                        ]}
                                        value="SEGURO DE SAÚDE HOSPITALIZAÇÃO"
                                    />

                                    <OptionsReadOnly
                                        title="O TOMADOR É A PRIMEIRA PESSOA SEGURA"
                                        options={["SIM", "NÃO"]}
                                        value="SIM"
                                    />

                                    <InputReadOnly
                                        title="NOME COMPLETO DO TOMADOR"
                                        value="NOME DO TOMADOR"
                                    />
                                </div>
                            </div>
                            <div className="w-1/2 p-8 rounded-lg">
                                <div className="space-y-6">
                                    <InputReadOnly
                                        title="NOME OU NÚMERO DE AGENTE (C/ML)"
                                        value="NOME APELIDO"
                                    />

                                    <InputReadOnly
                                        title="NOME DO DIRETOR DE EQUIPA"
                                        value="JOAQUIM BERNARDO FELICIANO"
                                    />

                                    <InputReadOnly
                                        title="NOME DO DIRETOR DE DISTRITO JÚNIOR"
                                        value="SEM DDJ"
                                    />

                                    <OptionsReadOnly
                                        title="SETOR DE NEGÓCIO"
                                        options={["SEGUROS", "FINANCIAMENTOS"]}
                                        value="SEGUROS"
                                    />
                                    <OptionsReadOnly
                                        title="TIPO DE SEGURO"
                                        options={[
                                            "SEGURO VIDA HABITAÇÃO",
                                            "SEGURO DE SAÚDE HOSPITALIZAÇÃO",
                                            "SEGURO VIDA PLENO",
                                        ]}
                                        value="SEGURO DE SAÚDE HOSPITALIZAÇÃO"
                                    />

                                    <OptionsReadOnly
                                        title="O TOMADOR É A PRIMEIRA PESSOA SEGURA"
                                        options={["SIM", "NÃO"]}
                                        value="SIM"
                                    />

                                    <InputReadOnly
                                        title="NOME COMPLETO DO TOMADOR"
                                        value="NOME DO TOMADOR"
                                    />
                                </div>
                            </div>
                        </div>
                        <div className="flex justify-center p-4 pb-14">
                            <button
                                onClick={onClose}
                                className="px-6 uppercase py-2 bg-lf-orange text-white font-bold rounded-full hover:bg-lf-orange-light transition"
                            >
                                Voltar
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </>
    );
}
