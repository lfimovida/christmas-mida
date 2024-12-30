import PrimaryButton from "../PrimaryButton";
import { Link } from "@inertiajs/react";

const SuccessPopup = ({ isOpen }) => {
    if (!isOpen) return null;

    return (
        <div className="fixed inset-0 bg-black bg-opacity-50 flex justify-center items-center z-50">
            <div className="bg-white w-1/2 rounded-lg shadow-lg overflow-hidden">
                <div className="flex flex-col md:flex-row">
                    <div className="flex-[1.5] py-12 pl-12 flex flex-col justify-center">
                        <p className="uppercase font-black text-5xl text-lf-blue">
                            Proposta emitida
                        </p>
                        <p className="text-black text-xl font-medium mt-2">
                            Estás um craque na emissão de propostas<br></br>
                            Continua com o bom trabalho!
                        </p>
                        <p className="text-black mt-2">
                            Estás um craque na emissão de propostas<br></br>
                            Continua com o bom trabalho!
                        </p>
                        <div>
                            <Link href={route("dashboard")}>
                                <PrimaryButton className="mt-2">
                                    Dashboard
                                </PrimaryButton>
                            </Link>
                        </div>
                    </div>
                    <div className="flex-[1.5]">
                        <img
                            src="/img/Festejar.png"
                            alt="Example"
                            className="w-full h-full object-cover"
                        />
                    </div>
                </div>
            </div>
        </div>
    );
};

export default SuccessPopup;
