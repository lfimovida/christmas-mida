/**
 * Que toast mostrar a partir do `flash` que o servidor mandou — LF-100242.
 *
 * Vive fora do `Components/toast.jsx` de propósito: ali o ficheiro importa
 * `sonner` e JSX, e a regra ficava por testar. Aqui é uma função pura, e o
 * teste (tests/js/toastFlash.test.mjs) exercita ESTA, não uma cópia.
 *
 * A regra, que já falhou duas vezes em revisão:
 *  - um `flash.warning` NUNCA sai como toast verde — é ele o título, e o texto
 *    de «guardado» desce a subtítulo. Um aviso que se confunde com um sucesso é
 *    um aviso que ninguém lê;
 *  - um `flash.success` ganha sempre ao texto fixo do cliente: é o servidor que
 *    sabe se o processo avançou sozinho de etapa, se recuar à mão desligou o
 *    avanço automático, ou quantos processos passam a usar a checklist que se
 *    acabou de gravar;
 *  - sem flash nenhum, vale o texto do cliente.
 *
 * @param {object|undefined} page objeto que o Inertia passa ao `onSuccess`
 * @param {string} fallback texto do cliente, usado só quando não há flash
 * @returns {{type: 'success'|'warning', message: string, description?: string}}
 */
export function flashToastPayload(page, fallback) {
    const flash = page?.props?.flash || {};

    if (flash.warning) {
        return {
            type: 'warning',
            message: flash.warning,
            description: flash.success || fallback,
        };
    }

    return { type: 'success', message: flash.success || fallback };
}

/**
 * LF-100369 D1 — páginas que desenham o flash no próprio ecrã (caixa verde,
 * aviso fixo). Para estas o toast global não repete o que já está à vista.
 * A chave é o nome do componente Inertia (`page.component`).
 */
export const INLINE_FLASH = Object.freeze({
    'Leads/Index': ['success'],
    'Leads/Show': ['success'],
    'Public/Microsite': ['success'],
    'Public/RealEstatePropertyDocuments': ['success'],
    'Public/SimularCreditoResultados': ['success', 'warning', 'error'],
    'About': ['success'],
    'Admin/CreditSimulatorSettings': ['warning'],
    'Admin/RequiredDocuments': ['warning'],
    // LF-1622 — since the flash also shows after a back() (router `success`),
    // these pages, which draw it in a box, would otherwise get box + toast.
    'Recrutamento': ['success'],
    'Financiamento': ['success'],
    'Academy/Trainee/Contract': ['success'],
    'Academy/Trainee/Quizzes': ['success', 'error'],
    'Admin/DynamicSettings': ['success', 'warning'],
    'Admin/Mida/Sources/Show': ['success', 'error'],
    'Admin/Mida/Sources/Index': ['success'],
    // LF-1656 — os redirects voltam ao MESMO URL (o Inertia não dispara
    // `navigate` e o toast global não sai): as páginas desenham o flash.
    'Accounting/Index': ['success', 'warning', 'error'],
    'Accounting/Month': ['success', 'warning', 'error'],
});

/**
 * LF-100369 D1 — o que o toast GLOBAL mostra depois de cada navegação.
 *
 * Porquê: 30 grupos de rotas (RoleMiddleware) e 20 redirecionamentos da
 * Academia mandam o utilizador para a página inicial com `flash.error`, e
 * nenhum layout o desenhava — o «não tem permissão» nunca se via. O mesmo para
 * os ~200 `->with('success')` em páginas que não o liam.
 *
 * Regras:
 *  - `error` sai sempre (salvo páginas que o desenham elas próprias);
 *  - `warning`/`success` seguem `flashToastPayload`: o aviso é o título e o
 *    «guardado» desce a descrição — nunca dois toasts para a mesma resposta;
 *  - cada toast leva um `id` derivado do tipo e do texto: as páginas que já
 *    faziam `handleToast` com o mesmo flash não o duplicam (o sonner troca o
 *    toast com o mesmo id em vez de empilhar outro).
 *
 * @returns {Array<{type: string, message: string, description?: string, id: string}>}
 */
export function globalFlashToasts(page) {
    const flash = page?.props?.flash || {};
    const inline = INLINE_FLASH[page?.component] || [];
    const out = [];

    if (flash.error && !inline.includes('error')) {
        out.push({ type: 'error', message: flash.error });
    }

    const wantWarning = flash.warning && !inline.includes('warning');
    const wantSuccess = flash.success && !inline.includes('success');
    if (wantWarning || wantSuccess) {
        const payload = flashToastPayload(
            { props: { flash: { warning: wantWarning ? flash.warning : null, success: wantSuccess ? flash.success : null } } },
            undefined,
        );
        if (payload.message) out.push(payload);
    }

    return out.map((t) => ({ ...t, id: toastId(t) }));
}

/** Id estável de um toast: o mesmo tipo com o mesmo texto é o mesmo toast. */
export function toastId({ type, message }) {
    return `${type}:${message}`;
}

/**
 * LF-100848 — quanto tempo um toast fica no ecrã. Pura; o `renderToast` do
 * Components/toast.jsx aplica-a a TODOS os toasts (globais e das páginas).
 *
 * Porquê: o <Toaster /> não define `duration`, e o sonner fecha tudo aos 4 s.
 * Os avisos do servidor chegam a ~250 caracteres e acabam com o que fazer
 * («Verifique as Definições de Email e avise o cliente»); no telemóvel não há
 * rato a pausar o toast, e o aviso sumia antes de ser lido.
 *
 * Regras:
 *  - quem passa `duration` decide (incluindo `Infinity`);
 *  - com um botão de ação (`action`) o toast fica até ser fechado;
 *  - `warning` e `error`: ~70 ms por caractere (título + descrição), entre
 *    6 s e 20 s, sempre com botão de fechar;
 *  - `success` e `info` ficam como estavam (4 s do sonner).
 *
 * @returns {{duration?: number, closeButton?: boolean}}
 */
export const TOAST_MIN_MS = 6000;
export const TOAST_MAX_MS = 20000;
export const TOAST_MS_PER_CHAR = 70;

export function toastTiming({ type, message, description, action, duration, closeButton } = {}) {
    if (duration !== undefined && duration !== null) {
        return { duration, closeButton };
    }
    if (action) {
        return { duration: Infinity, closeButton: closeButton ?? true };
    }
    if (type !== 'warning' && type !== 'error') {
        return { duration: undefined, closeButton };
    }
    const chars = [message, description]
        .filter((t) => typeof t === 'string')
        .reduce((n, t) => n + t.trim().length, 0);
    const ms = Math.min(TOAST_MAX_MS, Math.max(TOAST_MIN_MS, chars * TOAST_MS_PER_CHAR));
    return { duration: ms, closeButton: closeButton ?? true };
}
