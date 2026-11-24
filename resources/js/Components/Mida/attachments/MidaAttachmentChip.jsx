import { useState } from "react";
import { FaFilePdf, FaFileImage, FaTimes, FaIdCard } from "react-icons/fa";
import { apiUrl } from "@/Utils/apiUrl";
import { formatSize } from "./limits.js";
import MidaCitizenCardPicker from "./MidaCitizenCardPicker.jsx";

/** O URL de descarga (só o dono; o servidor responde 404 a qualquer outra pessoa). */
export const attachmentUrl = (id) => apiUrl(`/web-api/mida/attachments/${id}/ficheiro`);

/**
 * LF-1661 fatia B — um ficheiro no chat: à espera da mensagem (com «Remover»)
 * ou já enviado (o nome descarrega-o). Um CC por ligar abre o seletor de
 * processo/titular; ligado, fica um ficheiro como os outros.
 */
export default function MidaAttachmentChip({ item, onRemove, onUnlocked }) {
    const [pickerOpen, setPickerOpen] = useState(false);
    const Icon = item.mime === "application/pdf" ? FaFilePdf : FaFileImage;
    const ready = item.status === undefined || item.status === "ready";
    const ccLocked = ready && item.id && item.cc_suspected && item.cc_locked;

    return (
        <div className={`min-w-0 max-w-full rounded-lg border px-2 py-1 text-xs ${item.status === "error" ? "border-danger/30 bg-danger-light" : "border-neutral-200 bg-white"}`} data-mida-attachment={item.id ?? item.key} data-status={item.status ?? "ready"}>
            <div className="flex items-center gap-1.5 min-w-0">
                <Icon className="h-3.5 w-3.5 shrink-0 text-neutral-500" aria-hidden="true" />
                {ready && item.id && !onRemove ? (
                    <a href={attachmentUrl(item.id)} target="_blank" rel="noopener noreferrer" className="truncate underline-offset-2 hover:underline text-neutral-900" title={item.name}>
                        {item.name}
                    </a>
                ) : (
                    <span className="truncate text-neutral-900" title={item.name}>{item.name}</span>
                )}
                <span className="shrink-0 text-neutral-500">{formatSize(item.size)}</span>
                {item.status === "uploading" && <span className="shrink-0 text-neutral-500" role="status">A carregar…</span>}
                {onRemove && (
                    <button
                        type="button"
                        onClick={() => onRemove(item.key)}
                        aria-label={`Remover ${item.name}`}
                        // Área de toque de 44 px (h-11 w-11); -my-3.5 deixa-lhe 16 px na linha
                        // (a altura do text-xs), por isso o chip não cresce.
                        className="ml-auto -my-3.5 -mr-2 flex h-11 w-11 shrink-0 items-center justify-center text-neutral-500 hover:text-neutral-900"
                    >
                        <FaTimes className="h-3 w-3" />
                    </button>
                )}
            </div>
            {item.status === "error" && <p role="alert" className="mt-0.5 text-fg-negative">{item.error}</p>}
            {ccLocked && (
                <>
                    <button
                        type="button"
                        onClick={() => setPickerOpen((v) => !v)}
                        aria-expanded={pickerOpen}
                        className="mt-1 flex items-center gap-1 font-medium text-fg-caution hover:text-neutral-900"
                    >
                        <FaIdCard className="h-3.5 w-3.5" aria-hidden="true" />
                        Cartão de Cidadão por ligar — indicar processo e titular
                    </button>
                    {pickerOpen && <MidaCitizenCardPicker attachment={item} onUnlocked={onUnlocked} />}
                </>
            )}
        </div>
    );
}
