import { APIRequestContext, BrowserContext } from '@playwright/test';

/**
 * Guarda do lado só-leitura (backoffice no DEV, um dump de produção).
 *
 * Tudo o que não for GET/HEAD/OPTIONS para a origem do backoffice é
 * BLOQUEADO e anotado em `blocked` (a fixture falha o teste no fim):
 *   - pedidos do browser em QUALQUER página do contexto (context.route —
 *     cobre pop-ups e separadores novos, não só a página inicial);
 *   - pedidos directos pela API do Playwright (`page.request`, que é o
 *     `context.request`, e o `request` do teste): lançam logo.
 */
const SAFE = new Set(['GET', 'HEAD', 'OPTIONS']);

function sameOrigin(url: string, origin: string): boolean {
  try {
    return new URL(url).origin === origin;
  } catch {
    return false;
  }
}

export async function guardReadOnlyContext(context: BrowserContext, backofficeUrl: string, blocked: string[]) {
  const origin = new URL(backofficeUrl).origin;
  await context.route(
    (url) => url.origin === origin,
    async (route) => {
      const req = route.request();
      if (SAFE.has(req.method())) {
        await route.fallback();
      } else {
        blocked.push(`${req.method()} ${new URL(req.url()).pathname}`);
        await route.abort('blockedbyclient');
      }
    },
  );
  guardRequestContext(context.request, origin, blocked);
}

/** Envolve os métodos de escrita de um APIRequestContext (in place). */
export function guardRequestContext(request: APIRequestContext, backofficeUrlOrOrigin: string, blocked: string[]) {
  const origin = new URL(backofficeUrlOrOrigin).origin;
  const target = request as unknown as Record<string, (...args: unknown[]) => Promise<unknown>>;
  const refuse = (method: string, url: string) => {
    blocked.push(`${method} ${url} (APIRequestContext)`);
    throw new Error(`Escrita bloqueada no backoffice só-leitura: ${method} ${url}`);
  };
  for (const method of ['post', 'put', 'patch', 'delete']) {
    const original = target[method].bind(request);
    target[method] = (url: unknown, ...rest: unknown[]) => {
      // URL relativo resolve para o baseURL — que no lado só-leitura é o backoffice.
      const u = String(url);
      if (!/^https?:/i.test(u) || sameOrigin(u, origin)) refuse(method.toUpperCase(), u);
      return original(url, ...rest);
    };
  }
  const originalFetch = target.fetch.bind(request);
  target.fetch = (urlOrRequest: unknown, options?: unknown) => {
    const method = String((options as { method?: string } | undefined)?.method ?? 'GET').toUpperCase();
    const u =
      typeof urlOrRequest === 'string' ? urlOrRequest : String((urlOrRequest as { url?: () => string }).url?.());
    if (!SAFE.has(method) && (!/^https?:/i.test(u) || sameOrigin(u, origin))) refuse(method, u);
    return originalFetch(urlOrRequest, options);
  };
}
