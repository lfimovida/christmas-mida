import { Locator, Page, expect } from '@playwright/test';

/**
 * Menu da conta no cabeçalho (Notificações, Perfil, Terminar Sessão).
 *
 * B2: o gatilho é um `<div>` com um ícone de 24×24, sem nome nem papel de
 * botão — só abre com o rato. Enquanto B2 não for corrigido o localizador
 * vai pelo ícone; depois passa a `getByRole('button', { name: … })`.
 */
export class AccountMenu {
  constructor(private readonly page: Page) {}

  trigger(): Locator {
    // O ícone do menu vem logo a seguir ao sino das notificações (as setas
    // do carrossel de notícias também são SVG clicáveis no cabeçalho).
    return this.page.locator('header a[href$="/notificacoes"] + div svg').locator('visible=true');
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
