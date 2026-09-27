import { test as base, expect } from '@playwright/test';
import { BACKOFFICE_URL, PUBLIC_URL, RoleKey, authFile, credentials, assertNotDevBackoffice } from '../helpers/env';
import { denyOptionalCookies } from '../helpers/cookies.helper';
import { collectPageErrors, PageErrors } from '../helpers/page-errors.helper';

export interface E2EOptions {
  /**
   * Papel com que o teste corre. Definido por projecto (playwright.config.ts)
   * ou por ficheiro com `test.use({ role: 'consultant' })`. Sem papel = sem
   * sessão.
   */
  role: RoleKey | undefined;
}

export interface E2EFixtures {
  /** Erros de consola / excepções / 4xx-5xx da própria origem, desde o início do teste. */
  pageErrors: PageErrors;
}

/**
 * `test` da suite. Em relação ao do Playwright:
 *   - `storageState` vem do papel; papel sem credenciais no ambiente =
 *     teste SALTADO (não falhado), com a razão no relatório;
 *   - o aviso de cookies fica respondido com «rejeitar não essenciais» (sem
 *     rastreadores de marketing contra o DEV);
 *   - `pageErrors` recolhe erros desde o primeiro pedido.
 */
export const test = base.extend<E2EFixtures & E2EOptions>({
  role: [undefined, { option: true }],

  storageState: async ({ role, storageState }, use, testInfo) => {
    if (!role) {
      await use(storageState);
      return;
    }
    if (!BACKOFFICE_URL) testInfo.skip(true, 'E2E_BACKOFFICE_URL não definido');
    assertNotDevBackoffice();
    if (!credentials(role)) testInfo.skip(true, `Sem credenciais para o papel «${role}» (E2E_*_EMAIL/_PASSWORD)`);
    await use(authFile(role));
  },

  context: async ({ context }, use) => {
    await denyOptionalCookies(context, [PUBLIC_URL, BACKOFFICE_URL]);
    await use(context);
  },

  pageErrors: async ({ page }, use) => {
    await use(collectPageErrors(page));
  },
});

export { expect };

/** Salta o teste quando o backoffice (staging) não está configurado. */
export function requireBackoffice(): void {
  test.skip(!BACKOFFICE_URL, 'E2E_BACKOFFICE_URL não definido');
  assertNotDevBackoffice();
}
