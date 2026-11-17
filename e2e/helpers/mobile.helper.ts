import { Page, expect } from '@playwright/test';
import { accountMenuTrigger } from '../fixtures/pages/account-menu.page';

/**
 * Ajudantes para o projecto `mobile` (390×844, toque). O backoffice troca de
 * cabeçalho abaixo de `sm` (640 px): o bloco `sm:hidden` tem o seu próprio
 * menu da conta; o site público usa o mesmo layout, só mais estreito.
 */

/** A página não faz scroll horizontal (nada mais largo do que o ecrã). */
export async function expectNoHorizontalScroll(page: Page): Promise<void> {
  const { scrollWidth, clientWidth } = await page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    clientWidth: document.documentElement.clientWidth,
  }));
  expect(clientWidth).toBeGreaterThan(0);
  expect(scrollWidth, 'largura do documento vs ecrã').toBeLessThanOrEqual(clientWidth);
}

/** Tamanho de letra (px) calculado de um elemento. */
export async function fontSizePx(page: Page, selector: string): Promise<number> {
  return page
    .locator(selector)
    .first()
    .evaluate((el) => parseFloat(getComputedStyle(el).fontSize));
}

/** Abre o menu da conta no cabeçalho móvel do backoffice, com toque. */
export async function tapMobileAccountMenu(page: Page): Promise<void> {
  const trigger = accountMenuTrigger(page);
  await expect(trigger).toHaveCount(1);
  await trigger.tap();
  await expect(page.getByRole('button', { name: 'Terminar Sessão' })).toBeVisible();
}
