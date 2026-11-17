import React from "react";
import { IoClose } from "react-icons/io5";
import { Button } from "@/Components/ui/button";
import { format } from "date-fns";
import { useEffect } from "react";
import Modal from "@/Components/Modal";

const HistoryEntry = ({ title, text }) => {
    return (
        <>
            <span className="text-primary text-lg font-semibold">{title}</span>
            <span className="text-neutral-900">{text}</span>
        </>
    );
};

// LF-1628: a row the platform wrote (the portal robot, scheduled sends) has no
// user; it used to break the whole modal.
export function submittedBy(user) {
    if (!user) return "Plataforma (automático)";
    const role = user.roles?.[0]?.display_name;
    return role ? `${user.name} (${role})` : user.name;
}

const HistoryInfo = ({ history }) => {
    return (
        <div className="p-3 rounded-2xl bg-white flex flex-col space-y-2">
            <HistoryEntry
                title="Estado"
                text={history.status?.name ?? "—"}
            />

            {/* LF-1628: 24-hour clock (`hh` read 14:03 as 02:03). */}
            <HistoryEntry
                title="Data"
                text={format(
                    new Date(history.created_at),
                    "dd/MM/yyyy HH:mm:ss"
                )}
            />

            <HistoryEntry
                title="Notas"
                text={history.description ?? "Sem comentários"}
            />
            <HistoryEntry title="Submetida por" text={submittedBy(history.user)} />
        </div>
    );
};

// Modal partilhado (LF-100369 B4): role=dialog com nome, Esc, foco preso e
// devolvido a quem abriu, scroll da página bloqueado pelo Headless UI. O
// painel continua escuro, como o ecrã inteiro de antes, para os campos só de
// leitura (texto herdado) não mudarem.
export default function StatusHistoryModal({ isOpen, onClose, statusHistory }) {
    // Como antes: ao abrir e ao fechar, a página volta ao topo.
    useEffect(() => () => {
        window.scrollTo({ top: 0, behavior: "smooth" });
    }, [isOpen]);

    return (
        <Modal
            show={Boolean(isOpen)}
            onClose={onClose}
            maxWidth="7xl"
            labelledBy="status-history-modal-title"
            panelClassName="mb-0 max-h-[calc(100dvh-3rem)] overflow-y-auto bg-primary text-white"
        >
            <StatusHistoryModalContent {...{ isOpen, onClose, statusHistory }} />
        </Modal>
    );
}

function StatusHistoryModalContent({ isOpen, onClose, statusHistory }) {
    return (
        <>
                    <div className="pt-12 px-10 scroll-m-4">
                        <h2 id="status-history-modal-title" className="sr-only">Histórico de estados</h2>
                        <div className="flex justify-end">
                            <button
                                type="button"
                                onClick={onClose}
                                className="flex items-center space-x-2 rounded-full px-2 py-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                            >
                                <IoClose size={20} aria-hidden="true" />
                                <span className="text-sm font-medium">
                                    Fechar
                                </span>
                            </button>
                        </div>

                        <div className="flex flex-col space-y-3 mt-10 p-8">
                        {statusHistory.map((item, index) => (
                            <HistoryInfo key={index} history={item} />
                        ))}
                        </div>

                        <div className="flex justify-center p-4 pb-14">
                            <Button variant="dark" size="lg" className="uppercase"
                                type="button"
                                onClick={onClose}
                            >
                                Voltar
                            </Button>
                        </div>
                    </div>
        </>
    );
}
