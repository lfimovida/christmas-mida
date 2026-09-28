import { Page, expect } from '@playwright/test';
import { gotoReady, inertiaComponent, retryOnNetworkBlip } from './wait.helper';
import { PageErrors, expectNoPageErrors } from './page-errors.helper';

/**
 * Smoke de uma página: abre, espera pelo Inertia e exige
 *   - resposta 200 do documento;
 *   - ficou na morada pedida, ou na `expectedPath` (sem ir parar ao login,
 *     a «em breve» ou a outra página);
 *   - um componente Inertia desenhado com texto visível;
 *   - zero erros de consola / excepções / 4xx-5xx da própria origem.
 */
export async function expectPageLoads(
  page: Page,
  errors: PageErrors,
  path: string,
  expectedPath = path.split('?')[0],
): Promise<void> {
  const response = await gotoReady(page, path);
  expect(response?.status(), `estado HTTP de ${path}`).toBe(200);
  expect(new URL(page.url()).pathname, `redireccionado a partir de ${path}`).toBe(expectedPath);
  expect(await inertiaComponent(page), `componente Inertia de ${path}`).toBeTruthy();
  await expect(page.locator('#app')).not.toBeEmpty();
  await expect(page.locator('body')).not.toContainText(/Server Error|Whoops|Something went wrong/i);
  expectNoPageErrors(errors, path);
}

/**
 * O papel é recusado em `path`: 403/404, ou redireccionado para fora da
 * morada. Âncora positiva primeiro: houve resposta do servidor e desenhou-se
 * alguma coisa (página de erro ou a página para onde foi mandado) — um 500
 * ou um ecrã em branco NÃO contam como recusa.
 */
export async function expectRefused(page: Page, path: string): Promise<void> {
  const response = await retryOnNetworkBlip(() => page.goto(path, { waitUntil: 'domcontentloaded' }));
  const status = response?.status() ?? 0;
  expect(status, `resposta a ${path}`).toBeGreaterThanOrEqual(200);
  expect(status, `${path} não pode rebentar`).toBeLessThan(500);
  await expect(page.locator('body')).not.toBeEmpty();

  const finalPath = new URL(page.url()).pathname;
  const refused = status === 403 || status === 404 || finalPath !== path;
  expect(refused, `${path} devia ser recusado (HTTP ${status}, ficou em ${finalPath})`).toBe(true);
}

/** Links internos (pathname) da página actual. */
export async function internalLinks(page: Page): Promise<string[]> {
  return page.evaluate(() => [
    ...new Set(
      [...document.querySelectorAll<HTMLAnchorElement>('a[href]')]
        .filter((a) => a.origin === window.location.origin)
        .map((a) => a.pathname),
    ),
  ]);
}
