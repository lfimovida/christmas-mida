import { Page, expect } from '@playwright/test';
import { gotoReady } from '../../helpers/wait.helper';

/** Página de login (/iniciar-sessao). Os campos não têm nome acessível (C1): vão por id. */
export class LoginPage {
  constructor(private readonly page: Page) {}

  readonly email = () => this.page.locator('#email');
  readonly password = () => this.page.locator('#password');
  readonly submit = () => this.page.locator('form button[type="submit"]');
  readonly wrongCredentials = () => this.page.getByText('Utilizador ou password errados.');

  async open(): Promise<void> {
    await gotoReady(this.page, '/iniciar-sessao');
    await expect(this.email()).toBeVisible();
  }

  async login(email: string, password: string): Promise<void> {
    await this.email().fill(email);
    await this.password().fill(password);
    await this.submit().click();
  }

  async expectLoggedIn(): Promise<void> {
    await this.page.waitForURL((u) => !u.pathname.startsWith('/iniciar-sessao'));
    await expect(this.page).toHaveURL(/\/pagina-inicial$/);
  }
}
