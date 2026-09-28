import PrimaryButton from "../PrimaryButton";
import { router } from "@inertiajs/react";
import Modal from "@/Components/Modal";

// Modal partilhado (LF-100369 B4). Fechar (X, Esc ou clique fora) continua a
// levar à lista de propostas, como antes.
const SuccessPopup = ({ isOpen, onClose }) => {
    const handleClose = () => {
        // Navigate to proposal review page
        // The session is already cleared by the backend
        router.get(route("proposal.review"), {}, {
            preserveState: false,
            preserveScroll: false,
        });
    };

    return (
        <Modal
            show={Boolean(isOpen)}
            onClose={handleClose}
            maxWidth="4xl"
            labelledBy="success-popup-title"
            panelClassName="md:w-1/2"
        >
            <button
                type="button"
                aria-label="Fechar"
                className="absolute top-4 right-4 z-10 rounded-full p-1 text-neutral-600 hover:text-neutral-800 transition-colors motion-reduce:transition-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-800"
                onClick={handleClose}
            >
                &#10005;
            </button>
            <div className="flex flex-col md:flex-row">
                <div className="flex-[1.5] p-8 md:py-12 md:pl-12 flex flex-col justify-center">
                    <p id="success-popup-title" className="uppercase font-black text-5xl text-primary">
                        Proposta emitida
                    </p>
                    <p className="text-neutral-900 text-xl font-medium mt-2">
                        Estás um craque na emissão de propostas<br></br>
                        Continua com o bom trabalho!
                    </p>
                    <p className="text-neutral-900 mt-2">
                        Estás um craque na emissão de propostas<br></br>
                        Continua com o bom trabalho!
                    </p>
                    <div>
                        <PrimaryButton href={route("proposal.review")} className="mt-2">
                            Ver Propostas
                        </PrimaryButton>
                    </div>
                </div>
                <div className="flex-[1.5]">
                    <img
                        src="/img/Festejar.png"
                        alt=""
                        className="w-full h-full object-cover"
                    />
                </div>
            </div>
        </Modal>
    );
};

export default SuccessPopup;
