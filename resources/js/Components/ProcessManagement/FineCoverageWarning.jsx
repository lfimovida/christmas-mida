import { fineCoverageWarning } from '@/lib/fineReview';

/**
 * LF-1524 — aviso NÃO bloqueante no topo da revisão da FINE quando a análise
 * não leu o PDF até ao fim («Só foram lidas as páginas 1–N de M»). Não desenha
 * nada quando se leu tudo.
 */
export default function FineCoverageWarning({ coverage }) {
    const warning = fineCoverageWarning(coverage);
    if (!warning) return null;

    return (
        <div
            data-testid="fine-coverage-warning"
            role="alert"
            className="text-xs rounded-lg px-2 py-1.5 mb-3 border text-amber-800 bg-amber-50 border-amber-200"
        >
            <p className="font-bold">{warning.title}</p>
            <p className="mt-0.5">{warning.body}</p>
        </div>
    );
}
