import { FaDownload } from "react-icons/fa6";
import { FaAngleDoubleRight, FaCaretDown, FaFileAlt } from "react-icons/fa";
import { TbPdf } from "react-icons/tb";
import { useForm } from "@inertiajs/react";
import { MdOutlineFileDownload } from "react-icons/md";
import WeekSelect from "./WeekSelect";

export default function ComissaoLast() {
    const { get } = useForm();

    const prevPage = () => {
        return get("/comissoes");
    };

    return (
        <>
            <p className="text-lf-orange">FAZER DOWNLOAD DE RECIBO DE</p>
            <div
                onClick={() => lastPayments()}
                className="float-end text-lf-blue cursor-pointer"
            >
                <b>ÚLTIMOS LEVANTAMENTOS EFETUADOS</b>
                <FaAngleDoubleRight className="text-lf-blue mt-1 ml-2 float-right" />
            </div>
            <p className="text-lf-blue font-bold text-4xl cursor-pointer flex">
                <b>JANEIRO - SEMANA 1</b>{" "}
                <FaCaretDown className="text-lf-orange text-2xl mt-2 ml-2" />
            </p>
            <br />
            <div className="grid grid-cols-2">
                <div className="bg-lf-blue rounded-2xl p-8">
                    <p className="text-white font-bold uppercase">
                        Levantamentos por efetuar
                    </p>
                    <br />
                    <div className="flex justify-between">
                        <div className="p-4 bg-lf-light-blue bg-opacity-40 rounded-xl flex">
                            <div>
                                <FaFileAlt className="text-lf-orange text-4xl mt-1 mr-2" />
                            </div>
                            <div className="text-white pr-4">
                                <b>Ficha de Pagam...</b>
                                <br />
                                <small className="opacity-70">Pdf</small>
                            </div>
                            <div className="text-white">
                                <b>Data de Emissão</b>
                                <br />
                                <small className="opacity-70">02/05/2025</small>
                            </div>
                        </div>
                        <div>
                            <MdOutlineFileDownload className="text-lf-orange text-4xl float-right mt-4 mr-2" />
                        </div>
                    </div>
                </div>
                <div className="pl-10">
                    <div className="bg-white p-8 rounded-3xl relative">
                        <div className="absolute right-4 top-6">
                            <WeekSelect className={"bg-lf-blue"} />
                        </div>
                        <p className="text-neutral-800 font-bold uppercase">
                            Levantamentos por efetuar
                        </p>
                        <br />
                        <div className="flex mb-4 justify-between">
                            <div className="p-4 bg-lf-light-blue bg-opacity-40 rounded-xl flex">
                                <div>
                                    <FaFileAlt className="text-lf-orange text-4xl mt-1 mr-2" />
                                </div>
                                <div className="text-lf-blue pr-2">
                                    <b>Ficha de Pagam...</b>
                                    <br />
                                    <small className="opacity-70">Pdf</small>
                                </div>
                                <div className="text-lf-blue">
                                    <b>Data de Emissão</b>
                                    <br />
                                    <small className="opacity-70">
                                        02/04/2025
                                    </small>
                                </div>
                            </div>
                            <div>
                                <MdOutlineFileDownload className="text-lf-orange text-4xl float-right mt-4 mr-2" />
                            </div>
                        </div>
                        <div className="flex mb-4 justify-between">
                            <div className="p-4 bg-lf-light-blue bg-opacity-40 rounded-xl flex">
                                <div>
                                    <FaFileAlt className="text-lf-orange text-4xl mt-1 mr-2" />
                                </div>
                                <div className="text-lf-blue pr-2">
                                    <b>Ficha de Pagam...</b>
                                    <br />
                                    <small className="opacity-70">Pdf</small>
                                </div>
                                <div className="text-lf-blue">
                                    <b>Data de Emissão</b>
                                    <br />
                                    <small className="opacity-70">
                                        02/03/2025
                                    </small>
                                </div>
                            </div>
                            <div>
                                <MdOutlineFileDownload className="text-lf-orange text-4xl float-right mt-4 mr-2" />
                            </div>
                        </div>
                        <div className="flex mb-4 justify-between">
                            <div className="p-4 bg-lf-light-blue bg-opacity-40 rounded-xl flex">
                                <div>
                                    <FaFileAlt className="text-lf-orange text-4xl mt-1 mr-2" />
                                </div>
                                <div className="text-lf-blue pr-2">
                                    <b>Ficha de Pagam...</b>
                                    <br />
                                    <small className="opacity-70">Pdf</small>
                                </div>
                                <div className="text-lf-blue">
                                    <b>Data de Emissão</b>
                                    <br />
                                    <small className="opacity-70">
                                        02/02/2025
                                    </small>
                                </div>
                            </div>
                            <div>
                                <MdOutlineFileDownload className="text-lf-orange text-4xl float-right mt-4 mr-2" />
                            </div>
                        </div>
                        <div className="flex mb-4 justify-between">
                            <div className="p-4 bg-lf-light-blue bg-opacity-40 rounded-xl flex">
                                <div>
                                    <FaFileAlt className="text-lf-orange text-4xl mt-1 mr-2" />
                                </div>
                                <div className="text-lf-blue pr-2">
                                    <b>Ficha de Pagam...</b>
                                    <br />
                                    <small className="opacity-70">Pdf</small>
                                </div>
                                <div className="text-lf-blue">
                                    <b>Data de Emissão</b>
                                    <br />
                                    <small className="opacity-70">
                                        02/01/2025
                                    </small>
                                </div>
                            </div>
                            <div>
                                <MdOutlineFileDownload className="text-lf-orange text-4xl float-right mt-4 mr-2" />
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <p onClick={() => prevPage()} className="text-right pt-8 pb-8 text-lf-orange uppercase font-bold cursor-pointer">
                Voltar ao Anterior
            </p>
        </>
    );
}
