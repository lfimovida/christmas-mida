import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { apiUrl } from "@/Utils/apiUrl";
import { precheck } from "./limits.js";

export const UPLOAD_FAILED = "Não foi possível enviar o ficheiro. Tente novamente.";
export const CONVERSATION_FAILED = "Não foi possível preparar a conversa. Tente novamente.";

// As recusas (422) do envio que são sobre os PRÓPRIOS ficheiros (MidaController::
// requestedAttachments, MidaTurnAttachments::INVALID): só nesses casos não voltam
// à caixa. Qualquer outra recusa devolve-os, para não gastar outra vez o limite
// diário a anexá-los de novo.
const ATTACHMENT_REFUSALS = [
    "Um dos ficheiros já não está disponível. Volte a anexá-lo.",
    "O envio de ficheiros à Mida não está disponível.",
];

/** true = a mensagem falhou por causa dos ficheiros (não os devolver à caixa). */
export function attachmentsRefused(error) {
    const response = error?.response;
    if (response?.status !== 422) return false;
    const data = response.data ?? {};
    if (ATTACHMENT_REFUSALS.includes(data.message)) return true;
    return Object.keys(data.errors ?? {}).some((key) => key === "attachment_ids" || key.startsWith("attachment_ids."));
}

let seq = 0;
const nextKey = () => `f-${Date.now()}-${++seq}`;

/**
 * LF-1661 fatia B — os ficheiros à espera da próxima mensagem da Mida.
 *
 * O carregamento precisa de uma conversa (POST …/conversations/{id}/attachments),
 * e o widget só a cria na primeira mensagem. Aqui usa-se o MESMO
 * `ensureConversation` do widget: anexar antes de escrever cria a conversa,
 * como a primeira mensagem faria, e a mensagem seguinte vai para ela. Desligar
 * o clipe até haver conversa obrigava a escrever qualquer coisa primeiro.
 *
 * Os ficheiros pertencem à conversa em que foram carregados: mudar de conversa
 * (ou de pessoa) larga os que estão à espera, e um carregamento que acabe
 * depois disso não volta a aparecer (o servidor apaga-os aos 30 dias, D2).
 *
 * Estados de cada ficheiro: `uploading` → `ready` (tem `id`) ou `error`
 * (tem `error`, não é enviado; a pessoa tira-o).
 */
export function useMidaAttachments({ enabled = false, conversationId = null, ensureConversation }) {
    const [items, setItems] = useState([]);
    const [notice, setNotice] = useState("");
    const itemsRef = useRef(items);
    itemsRef.current = items;
    const genRef = useRef(0);
    const previousRef = useRef(conversationId);

    useEffect(() => {
        const previous = previousRef.current;
        previousRef.current = conversationId;
        // null → id é a conversa que o primeiro ficheiro acabou de criar: fica.
        if (previous === null || previous === conversationId) return;
        genRef.current += 1;
        setItems([]);
        setNotice("");
    }, [conversationId]);

    useEffect(() => {
        if (enabled) return;
        genRef.current += 1;
        setItems([]);
        setNotice("");
    }, [enabled]);

    const patch = (keys, change) => setItems((list) => list.map((item) => {
        const at = keys.indexOf(item.key);
        return at === -1 ? item : { ...item, ...change(item, at) };
    }));

    const addFiles = useCallback(async (fileList) => {
        const files = Array.from(fileList ?? []);
        if (!enabled || files.length === 0) return;
        const pending = itemsRef.current.filter((item) => item.status !== "error").length;
        const refusal = precheck(files, pending);
        if (refusal) {
            setNotice(refusal);
            return;
        }
        setNotice("");
        const gen = genRef.current;
        const keys = files.map(() => nextKey());
        setItems((list) => [...list, ...files.map((file, i) => ({
            key: keys[i], name: file.name, size: file.size, mime: file.type, status: "uploading",
        }))]);

        let id;
        try {
            id = await ensureConversation();
        } catch {
            if (gen === genRef.current) patch(keys, () => ({ status: "error", error: CONVERSATION_FAILED }));
            return;
        }
        if (gen !== genRef.current) return;

        const form = new FormData();
        files.forEach((file) => form.append("files[]", file));
        try {
            const res = await window.axios.post(apiUrl(`/web-api/mida/conversations/${id}/attachments`), form);
            if (gen !== genRef.current) return;
            const stored = res?.data?.attachments ?? [];
            patch(keys, (_item, i) => (stored[i]
                ? { ...stored[i], status: "ready", error: null }
                : { status: "error", error: UPLOAD_FAILED }));
        } catch (e) {
            if (gen !== genRef.current) return;
            const data = e?.response?.data ?? {};
            const stored = Array.isArray(data.attachments) ? data.attachments : [];
            const message = data.message || UPLOAD_FAILED;
            patch(keys, (_item, i) => {
                if (stored[i]) return { ...stored[i], status: "ready", error: null };
                const own = data.errors?.[`files.${i}`]?.[0];
                return { status: "error", error: own || message };
            });
        }
    }, [enabled, ensureConversation]);

    const remove = useCallback((key) => {
        setItems((list) => list.filter((item) => item.key !== key));
        setNotice("");
    }, []);

    /** Tira da espera os ficheiros prontos e devolve-os (para a mensagem que sai). */
    const take = useCallback(() => {
        const ready = itemsRef.current.filter((item) => item.status === "ready" && item.id);
        if (ready.length === 0) return [];
        const sent = new Set(ready.map((item) => item.key));
        itemsRef.current = itemsRef.current.filter((item) => !sent.has(item.key));
        setItems((list) => list.filter((item) => !sent.has(item.key)));
        return ready;
    }, []);

    /** Uma mensagem que falhou antes de chegar à Mida devolve os seus ficheiros. */
    const restore = useCallback((list) => {
        if (!list?.length) return;
        setItems((current) => [...list, ...current]);
    }, []);

    /** O CC ligado (resposta do /titular) substitui o ficheiro à espera. */
    const update = useCallback((attachment) => {
        setItems((list) => list.map((item) => (item.id === attachment?.id ? { ...item, ...attachment } : item)));
    }, []);

    const busy = items.some((item) => item.status === "uploading");

    return useMemo(() => ({ enabled, items, notice, busy, addFiles, remove, take, restore, update }),
        [enabled, items, notice, busy, addFiles, remove, take, restore, update]);
}
