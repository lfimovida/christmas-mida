import { useCallback, useEffect, useState } from 'react';
import {
    ACCEPT_ALL,
    CONSENT_OPEN_EVENT,
    DENY_ALL,
    readConsent,
    saveConsent,
} from '@/lib/cookieConsent';

/**
 * "Aceitar todos" and "Rejeitar não essenciais" share one class string on
 * purpose, and it must stay that way. Refusing may not be made harder than
 * accepting, and "harder" includes being the quieter button — a filled accept
 * next to a ghost reject is the classic dark pattern regulators look for. If
 * you restyle one of these, restyle both.
 */
const DECISION_BUTTON =
    'bg-accent rounded-lg px-5 py-2.5 text-sm font-semibold text-neutral-900 transition-opacity hover:opacity-90';

/** Tertiary action ("Personalizar" / "Guardar preferências") — deliberately quieter than both decisions. */
const TERTIARY_BUTTON =
    'rounded-lg border border-white/25 px-5 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-white/10';

/**
 * The non-essential categories, in the order and wording of the published
 * Política de Cookies (/cookies), sections 3.2 to 3.4.
 */
const CATEGORIES = [
    {
        key: 'analytics',
        title: 'Análise e Desempenho',
        description:
            'Ajudam-nos a perceber como o site é utilizado, para melhorarmos o seu desempenho e conteúdos.',
    },
    {
        key: 'functionality',
        title: 'Funcionalidade',
        description:
            'Permitem recordar as suas preferências e escolhas, para uma experiência mais personalizada.',
    },
    {
        key: 'marketing',
        title: 'Marketing e Publicidade',
        description:
            'Utilizados para lhe mostrar publicidade relevante e medir a eficácia das nossas campanhas, incluindo Google Ads e Meta Pixel.',
    },
];

/**
 * GDPR/ePrivacy cookie banner.
 *
 * Mounted globally in app.jsx so it covers the public marketing pages (which
 * share no layout) as well as the authenticated app. It shows only until a
 * choice is recorded, and can be re-opened from the footer's "Definições de
 * cookies" link.
 *
 * Rejecting is exactly as easy as accepting — both are one click on an equally
 * prominent button, which is what makes the consent valid.
 */
export default function CookieConsentBanner() {
    const [visible, setVisible] = useState(false);
    const [showDetails, setShowDetails] = useState(false);
    const [preferences, setPreferences] = useState(DENY_ALL);

    useEffect(() => {
        // Deliberately after mount: reading document.cookie during render would
        // make the first paint depend on it for no benefit.
        if (readConsent() === null) {
            setVisible(true);
        }

        const reopen = () => {
            const stored = readConsent();
            setPreferences(stored ? { ...DENY_ALL, ...stored } : DENY_ALL);
            setShowDetails(true);
            setVisible(true);
        };

        window.addEventListener(CONSENT_OPEN_EVENT, reopen);

        return () => window.removeEventListener(CONSENT_OPEN_EVENT, reopen);
    }, []);

    const decide = useCallback((choice) => {
        saveConsent(choice);
        setVisible(false);
        setShowDetails(false);
    }, []);

    const toggle = useCallback((key) => {
        setPreferences((prev) => ({ ...prev, [key]: !prev[key] }));
    }, []);

    if (!visible) {
        return null;
    }

    return (
        <div
            role="dialog"
            aria-modal="false"
            aria-labelledby="cookie-consent-title"
            className="fixed inset-x-0 bottom-0 z-[60] border-t border-white/10 bg-neutral-900 text-white shadow-[0_-8px_30px_rgba(0,0,0,0.35)]"
        >
            {/* LF-100258 — no mobile a faixa não pode tapar o formulário:
                altura limitada com scroll interno; escolhas e proeminência
                iguais (ver comentário do DECISION_BUTTON). */}
            <div className="mx-auto flex max-w-6xl flex-col gap-4 px-4 py-5 sm:px-6 sm:py-6 max-h-[62vh] overflow-y-auto sm:max-h-none sm:overflow-visible">
                <div>
                    <p
                        id="cookie-consent-title"
                        className="text-accent text-[10px] font-semibold uppercase tracking-wider sm:text-xs"
                    >
                        Cookies
                    </p>
                    <p className="mt-2 text-sm leading-relaxed text-white/80 sm:text-base">
                        Utilizamos cookies estritamente necessários ao
                        funcionamento do website. Com o seu consentimento,
                        utilizamos também cookies de análise, funcionalidade e
                        marketing. Pode aceitar todos, recusar os não essenciais
                        ou escolher por categoria. Saiba mais na nossa{' '}
                        <a
                            href={route('cookies')}
                            className="text-accent font-medium hover:underline"
                        >
                            Política de Cookies
                        </a>{' '}
                        e na{' '}
                        <a
                            href={route('privacy-policy')}
                            className="text-accent font-medium hover:underline"
                        >
                            Política de Privacidade
                        </a>
                        .
                    </p>
                </div>

                {showDetails && (
                    <div className="flex flex-col gap-3 rounded-lg border border-white/10 bg-white/5 p-4">
                        <div className="flex items-start gap-3">
                            <input
                                type="checkbox"
                                id="cookie-category-necessary"
                                checked
                                disabled
                                readOnly
                                className="mt-1 h-4 w-4 flex-shrink-0 rounded border-white/30 opacity-60"
                            />
                            <label
                                htmlFor="cookie-category-necessary"
                                className="text-sm text-white/70"
                            >
                                <span className="font-semibold text-white">
                                    Estritamente Necessários
                                </span>{' '}
                                <span className="text-white/50">
                                    (sempre ativos)
                                </span>
                                <span className="mt-1 block leading-relaxed">
                                    Essenciais ao funcionamento do website, como
                                    a sessão e a segurança dos formulários. Não
                                    podem ser desativados.
                                </span>
                            </label>
                        </div>

                        {CATEGORIES.map((category) => (
                            <div
                                key={category.key}
                                className="flex items-start gap-3"
                            >
                                <input
                                    type="checkbox"
                                    id={`cookie-category-${category.key}`}
                                    checked={preferences[category.key] === true}
                                    onChange={() => toggle(category.key)}
                                    className="text-accent focus:ring-accent mt-1 h-4 w-4 flex-shrink-0 cursor-pointer rounded border-white/30 bg-transparent"
                                />
                                <label
                                    htmlFor={`cookie-category-${category.key}`}
                                    className="cursor-pointer text-sm text-white/70"
                                >
                                    <span className="font-semibold text-white">
                                        {category.title}
                                    </span>
                                    <span className="mt-1 block leading-relaxed">
                                        {category.description}
                                    </span>
                                </label>
                            </div>
                        ))}
                    </div>
                )}

                <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-end sm:gap-3">
                    {showDetails ? (
                        <button
                            type="button"
                            onClick={() => decide(preferences)}
                            className={TERTIARY_BUTTON}
                        >
                            Guardar preferências
                        </button>
                    ) : (
                        <button
                            type="button"
                            onClick={() => setShowDetails(true)}
                            className={TERTIARY_BUTTON}
                        >
                            Personalizar
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={() => decide(DENY_ALL)}
                        className={DECISION_BUTTON}
                    >
                        Rejeitar não essenciais
                    </button>
                    <button
                        type="button"
                        onClick={() => decide(ACCEPT_ALL)}
                        className={DECISION_BUTTON}
                    >
                        Aceitar todos
                    </button>
                </div>
            </div>
        </div>
    );
}
