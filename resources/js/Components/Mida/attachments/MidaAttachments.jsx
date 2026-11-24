import { useEffect, useRef, useState } from "react";
import { FaPaperclip, FaCamera } from "react-icons/fa";
import { ACCEPT } from "./limits.js";
import MidaAttachmentChip from "./MidaAttachmentChip.jsx";

export { useMidaAttachments, attachmentsRefused } from "./useMidaAttachments.js";

/** Telemóvel/tablet: o browser abre a câmara a partir de um `capture`. */
function useCoarsePointer() {
    const [coarse, setCoarse] = useState(
        () => typeof window !== "undefined" && Boolean(window.matchMedia?.("(pointer: coarse)").matches)
    );
    useEffect(() => {
        const mq = typeof window !== "undefined" ? window.matchMedia?.("(pointer: coarse)") : null;
        if (!mq) return undefined;
        const onChange = (e) => setCoarse(e.matches);
        mq.addEventListener?.("change", onChange);
        return () => mq.removeEventListener?.("change", onChange);
    }, []);
    return coarse;
}

const buttonClass = "flex items-center justify-center h-10 w-10 shrink-0 rounded-lg bg-neutral-100 text-neutral-700 hover:bg-neutral-200 transition-colors disabled:opacity-40";

/**
 * LF-1661 fatia B — o clipe (PDF, JPG, PNG) e, no telemóvel, a câmara traseira.
 * Nada é desenhado com a flag desligada (`attachments.enabled`).
 */
export function MidaAttachButtons({ attachments, disabled = false }) {
    const fileRef = useRef(null);
    const cameraRef = useRef(null);
    const coarse = useCoarsePointer();
    if (!attachments?.enabled) return null;

    const onPick = (e) => {
        attachments.addFiles(e.target.files);
        // O mesmo ficheiro outra vez tem de voltar a disparar o onChange.
        e.target.value = "";
    };

    return (
        <>
            <input ref={fileRef} type="file" multiple accept={ACCEPT} onChange={onPick} className="hidden" tabIndex={-1} aria-hidden="true" data-mida-file-input />
            <button
                type="button"
                onClick={() => fileRef.current?.click()}
                disabled={disabled}
                aria-label="Anexar ficheiro (PDF, JPG ou PNG)"
                title="Anexar ficheiro (PDF, JPG ou PNG, até 15 MB)"
                className={buttonClass}
            >
                <FaPaperclip className="h-4 w-4" />
            </button>
            {coarse && (
                <>
                    <input ref={cameraRef} type="file" accept="image/*" capture="environment" onChange={onPick} className="hidden" tabIndex={-1} aria-hidden="true" data-mida-camera-input />
                    <button
                        type="button"
                        onClick={() => cameraRef.current?.click()}
                        disabled={disabled}
                        aria-label="Fotografar documento"
                        title="Fotografar documento"
                        className={buttonClass}
                    >
                        <FaCamera className="h-4 w-4" />
                    </button>
                </>
            )}
        </>
    );
}

/** Os ficheiros à espera da próxima mensagem, por cima da caixa de texto. */
export function MidaPendingAttachments({ attachments }) {
    if (!attachments?.enabled || (attachments.items.length === 0 && !attachments.notice)) return null;
    return (
        <div className="border-t bg-white px-3 pt-2 space-y-1" data-mida-pending-attachments>
            {attachments.notice && <p role="alert" className="text-xs text-fg-negative">{attachments.notice}</p>}
            {attachments.items.length > 0 && (
                <div className="flex flex-wrap gap-1.5">
                    {attachments.items.map((item) => (
                        <MidaAttachmentChip key={item.key} item={item} onRemove={attachments.remove} onUnlocked={attachments.update} />
                    ))}
                </div>
            )}
        </div>
    );
}

/** Os ficheiros de uma mensagem já enviada (descarregar; ligar um CC). */
export function MidaMessageAttachments({ items }) {
    const [list, setList] = useState(items ?? []);
    useEffect(() => setList(items ?? []), [items]);
    if (!list.length) return null;
    const unlocked = (attachment) => setList((current) => current.map((a) => (a.id === attachment.id ? { ...a, ...attachment } : a)));
    return (
        <div className="flex flex-col items-end gap-1" data-mida-message-attachments>
            {list.map((item) => (
                <MidaAttachmentChip key={item.id} item={item} onUnlocked={unlocked} />
            ))}
        </div>
    );
}
