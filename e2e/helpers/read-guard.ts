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

// Compara por HOSTNAME, não por origem: `http://` no host do backoffice (que
// o Traefik redirecciona com 307, mantendo o método) também é apanhado
// (revisão C do #425, M1).
function sameHost(url: string, host: string): boolean {
  try {
    return new URL(url).hostname === host;
  } catch {
    return false;
  }
}

export async function guardReadOnlyContext(context: BrowserContext, backofficeUrl: string, blocked: string[]) {
  const host = new URL(backofficeUrl).hostname;
  await context.route(
    (url) => url.hostname === host,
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
  guardRequestContext(context.request, backofficeUrl, blocked);
}

/** Envolve os métodos de escrita de um APIRequestContext (in place). */
export function guardRequestContext(request: APIRequestContext, backofficeUrlOrOrigin: string, blocked: string[]) {
  const host = new URL(backofficeUrlOrOrigin).hostname;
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
      if (!/^https?:/i.test(u) || sameHost(u, host)) refuse(method.toUpperCase(), u);
      return original(url, ...rest);
    };
  }
  const originalFetch = target.fetch.bind(request);
  target.fetch = (urlOrRequest: unknown, options?: unknown) => {
    // Um Request capturado traz o SEU método: `fetch(pedidoPOST)` sem
    // options.method reenvia um POST (revisão C, M2).
    const captured = typeof urlOrRequest === 'string' ? null : (urlOrRequest as { url(): string; method(): string });
    const method = String(
      (options as { method?: string } | undefined)?.method ?? (captured ? captured.method() : 'GET'),
    ).toUpperCase();
    const u = captured ? captured.url() : String(urlOrRequest);
    if (!SAFE.has(method) && (!/^https?:/i.test(u) || sameHost(u, host))) refuse(method, u);
    return originalFetch(urlOrRequest, options);
  };
}
