import { Page, expect } from '@playwright/test';

/**
 * Ruído conhecido e já registado noutro sítio. Cada entrada tem o id do
 * problema (lista LF-100369 / KNOWN-BUGS.md): quando o problema for corrigido,
 * APAGA a entrada — a suite passa a apanhá-lo se voltar.
 */
export const KNOWN_NOISE: { id: string; pattern: RegExp; why: string }[] = [
  {
    id: 'G10',
    pattern: /fonts\.cdnfonts\.com|ERR_BLOCKED_BY_RESPONSE\.NotSameOrigin/,
    why: 'ligação partida à fonte cdnfonts (403 em todas as páginas)',
  },
  {
    id: 'H5',
    // Só 404, e só as imagens da página inicial (revisão B, F9): um 500 ou
    // uma foto de casa/perfil partida não fica escondido.
    pattern: /(HTTP 404 GET \S*|status of 404 \(\) @ \S*)\/storage\/homepage\/[^ ]+\.(png|jpe?g|webp|svg)/i,
    why: 'imagens da página inicial do backoffice dão 404 em dev e staging',
  },
  {
    id: 'H5-bancos',
    // Mesma família de H5: os logótipos dos bancos (storage/bancos) não vêm
    // no dump da staging. Só 404, só esse caminho — escondido pelo H5 largo
    // até à revisão B (F9).
    pattern: /(HTTP 404 GET \S*|status of 404 \(\) @ \S*)\/storage\/bancos\/[^ ]+\.(png|jpe?g|webp|svg)/i,
    why: 'logótipos dos bancos em /bancos-mutuantes não existem na staging (ficheiros não copiados)',
  },
  {
    id: 'H5-academia',
    pattern: /\/academia\/modulos\/videos\/\d+/,
    why: 'vídeos dos módulos da academia não existem na staging (ficheiros não copiados do dump; mesma família de H5)',
  },
  {
    // Ambiente, não app: o Chromium cancela pedidos em curso quando as
    // interfaces de rede da máquina mudam (num servidor com Docker isso
    // acontece sempre que um contentor arranca). Só pedidos de recursos —
    // uma navegação que falhe assim rebenta o `goto` na mesma.
    id: 'env-network',
    pattern: /net::ERR_NETWORK_CHANGED/,
    why: 'interfaces de rede da máquina de testes a mudar (Docker)',
  },
  {
    // O navegador aborta o vídeo da página inicial quando se muda de página;
    // não é um erro da app.
    id: 'media-abort',
    pattern: /\.mp4(\?|$| )/,
    why: 'vídeo interrompido pela navegação',
  },
];

export interface PageErrors {
  console: string[];
  pageErrors: string[];
  http: string[];
  all(): string[];
}

function isNoise(text: string): boolean {
  return KNOWN_NOISE.some((n) => n.pattern.test(text));
}

/**
 * Começa a recolher erros da página: `console.error`, excepções não apanhadas
 * e respostas 4xx/5xx da PRÓPRIA origem (pedidos a terceiros ficam de fora —
 * Google, Meta, fontes — a não ser que falhem com erro de consola).
 *
 * Chamar ANTES de `goto`.
 */
export function collectPageErrors(page: Page, opts: { allowStatus?: number[] } = {}): PageErrors {
  const out: PageErrors = {
    console: [],
    pageErrors: [],
    http: [],
    all() {
      return [...this.console, ...this.pageErrors, ...this.http];
    },
  };
  const allow = new Set(opts.allowStatus ?? []);
  // Recursos que o Chromium perdeu por ERR_NETWORK_CHANGED (rede da máquina,
  // ver `env-network`): um import dinâmico que falhe por isso também é
  // ambiente, não app — mas SÓ se o URL que falhou for exactamente esse.
  const networkLost = new Set<string>();
  page.on('requestfailed', (req) => {
    if (/ERR_NETWORK_CHANGED/.test(req.failure()?.errorText ?? '')) networkLost.add(req.url());
  });

  page.on('console', (msg) => {
    if (msg.type() !== 'error') return;
    const text = `${msg.text()} @ ${msg.location()?.url ?? ''}`;
    if (!isNoise(text)) out.console.push(text.slice(0, 300));
  });
  page.on('pageerror', (err) => {
    const lost = [...networkLost].some((u) => err.message.includes(u));
    if (!lost) out.pageErrors.push(`${err.name}: ${err.message}`.slice(0, 300));
  });
  page.on('response', (res) => {
    const status = res.status();
    if (status < 400 || allow.has(status)) return;
    let sameOrigin = false;
    try {
      sameOrigin = new URL(res.url()).origin === new URL(page.url()).origin;
    } catch {
      sameOrigin = false;
    }
    if (!sameOrigin) return;
    const text = `HTTP ${status} ${res.request().method()} ${res.url()}`;
    if (!isNoise(text)) out.http.push(text.slice(0, 300));
  });
  return out;
}

export function expectNoPageErrors(errors: PageErrors, context = ''): void {
  expect(errors.all(), `Erros na página ${context}`.trim()).toEqual([]);
}
