import { Page, expect } from '@playwright/test';

/**
 * Espera até a página Inertia estar pronta a usar:
 *   1. `domcontentloaded`;
 *   2. o React montou alguma coisa dentro de `#app` (o Blade só entrega
 *      `<div id="app" data-page=…>` vazio);
 *   3. a barra de progresso do Inertia (NProgress, `#nprogress`) desapareceu —
 *      numa visita Inertia é o sinal de «pedido terminado».
 *
 * NÃO usar `networkidle`: o backoffice faz polling (notificações, Mida) e
 * a página pública carrega vídeo; `networkidle` nunca chega ou chega tarde.
 */
export async function waitForInertiaReady(page: Page, timeout = 60_000): Promise<void> {
  await page.waitForLoadState('domcontentloaded', { timeout });
  await expect(page.locator('#app > *').first()).toBeAttached({ timeout });
  await expect(page.locator('#nprogress')).toHaveCount(0, { timeout });
}

/** Componente Inertia da página actual (ex.: «Simulate/Index»), lido do `data-page`. */
export async function inertiaComponent(page: Page): Promise<string | null> {
  return page.evaluate(() => {
    // Depois de uma visita Inertia o `data-page` do HTML fica desactualizado;
    // a página corrente vive em history.state.page.
    const fromHistory = (window.history.state as { page?: { component?: string } } | null)?.page?.component;
    if (fromHistory) return fromHistory;
    const el = document.getElementById('app');
    const raw = el?.getAttribute('data-page');
    if (raw) {
      try {
        return JSON.parse(raw).component ?? null;
      } catch {
        return null;
      }
    }
    return null;
  });
}

/**
 * Navega e espera pelo Inertia. Devolve a resposta do documento para quem
 * quiser afirmar o código HTTP.
 */
/**
 * Falha de REDE da máquina de testes, não da app: ERR_NETWORK_CHANGED, ou a
 * navegação trocada pela página de erro do Chromium que ele provoca. Nunca um
 * 4xx/5xx (esses chegam como resposta, não como excepção).
 */
export function isNetworkBlip(err: unknown): boolean {
  const msg = (err as Error)?.message ?? '';
  return /ERR_NETWORK_CHANGED|interrupted by another navigation to "chrome-error:\/\/chromewebdata\/"/.test(msg);
}

/** Repete `fn` (até 4×, com pausa crescente) só quando a falha é de rede da máquina. */
export async function retryOnNetworkBlip<T>(fn: () => Promise<T>): Promise<T> {
  for (let attempt = 1; ; attempt++) {
    try {
      return await fn();
    } catch (err) {
      if (attempt >= 4 || !isNetworkBlip(err)) throw err;
      await new Promise((r) => setTimeout(r, 2_000 * attempt));
    }
  }
}

export async function gotoReady(page: Page, url: string, timeout = 60_000) {
  // Numa máquina com Docker o Chromium cancela pedidos com
  // ERR_NETWORK_CHANGED quando as interfaces de rede mudam; se for o bundle
  // da app, a página fica em branco. Só nesse caso (falha de REDE de um
  // recurso da própria origem, nunca um 4xx/5xx) recarrega-se, até 2 vezes.
  let networkChanged = false;
  const onFailed = (req: import('@playwright/test').Request) => {
    if (/ERR_NETWORK_CHANGED/.test(req.failure()?.errorText ?? '') && sameOrigin(req.url(), page.url())) {
      networkChanged = true;
    }
  };
  page.on('requestfailed', onFailed);
  try {
    let response = await retryOnNetworkBlip(() => page.goto(url, { waitUntil: 'load', timeout }));
    for (let i = 0; i < 2 && networkChanged; i++) {
      networkChanged = false;
      response = await retryOnNetworkBlip(() => page.reload({ waitUntil: 'load', timeout }));
    }
    await waitForInertiaReady(page, timeout);
    return response;
  } finally {
    page.off('requestfailed', onFailed);
  }
}

function sameOrigin(a: string, b: string): boolean {
  try {
    return new URL(a).origin === new URL(b).origin;
  } catch {
    return false;
  }
}

/** Espera pela conclusão de uma visita Inertia disparada por um clique. */
export async function clickAndWaitForVisit(page: Page, click: () => Promise<void>, timeout = 60_000) {
  const visit = page.waitForResponse(
    (r) => r.request().headers()['x-inertia'] === 'true' && r.request().resourceType() !== 'image',
    { timeout },
  );
  await click();
  const response = await visit;
  await waitForInertiaReady(page, timeout);
  return response;
}
