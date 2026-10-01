import { fineSourceWarning } from '@/lib/fineReview';

/**
 * LF-100447 — aviso NÃO bloqueante do diálogo de revisão da FINE quando o texto
 * não veio da camada de texto do PDF (OCR ou imagens). Vermelho quando o OCR
 * parece fraco, âmbar nos outros casos. Não desenha nada para uma FINE lida do texto.
 */
export default function FineSourceWarning({ source, lowQuality = false }) {
    const message = fineSourceWarning(source, lowQuality);
    if (!message) return null;

    return (
        <p
            data-testid="fine-source-warning"
            role="alert"
            className={`text-[11px] sm:text-xs rounded-md px-2 py-1.5 mb-3 border ${lowQuality && source === 'ocr' ? 'text-red-800 bg-red-50 border-red-200' : 'text-amber-700 bg-amber-50 border-amber-200'}`}
        >
            {message}
        </p>
    );
}
