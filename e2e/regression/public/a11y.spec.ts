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

  test('C1 — os campos do login e da recuperação têm <label>', async ({ page }) => {
    for (const path of ['/iniciar-sessao', '/recuperar-password']) {
      await gotoReady(page, path);
      await expectNoA11yViolations(page, { tags: ['wcag2a'], disabledRules: {} });
    }
  });

  test('C3 — todos os links têm nome (ícone do login)', async ({ page }) => {
    await gotoReady(page, '/inicio');
    await expect(page.locator('a[href$="/iniciar-sessao"]')).toHaveAccessibleName(/.+/);
  });

  test.fail('A1/A2 — contraste suficiente nas páginas públicas', async ({ page }) => {
    for (const path of ['/inicio', '/simular-credito', '/financiamento']) {
      await gotoReady(page, path);
      await expectNoA11yViolations(page, { disabledRules: {} });
    }
  });

  // LF-100646 (#919): o título e o texto da página 404 eram brancos sobre o
  // fundo #E6E6E6 da GuestLayout (1,2:1). O rodapé fica de fora: é o A1/A2.
  for (const path of ['/publico/link-e2e-inexistente', '/pagina-e2e-inexistente']) {
    test(`${path}: o texto da página 404 tem contraste suficiente`, async ({ page }) => {
      await page.goto(path);
      await expect(page.getByRole('heading', { level: 2 })).toBeVisible();
      await expectNoA11yViolations(page, { exclude: ['footer'], disabledRules: { 'link-in-text-block': 'A2' } });
    });
  }

  test('G1 — a página inicial tem um <h1> que diz o que a L&F faz', async ({ page }) => {
    await gotoReady(page, '/inicio');
    await expect(page.getByRole('heading', { level: 1 })).toContainText(/seguros/i);
  });
});
