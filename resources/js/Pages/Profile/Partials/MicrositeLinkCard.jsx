import { useState } from 'react';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';

/**
 * Leads Fase 2 (LF-100053) — "O meu microsite": shows the agent their public
 * lead-generation page (/consultor/{slug}) with a one-click copy button, so
 * they can share the link on social media / WhatsApp. Only rendered when the
 * logged-in user has a live microsite. LF-100331: the URL comes from the
 * server (User::micrositeUrl, same rule as the public page), never from the raw
 * slug — a stale slug of someone who left sales opened a 404.
 */
export default function MicrositeLinkCard({ url, className = '' }) {
    const [copied, setCopied] = useState(false);

    if (!url) {
        return null;
    }

    const copyLink = async () => {
        try {
            await navigator.clipboard.writeText(url);
        } catch {
            // Clipboard API unavailable (http / older browser): fallback via
            // a temporary textarea.
            const textarea = document.createElement('textarea');
            textarea.value = url;
            document.body.appendChild(textarea);
            textarea.select();
            document.execCommand('copy');
            document.body.removeChild(textarea);
        }
        setCopied(true);
        setTimeout(() => setCopied(false), 2500);
    };

    return (
        <section className={className}>
            <header>
                <h2 className="text-lg font-medium text-neutral-900">O meu microsite</h2>

                <p className="mt-1 text-sm text-neutral-700">
                    A sua página pública de geração de leads. Partilhe esta ligação nas
                    redes sociais — os contactos recebidos entram diretamente no seu
                    CRM de leads.
                </p>
            </header>

            <div className="mt-4 flex items-center gap-3">
                <div className="flex-1 min-w-0">
                    <TextInput
                        value={url}
                        readOnly
                        onFocus={(e) => e.target.select()}
                        className="text-sm py-2"
                    />
                </div>

                <PrimaryButton type="button" onClick={copyLink} className="shrink-0 whitespace-nowrap">
                    {copied ? 'Copiado!' : 'Copiar ligação'}
                </PrimaryButton>
            </div>

            <p className="mt-2 text-sm">
                <a
                    href={url}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="text-indigo-600 underline hover:text-indigo-800"
                >
                    Abrir o meu microsite
                </a>
            </p>
        </section>
    );
}
