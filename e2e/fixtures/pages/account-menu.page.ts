import { Locator, Page, expect } from '@playwright/test';

/**
 * Menu da conta no cabeçalho (Notificações, Perfil, Terminar Sessão).
 *
 * Desde o LF-100369 B2 o gatilho é um `<button>` «Menu da conta» de 44×44
 * (Dropdown.Trigger). O cabeçalho desenha dois (móvel e ecrã largo); só um
 * está visível.
 */
export class AccountMenu {
  constructor(private readonly page: Page) {}

  trigger(): Locator {
    return accountMenuTrigger(this.page);
  }

  logoutItem(): Locator {
    return this.page.getByRole('button', { name: 'Terminar Sessão' });
  }

  async openWithMouse(): Promise<void> {
    await expect(this.trigger()).toHaveCount(1);
    await this.trigger().click();
    await expect(this.logoutItem()).toBeVisible();
  }
}

/** O gatilho visível do menu da conta. */
export function accountMenuTrigger(page: Page): Locator {
  return page.getByRole('button', { name: 'Menu da conta', exact: true }).locator('visible=true');
}
