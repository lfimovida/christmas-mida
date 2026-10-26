import { useCallback, useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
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
 * LF-100296 — the notice is `fixed`, so it occupies no space in the flow and
 * simply lands on top of whatever is at the bottom of the page. On a short
 * public page that is the page's own action: on the buyer's proposal page the
 * «Enviar proposta» button sits at the bottom of a `min-h-screen` container,
 * `elementFromPoint` on it returned the notice, and the click did nothing —
 * no POST, no error. Scrolling was no way out either, because on a tall
 * window the document is exactly the height of the window and there is no
 * scroll at all.
 *
 * While the notice is on screen it therefore publishes its REAL height (it
 * changes with the width, as the text wraps, and when "Personalizar" opens)
 * into a custom property and marks the <html>. `resources/css/app.css` is
 * what acts on it: it reserves that strip at the bottom of the page and
 * shrinks the `min-h-screen` containers by the same amount. Both marks are
 * removed the moment a choice is recorded, so no page keeps a dead band at
 * the bottom — and nothing is reserved where the notice never renders, which
 * matters because it is mounted globally (app.jsx) and also shows to a
 * logged-in user who has never answered.
 */
const NOTICE_OPEN_CLASS = 'lf-cookie-notice-open';

/**
 * LF-100327 — on a wide but SHORT window (a 1366×681 laptop) the notice took
 * 203 px, and under the 450 px hero of the authenticated layout that was the
 * whole first screen: the first row of /notificacoes (the bell's target) sat
 * under it and did not take the click. There, while the categories are
 * closed, text and buttons share one row with tighter padding. Nothing
 * changes on phones or on tall windows. Both decisions keep the same size and
 * prominence (see DECISION_BUTTON).
 */
const COMPACT_WIDE_SHORT =
    '[@media(min-width:1024px)_and_(max-height:800px)]:max-w-none [@media(min-width:1024px)_and_(max-height:800px)]:flex-row [@media(min-width:1024px)_and_(max-height:800px)]:items-center [@media(min-width:1024px)_and_(max-height:800px)]:gap-8 [@media(min-width:1024px)_and_(max-height:800px)]:py-3';
/**
 * Revisão do #392 — na linha compacta o grupo de botões era um item flex que
 * encolhia: a 1024×800 (e a 1366×768) «Rejeitar não essenciais» partia em três
 * linhas (80 px) e «Aceitar todos» em duas (60 px). Os dois botões de decisão
 * deixavam de ter o mesmo tamanho, que é a regra do DECISION_BUTTON. Na forma
 * compacta o grupo não encolhe e os rótulos não partem; quem cede é o texto.
 */
const COMPACT_WIDE_SHORT_ACTIONS =
    '[@media(min-width:1024px)_and_(max-height:800px)]:shrink-0 [@media(min-width:1024px)_and_(max-height:800px)]:whitespace-nowrap';
/** Na mesma forma compacta o texto passa a `text-sm` (o tamanho que já tem no telemóvel), para a linha caber ao lado dos botões inteiros. */
const COMPACT_WIDE_SHORT_TEXT = '[@media(min-width:1024px)_and_(max-height:800px)]:text-sm';
const NOTICE_HEIGHT_VAR = '--lf-cookie-notice-height';

/**
 * LF-100354 — marca o bloco que não pode nascer por baixo do aviso: o
 * formulário de início de sessão inteiro (campos e «Entrar»), a 1.ª
 * notificação. A reserva de espaço acima só dá ao documento a folga para
 * descer; quem decide se o visitante tem de descer é a altura REAL do aviso
 * contra a altura REAL da janela, que nenhum limiar fixo de CSS acompanha (o
 * aviso muda de altura com a largura e com «Personalizar»). Por isso, quando
 * a página aparece com o aviso à vista, desce o mínimo para o bloco marcado
 * ficar acima dele — e nunca mais do que o topo do bloco: onde bloco e aviso
 * não cabem juntos, o topo do bloco (o 1.º campo) fica à vista e o resto
 * alcança-se a deslizar (a reserva garante que dá).
 *
 * Só se desce enquanto o visitante não mexeu na página: ao aparecer, 300 ms
 * depois (a página assenta), a cada página nova do Inertia e quando o próprio
 * aviso muda de altura. Nunca com um campo em foco (o teclado do telemóvel
 * encolhe a janela, e descer tirava o campo da vista), e nunca mais depois de
 * o visitante deslizar, rodar a roda, tocar, clicar ou teclar fora do aviso.
 */
const KEEP_ABOVE_SELECTOR = '[data-lf-keep-above-cookies]';
const KEEP_ABOVE_GAP = 8;
/** O que é escrever: com isto em foco a página não se mexe sozinha. */
const TYPING_SELECTOR = 'input, textarea, select, [contenteditable]:not([contenteditable="false"])';
/** Quanto tempo, depois de a página aparecer, um scroll alheio ainda é o Inertia a repor o topo (e não o visitante). */
const KEEP_ABOVE_SETTLE_MS = 300;
/**
 * LF-100418 (resto da LF-100327) — no telemóvel (< 640 px) o aviso media ~377
 * px a 390×844 e tapava a 1.ª notificação de /notificacoes, mesmo com o herói
 * encolhido (ver `lf-hero-above-cookies` em app.css). Enquanto as categorias
 * estão fechadas, os dois botões de decisão partilham uma linha, numa grelha
 * de duas colunas iguais: a linha estica os dois à mesma altura, por isso
 * continuam com o mesmo tamanho e proeminência (DECISION_BUTTON), mesmo que
 * «Rejeitar não essenciais» parta em duas linhas. «Personalizar» fica por
 * baixo, a toda a largura. O texto e as ligações não mudam.
 */
const COMPACT_PHONE = 'max-sm:gap-3 max-sm:py-4';
const COMPACT_PHONE_ACTIONS = 'max-sm:grid max-sm:grid-cols-2';
const COMPACT_PHONE_TERTIARY = 'max-sm:order-last max-sm:col-span-2';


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
    const panelRef = useRef(null);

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

    // Keeps the reserved strip equal to what is actually rendered — see
    // NOTICE_OPEN_CLASS above for why the strip has to exist at all.
    useEffect(() => {
        const root = document.documentElement;

        const clear = () => {
            root.classList.remove(NOTICE_OPEN_CLASS);
            root.style.removeProperty(NOTICE_HEIGHT_VAR);
        };

        if (!visible) {
            clear();
            return undefined;
        }

        const publish = () => {
            const panel = panelRef.current;

            if (!panel) {
                return;
            }

            root.style.setProperty(
                NOTICE_HEIGHT_VAR,
                `${Math.ceil(panel.getBoundingClientRect().height)}px`,
            );
            root.classList.add(NOTICE_OPEN_CLASS);
        };

        // Desce o mínimo para o elemento marcado ficar acima do aviso, e nunca
        // para lá do topo do elemento (um elemento mais alto que a faixa
        // livre fica com o topo à vista). Só sobe com `reveal` (um envio com
        // erros) e só até o topo do elemento — a mensagem de erro — voltar à
        // vista: noutra altura subir desfazia o scroll que o browser repõe
        // ao voltar atrás.
        let stopped = false;
        let settledAt = 0;
        let ownScrollY = null;

        const keepAbove = (reveal = false, stale = null) => {
            const panel = panelRef.current;
            const target = document.querySelector(KEEP_ABOVE_SELECTOR);
            const focused = document.activeElement;

            // `stale`: o elemento marcado da página que se está a deixar. Se
            // ainda é ele que está no DOM, a página nova ainda não foi pintada.
            if (stopped || !panel || !target || target === stale) {
                return;
            }

            if (focused && !panel.contains(focused) && focused.matches?.(TYPING_SELECTOR)) {
                return;
            }

            const limit = panel.getBoundingClientRect().top - KEEP_ABOVE_GAP;
            const rect = target.getBoundingClientRect();
            const delta =
                reveal && rect.top < KEEP_ABOVE_GAP
                    ? rect.top - KEEP_ABOVE_GAP
                    : Math.min(rect.bottom - limit, rect.top - KEEP_ABOVE_GAP);

            if (delta > 0 || (reveal && delta < 0)) {
                window.scrollBy({ top: delta, behavior: 'instant' });
                ownScrollY = window.scrollY;
            }
        };

        // Uma página nova (a primeira, uma visita do Inertia, um envio com
        // erros) volta a armar a descida. O Inertia repõe o scroll a 0 depois
        // de pintar a página, e isso desfazia a descida acabada de fazer
        // (medido: scrollY 153 → 0 a 800×600): repete-se uma vez depois de a
        // página assentar.
        //
        // Revisão da ronda 3: o Inertia dispara `inertia:navigate` (e
        // `inertia:error`) ANTES de o React pintar a página nova. Descer logo
        // aí media o formulário do login que se estava a deixar e levava a
        // /pagina-inicial a nascer em scrollY 209 (390×664). Depois de uma
        // visita a 1.ª descida espera por duas pinturas, e não conta com o
        // elemento marcado da página anterior se o componente mudou.
        let settle = null;
        let frame = null;
        // A página que já está pintada: o `inertia:navigate` do primeiro
        // carregamento chega muitas vezes DEPOIS de o aviso aparecer, e não é
        // uma mudança de página (sem isto o formulário real passava por
        // «elemento da página anterior» e o login ficava por descer).
        let component = router.page?.component ?? null;
        const arm = ({ reveal = false, afterPaint = false, stale = null } = {}) => {
            stopped = false;
            settledAt = Date.now() + KEEP_ABOVE_SETTLE_MS;
            window.cancelAnimationFrame(frame);
            if (afterPaint) {
                frame = window.requestAnimationFrame(() => {
                    frame = window.requestAnimationFrame(() => keepAbove(reveal, stale));
                });
            } else {
                keepAbove(reveal);
            }
            window.clearTimeout(settle);
            // A repetição também ignora o elemento da página anterior: se o React
            // ainda não pintou a página nova ao fim de 300 ms, não se mede a velha.
            settle = window.setTimeout(() => keepAbove(reveal, stale), KEEP_ABOVE_SETTLE_MS);
        };
        const armOnPage = (event) => {
            const next = event.detail?.page?.component ?? null;
            const stale = next !== component ? document.querySelector(KEEP_ABOVE_SELECTOR) : null;
            component = next;
            arm({ afterPaint: true, stale });
        };
        const armOnErrors = () => arm({ reveal: true, afterPaint: true });

        // O visitante mexeu: a página passa a ser dele. O que se faz dentro
        // do próprio aviso («Personalizar», as categorias) não conta.
        const stop = (event) => {
            if (!panelRef.current?.contains(event.target)) {
                stopped = true;
            }
        };

        // Um scroll que não foi o nosso: depois de a página assentar, é o
        // visitante (barra de deslocamento, uma âncora, a janela a mudar).
        const onScroll = () => {
            if (ownScrollY !== null && Math.abs(window.scrollY - ownScrollY) <= 1) {
                return;
            }

            ownScrollY = null;

            if (Date.now() >= settledAt) {
                stopped = true;
            }
        };

        const INTERACTION_EVENTS = ['wheel', 'touchstart', 'touchmove', 'pointerdown', 'keydown'];

        publish();
        arm();

        // The height is not a constant: the text wraps differently with the
        // width, and "Personalizar" adds the category list. Measure, never
        // assume — a hard-coded strip is wrong on the very first line wrap.
        // Só a mudança do PRÓPRIO aviso volta a descer a página: o corpo e a
        // janela mudam com o teclado e a barra do endereço do telemóvel, e
        // descer aí arrancava o visitante de onde ele estava.
        const observer =
            typeof ResizeObserver === 'undefined'
                ? null
                : new ResizeObserver(() => {
                      publish();
                      keepAbove();
                  });

        if (observer && panelRef.current) {
            observer.observe(panelRef.current);
        }

        // Fallback for browsers without ResizeObserver, where a width change
        // is the common reason the height moves.
        window.addEventListener('resize', publish);
        window.addEventListener('scroll', onScroll, { passive: true });
        document.addEventListener('inertia:navigate', armOnPage);
        // Um envio recusado (palavra-passe errada) volta a pintar o formulário
        // com as mensagens de erro, que o fazem crescer: é o visitante a pedir
        // uma página nova, por isso arma-se como numa visita. Com o campo em
        // foco (enviou com Enter) nada se mexe; sem ele o formulário volta a
        // caber acima do aviso ou, se não cabe, o topo (com a mensagem) volta
        // à vista.
        document.addEventListener('inertia:error', armOnErrors);
        INTERACTION_EVENTS.forEach((type) =>
            window.addEventListener(type, stop, { capture: true, passive: true }),
        );

        return () => {
            window.clearTimeout(settle);
            window.cancelAnimationFrame(frame);
            observer?.disconnect();
            window.removeEventListener('resize', publish);
            window.removeEventListener('scroll', onScroll);
            document.removeEventListener('inertia:navigate', armOnPage);
            document.removeEventListener('inertia:error', armOnErrors);
            INTERACTION_EVENTS.forEach((type) =>
                window.removeEventListener(type, stop, { capture: true }),
            );
            clear();
        };
    }, [visible]);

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
            ref={panelRef}
            role="dialog"
            aria-modal="false"
            aria-labelledby="cookie-consent-title"
            className="fixed inset-x-0 bottom-0 z-[60] border-t border-white/10 bg-neutral-900 text-white shadow-[0_-8px_30px_rgba(0,0,0,0.35)]"
        >
            {/* LF-100258 — no mobile a faixa não pode tapar o formulário:
                altura limitada com scroll interno; escolhas e proeminência
                iguais (ver comentário do DECISION_BUTTON). */}
            {/* LF-100327 — janelas largas e BAIXAS (portátil a 1366×681):
                sem as categorias abertas, texto e botões ficam numa linha só
                e o padding encolhe. Ver COMPACT_WIDE_SHORT. */}
            <div className={`mx-auto flex max-w-6xl flex-col gap-4 px-4 py-5 sm:px-6 sm:py-6 max-h-[62vh] overflow-y-auto sm:max-h-none sm:overflow-visible ${showDetails ? '' : `${COMPACT_WIDE_SHORT} ${COMPACT_PHONE}`}`}>
                <div>
                    <p
                        id="cookie-consent-title"
                        className="text-accent text-xs font-semibold uppercase tracking-wider sm:text-xs"
                    >
                        Cookies
                    </p>
                    <p className={`mt-2 text-sm leading-relaxed text-white/80 sm:text-base ${showDetails ? '' : COMPACT_WIDE_SHORT_TEXT}`}>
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
                                className="mt-1 h-4 w-4 flex-shrink-0 rounded-none border-white/30 opacity-60"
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
                                    className="text-accent focus:ring-accent mt-1 h-4 w-4 flex-shrink-0 cursor-pointer rounded-none border-white/30 bg-transparent"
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

                <div className={`flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-end sm:gap-3 ${showDetails ? '' : `${COMPACT_WIDE_SHORT_ACTIONS} ${COMPACT_PHONE_ACTIONS}`}`}>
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
                            className={`${TERTIARY_BUTTON} ${COMPACT_PHONE_TERTIARY}`}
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
