import React from "react";
import { IoClose, IoCheckmarkCircle } from "react-icons/io5";
import { Link } from "@inertiajs/react";
import Modal from "@/Components/Modal";
import { Button } from "@/Components/ui/button";

// Modal partilhado (LF-100369 B4): role=dialog, Esc, foco preso e devolvido,
// scroll da página bloqueado pelo próprio Headless UI.
export default function ApprovalSuccessModal({
    isOpen,
    onClose,
    proposal,
    policy
}) {
    return (
        <Modal
            show={Boolean(isOpen && proposal)}
            onClose={onClose}
            maxWidth="md"
            labelledBy="approval-success-title"
            panelClassName="mx-4 p-8"
        >
            {/* Close Button */}
            <div className="flex justify-end mb-4">
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    onClick={onClose}
                    aria-label="Fechar"
                    className="text-neutral-600"
                >
                    <IoClose size={24} />
                </Button>
            </div>

            {/* Success Icon */}
            <div className="flex justify-center mb-6">
                <div className="bg-success-light rounded-full p-4">
                    <IoCheckmarkCircle className="w-16 h-16 text-success" aria-hidden="true" />
                </div>
            </div>

            {/* Success Message */}
            <div className="text-center mb-8">
                <h2 id="approval-success-title" className="text-2xl font-bold text-neutral-800 mb-2">
                    Proposta Aprovada!
                </h2>
                <p className="text-neutral-600">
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
                <Button asChild variant="primary" size="lg" className="w-full">
                    <Link href={route("proposal.review")}>
                        Voltar para Propostas
                    </Link>
                </Button>

                {policy && (
                    <Button asChild variant="secondary" size="lg" className="w-full">
                        <Link href={route("policies", { id: policy.id })}>
                            Ver Apólice
                        </Link>
                    </Button>
                )}
            </div>
        </Modal>
    );
}
