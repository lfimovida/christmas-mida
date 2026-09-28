import { test as base, expect } from '@playwright/test';
import {
  PUBLIC_URL,
  RoleKey,
  Side,
  authFile,
  baseFor,
  credentials,
  assertSafeTargets,
  WRITE_URL,
} from '../helpers/env';
import { denyOptionalCookies } from '../helpers/cookies.helper';
import { collectPageErrors, PageErrors } from '../helpers/page-errors.helper';
import { retryOnNetworkBlip } from '../helpers/wait.helper';

export interface E2EOptions {
  /**
   * Papel com que o teste corre. Definido por projecto (playwright.config.ts)
   * ou por ficheiro com `test.use({ role: 'consultant' })`. Sem papel = sem
   * sessão.
   */
  role: RoleKey | undefined;
  /**
   * `read` (por omissão): backoffice só-leitura (DEV) — qualquer pedido que
   * não seja GET para o backoffice é BLOQUEADO e falha o teste.
   * `write`: staging sanitizada, contas E2E_WRITE_*. Definido pelo projecto
   * `write-tests` (pasta e2e/regression/write/) — um teste declara que grava
   * estando nessa pasta.
   */
  side: Side;
}

export interface E2EFixtures {
  /** Erros de consola / excepções / 4xx-5xx da própria origem, desde o início do teste. */
  pageErrors: PageErrors;
  /** Pedidos de escrita bloqueados no lado só-leitura (a fixture falha o teste se houver algum). */
  blockedWrites: string[];
}

/**
 * `test` da suite. Em relação ao do Playwright:
 *   - `storageState` vem do papel e do lado; papel sem credenciais no
 *     ambiente = teste SALTADO (não falhado), com a razão no relatório;
 *   - no lado só-leitura com sessão, nenhum POST/PUT/PATCH/DELETE chega ao
 *     backoffice: é abortado e o teste falha no fim, com a lista;
 *   - o aviso de cookies fica respondido com «rejeitar não essenciais» (sem
 *     rastreadores de marketing contra o DEV);
 *   - `pageErrors` recolhe erros desde o primeiro pedido.
 */
export const test = base.extend<E2EFixtures & E2EOptions>({
  role: [undefined, { option: true }],
  side: ['read', { option: true }],

  storageState: async ({ role, side, storageState }, use, testInfo) => {
    assertSafeTargets();
    if (!role) {
      await use(storageState);
      return;
    }
    const url = baseFor(side);
    if (!url) testInfo.skip(true, side === 'write' ? 'E2E_WRITE_URL não definido' : 'E2E_BACKOFFICE_URL não definido');
    if (!credentials(role, side)) {
      const prefix = side === 'write' ? 'E2E_WRITE_' : 'E2E_';
      testInfo.skip(true, `Sem credenciais para o papel «${role}» (${prefix}*_EMAIL/_PASSWORD)`);
    }
    await use(authFile(role, side));
  },

  context: async ({ context }, use) => {
    await denyOptionalCookies(context, [PUBLIC_URL, baseFor('read'), WRITE_URL]);
    await use(context);
  },

  blockedWrites: [
    async ({ page, role, side }, use) => {
      const blocked: string[] = [];
      const backoffice = baseFor('read');
      if (role && side === 'read' && backoffice) {
        const origin = new URL(backoffice).origin;
        await page.route(
          (url) => url.origin === origin,
          async (route) => {
            const req = route.request();
            if (['GET', 'HEAD', 'OPTIONS'].includes(req.method())) {
              await route.fallback();
              return;
            }
            blocked.push(`${req.method()} ${new URL(req.url()).pathname}`);
            await route.abort('blockedbyclient');
          },
        );
      }
      await use(blocked);
      expect(blocked, 'pedidos de escrita no backoffice só-leitura (move o teste para e2e/regression/write/)').toEqual(
        [],
      );
    },
    // Automática: activa em todos os testes, usem-na ou não.
    { auto: true },
  ],

  // Ambiente, não app: numa máquina com Docker a navegação pode falhar com
  // ERR_NETWORK_CHANGED quando um contentor arranca. Só essa falha de rede
  // repete (retryOnNetworkBlip); qualquer outra — incluindo 4xx/5xx — passa
  // tal e qual.
  page: async ({ page }, use) => {
    const original = page.goto.bind(page);
    page.goto = (url: string, options?: Parameters<typeof original>[1]) =>
      retryOnNetworkBlip(() => original(url, options));
    await use(page);
  },

  pageErrors: async ({ page }, use) => {
    await use(collectPageErrors(page));
  },
});

export { expect };
