import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoA11yViolations } from '../../helpers/a11y.helper';

// Acessibilidade (axe-core, WCAG 2.1 AA) das páginas públicas de entrada.
// As regras já partidas e registadas (KNOWN-BUGS.md) ficam desligadas COM o
// id ao lado; cada uma tem um `test.fail` próprio: corre sempre e PASSA
// enquanto o problema existir; quando for corrigido fica VERMELHO («expected to
// fail, but passed») — nessa altura troca por `test` e tira a regra daqui.
const KNOWN_RULES: Record<string, string> = {
  'color-contrast': 'A1/A2',
  'link-in-text-block': 'A2',
  'link-name': 'C3',
  label: 'C1',
};

const PAGES = ['/inicio', '/simular', '/simular-credito', '/financiamento', '/iniciar-sessao', '/recuperar-password'];

test.describe('acessibilidade — site público', () => {
  for (const path of PAGES) {
    test(`${path}: sem violações WCAG 2.1 AA além das conhecidas`, async ({ page }) => {
      await gotoReady(page, path);
      await expect(page.locator('#app')).not.toBeEmpty();
      await expectNoA11yViolations(page, { disabledRules: KNOWN_RULES });
    });
  }

  test.fail('C1 — os campos do login e da recuperação têm <label>', async ({ page }) => {
    for (const path of ['/iniciar-sessao', '/recuperar-password']) {
      await gotoReady(page, path);
      await expectNoA11yViolations(page, { tags: ['wcag2a'], disabledRules: {} });
    }
  });

  test.fail('C3 — todos os links têm nome (ícone do login)', async ({ page }) => {
    await gotoReady(page, '/inicio');
    await expect(page.locator('a[href$="/iniciar-sessao"]')).toHaveAccessibleName(/.+/);
  });

  test.fail('A1/A2 — contraste suficiente nas páginas públicas', async ({ page }) => {
    for (const path of ['/inicio', '/simular-credito', '/financiamento']) {
      await gotoReady(page, path);
      await expectNoA11yViolations(page, {
        disabledRules: { 'link-name': 'C3', label: 'C1' },
      });
    }
  });

  test.fail('G1 — a página inicial tem um <h1> que diz o que a L&F faz', async ({ page }) => {
    await gotoReady(page, '/inicio');
    await expect(page.getByRole('heading', { level: 1 })).toContainText(/seguros/i);
  });
});
