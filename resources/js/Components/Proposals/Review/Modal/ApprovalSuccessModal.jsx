import React from "react";
import { IoClose, IoCheckmarkCircle } from "react-icons/io5";
import { Link } from "@inertiajs/react";
import useEscapeKey from "@/Components/useEscapeKey";

export default function ApprovalSuccessModal({
    isOpen,
    onClose,
    proposal,
    policy
}) {
    useEscapeKey(onClose);

    React.useEffect(() => {
        if (isOpen) {
            document.body.style.overflow = "hidden";
        } else {
            document.body.style.overflow = "";
        }

        return () => {
            document.body.style.overflow = "";
        };
    }, [isOpen]);

    if (!isOpen || !proposal) return null;

    return (
        <>
            {/* Modal Backdrop */}
            <div className="fixed inset-0 bg-black bg-opacity-50 flex justify-center items-center z-50">
                {/* Modal Content */}
                <div className="bg-white rounded-2xl p-8 max-w-md w-full mx-4 shadow-2xl">
                    {/* Close Button */}
                    <div className="flex justify-end mb-4">
                        <button
                            onClick={onClose}
                            className="text-neutral-600 hover:text-gray-600 transition-colors"
                        >
                            <IoClose size={24} />
                        </button>
                    </div>

                    {/* Success Icon */}
                    <div className="flex justify-center mb-6">
                        <div className="bg-green-100 rounded-full p-4">
                            <IoCheckmarkCircle className="w-16 h-16 text-green-600" />
                        </div>
                    </div>

                    {/* Success Message */}
                    <div className="text-center mb-8">
                        <h2 className="text-2xl font-bold text-gray-800 mb-2">
                            Proposta Aprovada!
                        </h2>
                        <p className="text-gray-600">
                            A proposta foi aprovada com sucesso.
                            {policy && (
                                <span className="block mt-2 font-medium">
                                    Apólice: {policy.number}
                                </span>
                            )}
                        </p>
                    </div>

                    {/* Action Buttons */}
                    <div className="flex flex-col gap-3">
                        <Link
                            href={route("proposal.review")}
                            className="w-full bg-accent text-black font-bold py-3 px-6 rounded-lg hover:bg-accent/90 transition-colors text-center"
                        >
                            Voltar para Propostas
                        </Link>

                        {policy && (
                            <Link
                                href={route("policies", { id: policy.id })}
                                className="w-full bg-primary text-white font-bold py-3 px-6 rounded-lg hover:bg-primary/90 transition-colors text-center"
                            >
                                Ver Apólice
                            </Link>
                        )}
                    </div>
                </div>
            </div>
        </>
    );
}
