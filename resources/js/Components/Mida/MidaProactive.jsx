import { useCallback, useEffect, useMemo, useState } from "react";
import { FaTimes } from "react-icons/fa";
import { apiUrl } from "@/Utils/apiUrl";

/**
 * MidaProactive — o único sítio onde a Mida fala primeiro.
 *
 * Vai buscar o resumo do dia a /web-api/mida/digest (no máximo 3 itens, já
 * filtrados pelo papel de quem pergunta, do lado do servidor) e desenha duas
 * coisas sobre o botão fechado do widget:
 *
 *   (a) um contador pequeno, com o número de itens por ver;
 *   (b) uma bolha dispensável, com uma linha por item e o link respetivo.
 *
 * Componente autónomo: não é importado em lado nenhum — quem monta o widget é
 * que decide onde o encaixa. Recebe `enabled` (o mesmo midaEnabled das page
 * props) e um `onOpen` opcional, para o caso de a bolha dever abrir o painel.
 *
 * Cada item dispensado fica dispensado até ao dia seguinte, em localStorage:
 * não vale a pena voltar a chatear com o mesmo aviso na página a seguir, mas
 * também não vale a pena esconder para sempre uma coisa que continua por
 * resolver. localStorage pode simplesmente não existir (janela privada,
 * cookies bloqueados) — daí o try/catch em todos os acessos.
 */

const STORAGE_KEY = "mida.digest.dismissed";

/** Chave do dia, para que a dispensa expire à meia-noite sem precisar de TTL. */
function today() {
    return new Date().toISOString().slice(0, 10);
}

function readDismissed() {
    try {
        const raw = window.localStorage.getItem(STORAGE_KEY);
        if (!raw) return {};
        const parsed = JSON.parse(raw);
        // Guardado noutro dia → deitado fora inteiro.
        return parsed && parsed.date === today() && Array.isArray(parsed.keys)
            ? { date: parsed.date, keys: parsed.keys }
            : {};
    } catch {
        return {};
    }
}

function writeDismissed(keys) {
    try {
        window.localStorage.setItem(STORAGE_KEY, JSON.stringify({ date: today(), keys }));
    } catch {
        /* sem localStorage a dispensa vale só para esta página — aceitável */
    }
}

export default function MidaProactive({ enabled = false, onOpen = null, className = "" }) {
    const [items, setItems] = useState([]);
    const [dismissed, setDismissed] = useState(() => readDismissed().keys ?? []);
    const [bubbleOpen, setBubbleOpen] = useState(true);

    useEffect(() => {
        if (!enabled) return undefined;

        let cancelled = false;

        (async () => {
            try {
                const res = await window.axios.get(apiUrl("/web-api/mida/digest"));
                if (!cancelled) {
                    setItems(Array.isArray(res?.data?.items) ? res.data.items : []);
                }
            } catch {
                // Um resumo que não veio não é um erro que valha a pena mostrar:
                // a Mida continua a funcionar na mesma.
                if (!cancelled) setItems([]);
            }
        })();

        return () => {
            cancelled = true;
        };
    }, [enabled]);

    const visible = useMemo(
        () => items.filter((item) => item && item.key && !dismissed.includes(item.key)),
        [items, dismissed]
    );

    const dismiss = useCallback((key) => {
        setDismissed((prev) => {
            if (prev.includes(key)) return prev;
            const next = [...prev, key];
            writeDismissed(next);
            return next;
        });
    }, []);

    const dismissAll = useCallback(() => {
        setDismissed((prev) => {
            const next = [...new Set([...prev, ...items.map((i) => i.key)])];
            writeDismissed(next);
            return next;
        });
    }, [items]);

    if (!enabled || visible.length === 0) {
        return null;
    }

    return (
        <div className={className}>
            {/* (a) contador */}
            <span
                className="absolute -top-1 -right-1 z-10 min-w-[1.25rem] h-5 px-1 flex items-center justify-center rounded-full bg-red-600 text-white text-[11px] font-semibold shadow"
                title={`${visible.length} ${visible.length === 1 ? "assunto" : "assuntos"} para hoje`}
            >
                {visible.length}
            </span>

            {/* (b) bolha */}
            {bubbleOpen && (
                <div className="absolute bottom-full right-0 mb-3 w-72 max-w-[80vw] rounded-lg border border-gray-200 bg-white shadow-lg p-3 text-left">
                    <div className="flex items-start justify-between gap-2 mb-2">
                        <p className="text-xs font-semibold text-primary">Para hoje</p>
                        <button
                            type="button"
                            onClick={() => {
                                setBubbleOpen(false);
                                dismissAll();
                            }}
                            aria-label="Dispensar todos os avisos"
                            className="text-gray-400 hover:text-gray-600"
                        >
                            <FaTimes size={12} />
                        </button>
                    </div>

                    <ul className="space-y-2">
                        {visible.map((item) => (
                            <li key={item.key} className="flex items-start gap-2">
                                <span
                                    className={`mt-1.5 h-2 w-2 shrink-0 rounded-full ${
                                        item.severity === "warn" ? "bg-amber-500" : "bg-sky-500"
                                    }`}
                                    aria-hidden="true"
                                />
                                <a
                                    href={item.url}
                                    onClick={() => onOpen?.(item)}
                                    className="flex-1 text-xs text-primary hover:underline"
                                >
                                    {item.text}
                                </a>
                                <button
                                    type="button"
                                    onClick={() => dismiss(item.key)}
                                    aria-label="Dispensar este aviso"
                                    className="text-gray-300 hover:text-gray-500"
                                >
                                    <FaTimes size={10} />
                                </button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}
