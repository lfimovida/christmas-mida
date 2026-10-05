import { forwardRef, useState } from 'react';

/**
 * LF-100174 — a caixa onde se escreve uma mensagem a um banco ou ao cliente
 * (nota do envio de documentação, email personalizado ao banco, nota do
 * processo, relatório para o cliente).
 *
 * Todas estas caixas nasceram com `rows={4}` e algumas com `resize-none`:
 * quatro linhas de texto pequeno num modal, sem forma de puxar a caixa. Para
 * ler o que se está a escrever — ou o que a Mida rascunhou — era preciso
 * andar a fazer scroll dentro da caixa. O pedido do Francisco (02/09) foi
 * "maior, para ter maior visibilidade, tanto na leitura como escrita".
 *
 * Um componente em vez de dez `<textarea>` retocados à mão: o tamanho por
 * omissão, o mínimo e o redimensionamento vivem aqui, e as caixas ficam
 * iguais entre si. Dois estilos porque a página já tem dois — as caixas
 * cinzentas sem contorno (`filled`) e as brancas com contorno (`outlined`).
 */
export const MESSAGE_ROWS = 8;

const VARIANTS = {
    filled: 'bg-neutral-50 rounded-2xl text-neutral-800 placeholder-neutral-400 p-4 border-0 focus:outline-none focus:ring-2 focus:ring-accent',
    outlined: 'bg-white rounded-lg border border-neutral-200 text-neutral-900 placeholder-neutral-400 p-3 focus:outline-none focus:ring-2 focus:ring-accent',
};

// `min-h-[12rem]` ≈ 8 linhas de text-sm com leading-relaxed mais o padding:
// é o chão do redimensionamento, não o tamanho — `rows` é que dá o tamanho
// inicial. `resize-y` e não `resize`: a largura é a do modal, esticar só para
// baixo não parte a coluna em ecrãs estreitos.
//
// O chão é um parâmetro (`minHeightClass`) e não parte do `className` porque
// duas classes `min-h-[…]` no mesmo elemento deixam o Tailwind a decidir qual
// ganha pela ordem da folha de estilos — uma caixa de uma frase (motivo de
// cancelamento, LF-100178) passa o seu próprio chão e o de 12rem não entra.
export const MESSAGE_MIN_HEIGHT_CLASS = 'min-h-[12rem]';

export function messageTextareaClass(variant = 'filled', className = '', minHeightClass = MESSAGE_MIN_HEIGHT_CLASS) {
    return ['w-full text-sm leading-relaxed', minHeightClass, 'resize-y', VARIANTS[variant] || VARIANTS.filled, className]
        .filter(Boolean)
        .join(' ');
}

const MessageTextarea = forwardRef(function MessageTextarea(
    { variant = 'filled', rows = MESSAGE_ROWS, className = '', minHeightClass = MESSAGE_MIN_HEIGHT_CLASS, ...props },
    ref,
) {
    return <textarea ref={ref} rows={rows} className={messageTextareaClass(variant, className, minHeightClass)} {...props} />;
});

export default MessageTextarea;

// ————— Lado da leitura —————

// Um resumo curto cabe inteiro; um longo aparece cortado com um "Ver tudo".
// O limiar é em caracteres e não em linhas porque só o browser sabe quantas
// linhas o texto ocupa — e a decisão tem de ser a mesma nos testes (sem
// browser) e no ecrã.
export const PREVIEW_CLAMP_CHARS = 220;

export function previewNeedsToggle(text, limit = PREVIEW_CLAMP_CHARS) {
    return typeof text === 'string' && text.trim().length > limit;
}

/**
 * Texto de uma mensagem já enviada (histórico). Até PREVIEW_CLAMP_CHARS
 * mostra-se tudo, sem scroll interno; acima disso mostra as primeiras linhas
 * e um botão para abrir — a lista de lembretes diários repete o mesmo texto
 * todos os dias, e abri-los todos por omissão afogava os envios que
 * interessam.
 */
export function MessagePreview({ text, className = '', clampClass = 'line-clamp-3' }) {
    const [open, setOpen] = useState(false);
    if (!text) return null;

    const needsToggle = previewNeedsToggle(text);
    const clamped = needsToggle && !open;

    return (
        <div className={className}>
            <p className={`whitespace-pre-wrap break-words ${clamped ? clampClass : ''}`} title={clamped ? text : undefined}>
                {text}
            </p>
            {needsToggle && (
                <button
                    type="button"
                    onClick={() => setOpen((v) => !v)}
                    className="mt-0.5 text-xs font-bold text-accent hover:underline"
                >
                    {open ? 'Ver menos' : 'Ver tudo'}
                </button>
            )}
        </div>
    );
}
