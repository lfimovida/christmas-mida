import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { internalLinks } from '../../helpers/smoke.helper';
import { dismissHomepagePopups } from '../../helpers/homepage.helper';

// Problemas do backoffice registados na auditoria de UI LF-100369
// (KNOWN-BUGS.md). Cada um é um `test.fail`: corre sempre e PASSA enquanto o
// problema existir; quando for corrigido fica VERMELHO («expected to fail, but
// passed») — nessa altura troca `test.fail` por `test`.
test.describe('backoffice — problemas conhecidos (Consultor)', () => {
  test.use({ role: 'consultant' });

  // D1 corrigido (LF-100369): o flash de erro da recusa é desenhado.
  test('D1 — uma recusa de permissão mostra a razão ao utilizador', async ({ page }) => {
    await page.goto('/comissoes/gerar');
    await expect(page).toHaveURL(/\/pagina-inicial$/);
    await expect(page.getByRole('alert').or(page.locator('[data-sonner-toast]'))).toBeVisible();
  });

  test('F1 — cada página do backoffice tem exactamente um <h1>', async ({ page }) => {
    for (const path of ['/pagina-inicial', '/leads', '/processos', '/comissoes']) {
      await gotoReady(page, path);
      // Um pop-up aberto (aria-modal) tira o resto da página da árvore de
      // acessibilidade: o <h1> «Página inicial» deixava de contar.
      if (path === '/pagina-inicial') await dismissHomepagePopups(page);
      await expect(page.getByRole('heading', { level: 1 }), path).toHaveCount(1);
    }
  });

  test('G7 — o menu não oferece páginas «Em breve» (Calendário)', async ({ page }) => {
    await gotoReady(page, '/pagina-inicial');
    const links = await internalLinks(page);
    expect(links).toContain('/leads');
    expect(links).not.toContain('/calendario');
  });

  test('G5 — o título da página inicial do backoffice não é «Homepage»', async ({ page }) => {
    await gotoReady(page, '/pagina-inicial');
    await expect(page).toHaveTitle(/Grupo L&F/);
    await expect(page).not.toHaveTitle(/Homepage/);
  });
});
