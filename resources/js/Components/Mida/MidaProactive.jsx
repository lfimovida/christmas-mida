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
 *   (b) uma bolha dispensável, com uma linha por item e o link respetivo,
 *       que só abre quando se clica no contador (LF-100418).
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

// LF-100276 (adenda) — a chave é POR PESSOA. Era uma só, partilhada: quem
// trocasse de conta no mesmo separador herdava as dispensas da pessoa anterior,
// e os alertas dela ficavam calados sem nunca terem sido mostrados a ninguém.
const STORAGE_PREFIX = "mida.digest.dismissed";
const storageKey = (userId) => `${STORAGE_PREFIX}.${userId ?? "anon"}`;

/** Chave do dia, para que a dispensa expire à meia-noite sem precisar de TTL. */
function today() {
    return new Date().toISOString().slice(0, 10);
}

function readDismissed(userId) {
    try {
        const raw = window.localStorage.getItem(storageKey(userId));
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

function writeDismissed(userId, keys) {
    try {
        window.localStorage.setItem(storageKey(userId), JSON.stringify({ date: today(), keys }));
    } catch {
        /* sem localStorage a dispensa vale só para esta página — aceitável */
    }
}

export default function MidaProactive({ enabled = false, userId = null, onOpen = null, className = "" }) {
    const [items, setItems] = useState([]);
    const [dismissed, setDismissed] = useState(() => readDismissed(userId).keys ?? []);
    // LF-100418 — a bolha nasce FECHADA (quem o garante é o reset no efeito
    // abaixo, que corre no mount e a cada troca de pessoa). Aberta à partida,
    // no primeiro carregamento do painel tapava o cartão «Total a Receber»
    // (1440×900): é um cartão de 288 px no canto onde a página também tem
    // conteúdo. O contador continua à vista sobre o botão da Mida e é ele que
    // abre (e fecha) a bolha; aberta a pedido, tapar é escolha de quem clicou.
    const [bubbleOpen, setBubbleOpen] = useState(false);

    // LF-100276 (adenda) — o resumo é da PESSOA, e por isso o `userId` está nas
    // dependências. Sem ele, trocar de CEO para MarketingDirector no mesmo
    // separador não pedia resumo nenhum (o `enabled` não muda: os dois cargos
    // veem a Mida) e a bolha continuava a mostrar o resumo da pessoa anterior —
    // com nome de cliente e número de processo, desenhada por cima do botão
    // FECHADO. Pior do que a transcrição: esta vê-se sem abrir nada.
    useEffect(() => {
        // A troca limpa primeiro: a bolha da pessoa anterior não pode ficar no
        // ecrã enquanto o resumo da nova não chega.
        setItems([]);
        setDismissed(readDismissed(userId).keys ?? []);
        setBubbleOpen(false);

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
    }, [enabled, userId]);

    const visible = useMemo(
        () => items.filter((item) => item && item.key && !dismissed.includes(item.key)),
        [items, dismissed]
    );

    const dismiss = useCallback((key) => {
        setDismissed((prev) => {
            if (prev.includes(key)) return prev;
            const next = [...prev, key];
            writeDismissed(userId, next);
            return next;
        });
    }, [userId]);

    const dismissAll = useCallback(() => {
        setDismissed((prev) => {
            const next = [...new Set([...prev, ...items.map((i) => i.key)])];
            writeDismissed(userId, next);
            return next;
        });
    }, [items, userId]);

    if (!enabled || visible.length === 0) {
        return null;
    }

    return (
        <div className={className}>
            {/* (a) contador — é também o botão que mostra/esconde a bolha; 24 px,
                o alvo mínimo de toque (WCAG 2.5.8) */}
            <button
                type="button"
                onClick={() => setBubbleOpen((aberta) => !aberta)}
                aria-expanded={bubbleOpen}
                aria-label={`${bubbleOpen ? "Esconder" : "Ver"} ${visible.length} ${visible.length === 1 ? "assunto" : "assuntos"} para hoje`}
                className="absolute -top-1.5 -right-1.5 z-10 min-w-[1.5rem] h-6 px-1 flex items-center justify-center rounded-full bg-red-600 text-white text-xs font-semibold shadow-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-1"
                title={`${visible.length} ${visible.length === 1 ? "assunto" : "assuntos"} para hoje`}
            >
                {visible.length}
            </button>

            {/* (b) bolha */}
            {bubbleOpen && (
                <div className="absolute bottom-full right-0 mb-3 w-72 max-w-[80vw] rounded-lg border border-neutral-100 bg-white shadow-lg p-3 text-left">
                    <div className="flex items-start justify-between gap-2 mb-2">
                        <p className="text-xs font-semibold text-primary">Para hoje</p>
                        <button
                            type="button"
                            onClick={() => {
                                setBubbleOpen(false);
                                dismissAll();
                            }}
                            aria-label="Dispensar todos os avisos"
                            className="text-neutral-400 hover:text-neutral-700"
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
                                    className="text-neutral-600 hover:text-neutral-800"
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
