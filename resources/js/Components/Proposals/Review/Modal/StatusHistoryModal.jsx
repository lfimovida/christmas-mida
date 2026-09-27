import React from "react";
import { IoClose } from "react-icons/io5";
import { format } from "date-fns";
import { useEffect } from "react";
import useEscapeKey from "@/Components/useEscapeKey";

const HistoryEntry = ({ title, text }) => {
    return (
        <>
            <span className="text-primary text-lg font-semibold">{title}</span>
            <span className="text-black">{text}</span>
        </>
    );
};

const HistoryInfo = ({ history }) => {
    return (
        <div className="p-3 rounded-xl bg-white flex flex-col space-y-2">
            <HistoryEntry
                title="Estado"
                text={history.status?.name ?? "—"}
            />

            <HistoryEntry
                title="Data"
                text={format(
                    new Date(history.created_at),
                    "dd/MM/yyyy hh:mm:ss"
                )}
            />

            <HistoryEntry
                title="Notas"
                text={history.description ?? "Sem comentários"}
            />
            <HistoryEntry title="Submetida por" text={`${history.user.name} (${history.user.roles.length > 0 && history.user.roles[0].display_name})`} />
        </div>
    );
};

export default function StatusHistoryModal({ isOpen, onClose, statusHistory }) {

    useEscapeKey(onClose);

    useEffect(() => {
        if (isOpen) {
            document.body.style.overflow = "hidden";
        } else {
            document.body.style.overflow = "";
        }

        return () => {
            document.body.style.overflow = "";
            window.scrollTo({ top: 0, behavior: "smooth" });

        };
    }, [isOpen]);

    if (!isOpen) return null;

    return (
        <>
            {/* Modal */}
            {isOpen && (
                <div className="fixed inset-0 text-white bg-primary overflow-auto z-50">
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

                        <div className="flex flex-col space-y-3 mt-10 p-8">
                        {statusHistory.map((item, index) => (
                            <HistoryInfo key={index} history={item} />
                        ))}
                        </div>

                        <div className="flex justify-center p-4 pb-14">
                            <button
                                onClick={onClose}
                                className="px-6 uppercase py-2 bg-accent text-accent-foreground font-bold rounded-full hover:bg-accent-hover transition"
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
