import { useEffect, useRef, useState } from "react";
import { apiUrl } from "@/Utils/apiUrl";

export const CC_QUESTION = "Parece um Cartão de Cidadão. A que processo e titular pertence?";
export const LINK_FAILED = "Não foi possível ligar o cartão. Tente novamente.";
export const SEARCH_FAILED = "Não foi possível pesquisar. Tente novamente.";
export const LINKED = "Cartão de Cidadão ligado ao processo. A Mida já o pode ler.";
export const SEARCH_DELAY_MS = 300;

/**
 * LF-1661 fatia B (D5 b) — um ficheiro que parece um Cartão de Cidadão só é
 * lido depois de a pessoa dizer a que processo e titular pertence, e com o
 * consentimento RGPD desse titular assinado. Este seletor procura entre os
 * processos que a pessoa pode consultar (GET …/titulares) e pede a ligação
 * (POST …/titular). A recusa do servidor (consentimento por assinar, processo
 * fora do alcance, leitura desligada) é mostrada tal e qual.
 */
export default function MidaCitizenCardPicker({ attachment, onUnlocked }) {
    const [query, setQuery] = useState("");
    const [results, setResults] = useState([]);
    const [searching, setSearching] = useState(false);
    const [linking, setLinking] = useState(false);
    const [message, setMessage] = useState("");
    const requestRef = useRef(0);

    useEffect(() => {
        const q = query.trim();
        const request = ++requestRef.current;
        if (q.length < 2) {
            setResults([]);
            setSearching(false);
            return undefined;
        }
        setSearching(true);
        const timer = setTimeout(async () => {
            try {
                // POST: o nome pesquisado não fica no URL (logs, breadcrumbs do GlitchTip).
                const res = await window.axios.post(apiUrl(`/web-api/mida/attachments/${attachment.id}/titulares`), { q });
                if (request !== requestRef.current) return;
                setResults(res?.data?.results ?? []);
            } catch (e) {
                if (request !== requestRef.current) return;
                setResults([]);
                setMessage(e?.response?.data?.message || SEARCH_FAILED);
            } finally {
                if (request === requestRef.current) setSearching(false);
            }
        }, SEARCH_DELAY_MS);
        return () => clearTimeout(timer);
    }, [query, attachment.id]);

    useEffect(() => () => { requestRef.current += 1; }, []);

    const link = async (choice) => {
        if (linking) return;
        setLinking(true);
        setMessage("");
        try {
            const res = await window.axios.post(apiUrl(`/web-api/mida/attachments/${attachment.id}/titular`), {
                proposal_id: choice.proposal_id,
                account_holder_id: choice.account_holder_id,
            });
            if (res?.data?.read && res.data.attachment) {
                setMessage(LINKED);
                onUnlocked?.(res.data.attachment);
            } else {
                setMessage(res?.data?.message || LINK_FAILED);
            }
        } catch (e) {
            setMessage(e?.response?.data?.message || LINK_FAILED);
        } finally {
            setLinking(false);
        }
    };

    return (
        <div className="mt-1 w-full rounded-lg border border-warning/30 bg-warning-light p-2 text-xs text-neutral-800" data-mida-cc-picker={attachment.id}>
            <p className="font-medium">{CC_QUESTION}</p>
            <input
                type="search"
                value={query}
                onChange={(e) => { setQuery(e.target.value); setMessage(""); }}
                disabled={linking}
                aria-label="Pesquisar processo ou titular"
                placeholder="Nome do titular ou número do processo"
                className="mt-1 w-full rounded-lg border border-neutral-300 px-2 py-1.5 text-xs focus:outline-none focus:ring-2 focus:ring-accent"
            />
            {searching && <p className="mt-1 text-neutral-500">A pesquisar…</p>}
            {!searching && query.trim().length >= 2 && results.length === 0 && !message && (
                <p className="mt-1 text-neutral-500">Não encontrei nenhum titular com esse nome ou número de processo.</p>
            )}
            {results.length > 0 && (
                <ul className="mt-1 max-h-40 overflow-y-auto space-y-1">
                    {results.map((r) => (
                        <li key={`${r.proposal_id}-${r.account_holder_id}`}>
                            <button
                                type="button"
                                onClick={() => link(r)}
                                disabled={linking}
                                data-mida-cc-choice={`${r.proposal_id}-${r.account_holder_id}`}
                                className="w-full rounded-lg border border-neutral-200 bg-white px-2 py-1.5 text-left hover:bg-neutral-50 disabled:opacity-50"
                            >
                                <span className="font-medium">{r.process_number}</span>
                                {" · "}
                                {r.name}
                                <span className="text-neutral-500">{r.first_holder ? " (1.º titular)" : " (2.º titular)"}</span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {message && <p role="status" className="mt-1 text-neutral-800" data-mida-cc-message>{message}</p>}
        </div>
    );
}
