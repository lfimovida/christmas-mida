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
import { guardReadOnlyContext, guardRequestContext } from '../helpers/read-guard';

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
    // O lado é do PROJECTO (write-tests = escrita, o resto = só-leitura): um
    // `test.use({ side })` num ficheiro não o pode trocar — era a forma de
    // desligar a guarda sem mudar de pasta (revisão A, M1).
    const projectSide = (testInfo.project.use as { side?: Side }).side ?? 'read';
    if (side !== projectSide) {
      throw new Error(
        `side «${side}» ≠ lado do projecto «${projectSide}»: um teste que grava vive em e2e/regression/write/`,
      );
    }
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

  blockedWrites: [
    async ({}, use) => {
      const blocked: string[] = [];
      await use(blocked);
      expect(blocked, 'pedidos de escrita no backoffice só-leitura (move o teste para e2e/regression/write/)').toEqual(
        [],
      );
    },
    // Automática: activa em todos os testes, usem-na ou não.
    { auto: true },
  ],

  context: async ({ context, role, side, blockedWrites }, use) => {
    // Só as origens deste lado: um contexto de escrita não leva nada do DEV
    // (nem o nome do host) para os vestígios da staging.
    await denyOptionalCookies(context, side === 'write' ? [WRITE_URL] : [PUBLIC_URL, baseFor('read')]);
    const backoffice = baseFor('read');
    if (role && side === 'read' && backoffice) {
      await guardReadOnlyContext(context, backoffice, blockedWrites);
    }
    await use(context);
  },

  request: async ({ request, role, side, blockedWrites }, use) => {
    const backoffice = baseFor('read');
    if (role && side === 'read' && backoffice) guardRequestContext(request, backoffice, blockedWrites);
    await use(request);
  },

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
