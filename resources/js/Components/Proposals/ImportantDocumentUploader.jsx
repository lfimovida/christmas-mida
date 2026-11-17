import { useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { handleToast, dismissToast } from "@/Components/toast";
import { Button } from "@/Components/ui/button";
import { queueVisit, isSkippedVisit, asInterruptedUpload, notifyDroppedAction, whenPageStays } from "@/lib/emissionVisitQueue";
import { notifyUnfinishedUpload, uploadToastId } from "@/lib/networkError";

const TOAST_ID = uploadToastId("important");

/**
 * LF-249 — secção exclusiva para anexar UM documento importante ao processo,
 * na emissão de todos os produtos. Slot único: carregar de novo substitui o
 * anterior. O ficheiro fica em sessão (proposal.upload-important-doc) e é
 * persistido como Document do processo na submissão da proposta.
 */
export default function ImportantDocumentUploader({ existingDocument = null }) {
    const [file, setFile] = useState(existingDocument);
    const [busy, setBusy] = useState(false);
    const inputRef = useRef(null);

    const pick = () => inputRef.current?.click();

    // The «Carregamento interrompido» notice belongs to this page (see upload()).
    useEffect(() => () => dismissToast(TOAST_ID), []);

    const upload = (selected) => {
        dismissToast(TOAST_ID);
        const formData = new FormData();
        formData.append("file", selected);
        setBusy(true);
        // LF-100561 — same queue as the CC uploads: never cancels one of them.
        queueVisit(() => new Promise((settled) => router.post(route("proposal.upload-important-doc"), formData, {
            forceFormData: true,
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                setFile({ name: selected.name, size: selected.size });
                handleToast({ message: "Documento importante carregado com sucesso!", type: "success" });
            },
            onError: () => handleToast({ message: "Não foi possível carregar o documento.", type: "error" }),
            onFinish: () => {
                setBusy(false);
                settled();
            },
        }))).catch((error) => {
            // Dropped while waiting (another visit started): the section is
            // released and the user is told, with a retry of the same file.
            if (!isSkippedVisit(error)) throw error;
            setBusy(false);
            whenPageStays().then((stays) => {
                if (stays) notifyUnfinishedUpload({ toast: handleToast, side: "important", error: asInterruptedUpload(error), retry: () => upload(selected) });
            });
        });
    };

    const onSelect = (e) => {
        const selected = e.target.files?.[0];
        if (inputRef.current) inputRef.current.value = "";
        if (!selected) return;

        const allowed = ["application/pdf", "image/jpeg", "image/jpg", "image/png"];
        const okExt = /\.(pdf|jpe?g|png)$/i.test(selected.name);
        if (!allowed.includes(selected.type) && !okExt) {
            handleToast({ message: "Formato inválido. Use PDF, JPG ou PNG.", type: "error" });
            return;
        }
        if (selected.size > 16 * 1024 * 1024) {
            handleToast({ message: "O ficheiro não pode exceder 16MB.", type: "error" });
            return;
        }

        upload(selected);
    };

    const remove = () => {
        setBusy(true);
        queueVisit(() => new Promise((settled) => router.delete(route("proposal.delete-important-doc"), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                setFile(null);
                handleToast({ message: "Documento importante removido.", type: "success" });
            },
            onError: () => handleToast({ message: "Não foi possível remover o documento.", type: "error" }),
            onFinish: () => {
                setBusy(false);
                settled();
            },
        }))).catch((error) => {
            if (!isSkippedVisit(error)) throw error;
            // Dropped while waiting: the file is still shown, and the user is told.
            setBusy(false);
            notifyDroppedAction();
        });
    };

    return (
        <div className="rounded-2xl border border-neutral-100 bg-white p-5">
            <h3 className="text-primary uppercase font-bold text-base mb-1">Documento Importante</h3>
            <p className="text-sm text-neutral-700 mb-4">
                Campo exclusivo para anexar um documento importante ao processo (opcional). PDF, JPG ou PNG, até 16MB.
            </p>

            <input
                ref={inputRef}
                type="file"
                accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"
                className="hidden"
                onChange={onSelect}
            />

            {file ? (
                <div className="flex items-center gap-3 rounded-lg border border-neutral-50 bg-neutral-50 px-4 py-3">
                    <div className="flex-1 min-w-0">
                        <p className="truncate text-sm font-medium text-neutral-800" title={file.name}>{file.name}</p>
                    </div>
                    <Button variant="secondary" size="sm"
                        type="button"
                        onClick={pick}
                        disabled={busy}
                    >
                        Substituir
                    </Button>
                    <Button variant="dark" size="sm"
                        type="button"
                        onClick={remove}
                        disabled={busy}
                    >
                        Remover
                    </Button>
                </div>
            ) : (
                <button
                    type="button"
                    onClick={pick}
                    disabled={busy}
                    className="w-full rounded-lg border-2 border-dashed border-neutral-200 px-4 py-6 text-sm font-semibold text-neutral-700 hover:border-primary hover:text-primary disabled:opacity-50"
                >
                    {busy ? "A carregar..." : "Escolher ficheiro"}
                </button>
            )}
        </div>
    );
}
