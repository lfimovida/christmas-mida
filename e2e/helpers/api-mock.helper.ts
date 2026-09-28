import { Page } from '@playwright/test';

/**
 * `fallback()` e não `continue()`: uma rota de página com `continue()` passava
 * à frente da guarda só-leitura do contexto (revisão C, L6).
 *
 * Interceptar pedidos para provar estados de erro e de espera sem depender
 * do servidor. Registar ANTES da acção que dispara o pedido.
 */

/** Responde com o estado HTTP dado (corpo JSON no formato dos controladores Laravel). */
export async function mockApiError(
  page: Page,
  urlPattern: string | RegExp,
  status: 401 | 403 | 404 | 419 | 422 | 429 | 500 | 503,
  body: Record<string, unknown> = { success: false, message: `Erro simulado ${status}` },
  opts: { method?: string } = {},
): Promise<void> {
  await page.route(urlPattern, async (route) => {
    if (opts.method && route.request().method() !== opts.method.toUpperCase()) {
      await route.fallback();
      return;
    }
    await route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) });
  });
}

/** Atrasa a resposta real `delayMs` ms (para ver o estado «a carregar»). */
export async function mockApiSlow(
  page: Page,
  urlPattern: string | RegExp,
  delayMs: number,
  opts: { method?: string } = {},
): Promise<void> {
  await page.route(urlPattern, async (route) => {
    if (!opts.method || route.request().method() === opts.method.toUpperCase()) {
      await new Promise((r) => setTimeout(r, delayMs));
    }
    await route.fallback();
  });
}

/** Corta a rede para o padrão dado (simula estar offline só para esse pedido). */
export async function mockNetworkFailure(page: Page, urlPattern: string | RegExp): Promise<void> {
  await page.route(urlPattern, (route) => route.abort('internetdisconnected'));
}
