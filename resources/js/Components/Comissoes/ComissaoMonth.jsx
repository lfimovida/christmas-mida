import PrimaryButton from "../PrimaryButton";
import TextInput from "./TextInput";
import { FaAngleDoubleRight, FaCaretDown } from "react-icons/fa";
import { TbPdf } from "react-icons/tb";
import { useForm } from "@inertiajs/react";
import { MdOutlineFileDownload } from "react-icons/md";

export default function ComissaoMonth() {
    const { get } = useForm();

    const lastPayments = () => {
        return get("/comissoes/last");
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
            <div className="flex flex-col">
                <div className="grid grid-cols-2">
                    <div className="bg-white p-4 rounded-3xl">
                        <p className="text-lf-orange font-bold text-center">
                            <b>RECIBO</b>
                        </p>
                        <br />
                        <div className="p-4 h-96 bg-gray-100 rounded-xl flex justify-center items-center">
                            <TbPdf className="scale-150" />
                        </div>
                        <br />
                        <p className="text-lf-orange text-center">
                            <span className="relative">
                                <MdOutlineFileDownload className="absolute right-10 bottom-1" />
                                <b>FAZ</b>
                            </span>{" "}
                            <b>DOWNLOAD AQUI</b>
                        </p>
                    </div>
                    <div className="pl-10">
                        <div className="bg-lf-blue rounded-3xl p-8">
                            <p className="text-lf-orange font-bold text-2xl uppercase">
                                Detalhes de pagamento
                            </p>
                            <br />
                            <TextInput
                                name="policyHolderNIF"
                                title="NOME COMPLETO"
                                className={`bg-lf-ligth-blue text-lf-blue p-4 max-w-md`}
                                titleColor={"text-white"}
                            ></TextInput>
                            <br />
                            <TextInput
                                name="policyHolderNIF"
                                title="IBAN"
                                className={`bg-lf-ligth-blue text-lf-blue p-4 max-w-md`}
                                titleColor={"text-white"}
                            ></TextInput>
                            <br />
                            <TextInput
                                name="policyHolderNIF"
                                title="CARGO"
                                className={`bg-lf-ligth-blue text-lf-blue p-4 max-w-md`}
                                titleColor={"text-white"}
                            ></TextInput>
                            <br />
                            <PrimaryButton className="mt-5 ml-2 bg-lf-orange rounded-lg">
                                CONFIRMAR RECEBIMENTO
                            </PrimaryButton>
                        </div>
                    </div>
                </div>
            </div>
        </>
    );
}
