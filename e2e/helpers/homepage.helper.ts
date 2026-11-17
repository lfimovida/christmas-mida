import { Page, expect } from '@playwright/test';

/** Cada pop-up da página inicial: o título (`aria-labelledby`) e o prop que o alimenta. */
const POPUPS = [
  { title: 'at-risk-popup-title', prop: 'atRiskPolicies' },
  { title: 'birthday-popup-title', prop: 'birthdaysToday' },
];

/**
 * Fecha os pop-ups da página inicial do backoffice (aniversários de clientes,
 * apólices em risco). Aparecem ou não conforme os dados do dia — por isso é o
 * único sítio da suite com um «se existir»: nada a afirmar sobre eles aqui,
 * só tirá-los da frente. Não tocar no simulador DEV de pop-ups.
 *
 * Desde o LF-100369 B4 os dois são o Modal partilhado (Headless UI):
 * `role="dialog"` com o nome do título (`aria-labelledby`). Antes eram um
 * `div.fixed.inset-0.bg-black/70`: esse localizador deixou de casar e o pop-up
 * ficava por cima do cabeçalho (o clique no menu da conta caía no fundo escuro).
 *
 * O Modal abre DEPOIS da página (portal + transição): contar os diálogos logo
 * a seguir ao load dava 0 e o pop-up abria a seguir. Por isso lê-se o prop da
 * página Inertia (history.state): com apólices/aniversários espera-se, no
 * máximo 5 s, que o pop-up abra — pode não abrir, se já foi fechado hoje
 * (localStorage). Em cada pop-up um só botão o fecha todo: «Fechar tudo» na
 * lista, «Fechar» quando há um só cliente.
 */
export async function dismissHomepagePopups(page: Page): Promise<void> {
  const props = await page.evaluate(() => {
    const state = window.history.state as { props?: Record<string, unknown> } | null;
    return state?.props ?? null;
  });
  for (const { title, prop } of POPUPS) {
    const popup = page.locator(`[role="dialog"][aria-labelledby="${title}"]`);
    const data = props?.[prop];
    const expected = Array.isArray(data) ? data.length > 0 : props === null;
    if (!expected && (await popup.count()) === 0) continue;
    const opened = await popup.waitFor({ state: 'visible', timeout: 5_000 }).then(
      () => true,
      () => false,
    );
    if (!opened) continue;
    const closeAll = popup.getByRole('button', { name: 'Fechar tudo' });
    if ((await closeAll.count()) > 0) {
      await closeAll.click();
    } else {
      await popup.getByRole('button', { name: 'Fechar', exact: true }).click();
    }
    await expect(popup).toHaveCount(0);
  }
}
