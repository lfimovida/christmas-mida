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
 * O papel é recusado em `path` com a forma que a guarda desse caminho produz
 * (`shape`: 403, 404, ou o destino do redireccionamento — ver REFUSAL_SHAPE em
 * smoke/access.ts). Nunca aceita ir parar ao /iniciar-sessao: isso é sessão
 * perdida, não guarda (revisão B do #425, F4). No fim prova que a sessão
 * continua viva (/perfil responde 200 sem redireccionar).
 */
export async function expectRefused(page: Page, path: string, shape: string | undefined): Promise<void> {
  expect(shape, `forma da recusa de ${path} por medir (acrescenta a REFUSAL_SHAPE)`).toBeDefined();
  const response = await retryOnNetworkBlip(() => page.goto(path, { waitUntil: 'domcontentloaded' }));
  const status = response?.status() ?? 0;
  const finalPath = new URL(page.url()).pathname;
  expect(finalPath, `${path}: foi parar ao login — sessão perdida, não é recusa`).not.toBe('/iniciar-sessao');
  if (shape === '403' || shape === '404') {
    expect(status, `${path} devia responder ${shape}`).toBe(Number(shape));
  } else if (shape?.endsWith('+erro')) {
    // RoleMiddleware (LF-100414): redirecciona para a página inicial COM o
    // erro de permissão. Exigem-se as duas coisas.
    const destination = shape.slice(0, -'+erro'.length);
    expect(status, `resposta a ${path}`).toBe(200);
    expect(finalPath, `${path} devia redireccionar para ${destination}`).toBe(destination);
    const refused = await page.request.get(path, { maxRedirects: 0 });
    expect(refused.status(), `${path} devia responder com um redireccionamento`).toBe(302);
    const location = new URL(refused.headers()['location'] ?? '', page.url()).pathname;
    expect(location, `${path} devia redireccionar para ${destination}`).toBe(destination);
    // O flash com o erro não se lê aqui: os testes do mesmo papel partilham a
    // sessão (storageState) e um pedido paralelo consome-o entre o 302 e a
    // página inicial (2 vermelhos em 69 na staging, mesmo com 5 tentativas).
    // Uma sessão só deste teste exigia um login (POST) fora de
    // regression/write/, que a auditoria proíbe. O flash afirma-se no PHP
    // (SettingsPagesRoleRefusalTest). Aqui fica a assinatura do
    // RoleMiddleware: 302 para o destino no HTML E 403 no JSON — as outras
    // guardas que mandam para a página inicial respondem 302 também ao JSON.
    // (A mensagem do 403 é a genérica de qualquer 403; o que conta é o par.)
    const asJson = await page.request.get(path, { maxRedirects: 0, headers: { Accept: 'application/json' } });
    expect(asJson.status(), `${path} (JSON) devia ser recusado com 403`).toBe(403);
    const body = (await asJson.json().catch(() => ({}))) as { message?: string };
    expect(body.message ?? '', `${path}: a recusa tem de trazer o erro de permissão`).toMatch(/^Não tem permissão/);
  } else {
    expect(status, `resposta a ${path}`).toBe(200);
    expect(finalPath, `${path} devia redireccionar para ${shape}`).toBe(shape);
  }
  await expect(page.locator('body')).not.toBeEmpty();
  const alive = await page.request.get('/perfil', { maxRedirects: 0 });
  expect(alive.status(), 'a sessão continua viva depois da recusa').toBe(200);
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

/** Botões das secções da página inicial (ResponsibilitiesContainer). */
const HOMEPAGE_SECTIONS = [
  'Área Administrativa',
  'Área Comercial',
  'Área da Academia',
  'Área de Marketing',
  'Gestão de Crédito',
  'Gestão Imobiliário',
  'Gestão Financeira',
  'Geral',
];

/**
 * Todos os destinos que a página inicial oferece (revisão B do #425, F2):
 *   - links `<a href>` internos;
 *   - cartões que são `<div onClick={() => router.visit(…)}>` (sem link): cada
 *     um é clicado e a visita Inertia é CAPTURADA e cancelada no evento
 *     `inertia:before` — nada navega, nada é pedido ao servidor;
 *   - as secções fechadas (CEO, Diretor de Operações, Coordenadores): cada
 *     botão de secção é aberto antes de recolher.
 * A página tem de estar aberta e sem pop-ups.
 */
export async function homepageTargets(page: Page): Promise<string[]> {
  await page.evaluate(() => {
    const w = window as unknown as { __e2eVisits: string[] };
    w.__e2eVisits = [];
    document.addEventListener('inertia:before', (event) => {
      const detail = (event as CustomEvent).detail as { visit: { url: URL } };
      w.__e2eVisits.push(detail.visit.url.pathname);
      event.preventDefault();
    });
  });

  const found = new Set<string>(await internalLinks(page));
  const collectClickable = async () => {
    // Clica, no próprio browser, cada elemento clicável que não é nem está
    // dentro de um link/botão; as visitas ficam em __e2eVisits (canceladas).
    await page.evaluate(() => {
      const cards = [...document.querySelectorAll<HTMLElement>('main [class*="cursor-pointer"]')].filter(
        (el) => !el.closest('a, button') && !el.querySelector('a') && el.offsetParent !== null,
      );
      for (const el of cards) el.click();
    });
    for (const p of await page.evaluate(() => (window as unknown as { __e2eVisits: string[] }).__e2eVisits)) {
      found.add(p);
    }
    for (const l of await internalLinks(page)) found.add(l);
  };

  await collectClickable();
  for (const title of HOMEPAGE_SECTIONS) {
    const button = page.getByRole('button', { name: title, exact: true });
    if ((await button.count()) === 0) continue;
    await button.click();
    await collectClickable();
  }
  return [...found].sort();
}
