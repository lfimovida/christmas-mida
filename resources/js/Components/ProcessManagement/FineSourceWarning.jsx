import { fineSourceWarning } from '@/lib/fineReview';

/**
 * LF-100447 — aviso NÃO bloqueante no topo da revisão da FINE quando o texto
 * não veio da camada de texto do PDF (OCR ou imagens). Uma só mensagem; não
 * desenha nada para uma FINE lida do texto.
 */
export default function FineSourceWarning({ source }) {
    const warning = fineSourceWarning(source);
    if (!warning) return null;

    return (
        <div
            data-testid="fine-source-warning"
            role="alert"
            className="text-[11px] sm:text-xs rounded-md px-2 py-1.5 mb-3 border text-amber-800 bg-amber-50 border-amber-200"
        >
            <p className="font-bold">{warning.title}</p>
            <p className="mt-0.5">{warning.body}</p>
        </div>
    );
}
