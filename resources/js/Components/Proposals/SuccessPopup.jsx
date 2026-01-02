import PrimaryButton from "../PrimaryButton";
import { Link, router } from "@inertiajs/react";

const SuccessPopup = ({ isOpen, onClose }) => {
    if (!isOpen) return null;

    const handleClose = () => {
        // Navigate to proposal review page
        // The session is already cleared by the backend
        router.get(route("proposal.review"), {}, {
            preserveState: false,
            preserveScroll: false,
        });
    };

    return (
        <div
            className="fixed inset-0 bg-black bg-opacity-50 flex justify-center items-center z-50"
            onClick={handleClose}
        >
            <div
                className="bg-white w-1/2 rounded-lg shadow-lg overflow-hidden relative"
                onClick={(e) => e.stopPropagation()}
            >
                <button
                    type="button"
                    aria-label="Fechar"
                    className="absolute top-4 right-4 text-gray-500 hover:text-gray-700 transition"
                    onClick={handleClose}
                >
                    &#10005;
                </button>
                <div className="flex flex-col md:flex-row">
                    <div className="flex-[1.5] py-12 pl-12 flex flex-col justify-center">
                        <p className="uppercase font-black text-5xl text-primary">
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
                            <Link href={route("proposal.review")}>
                                <PrimaryButton className="mt-2">
                                    Ver Propostas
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
