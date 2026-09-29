import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { internalLinks } from '../../helpers/smoke.helper';

// Problemas do backoffice registados na auditoria de UI LF-100369
// (KNOWN-BUGS.md). Cada um é um `test.fail`: corre sempre e PASSA enquanto o
// problema existir; quando for corrigido fica VERMELHO («expected to fail, but
// passed») — nessa altura troca `test.fail` por `test`.
test.describe('backoffice — problemas conhecidos (Consultor)', () => {
  test.use({ role: 'consultant' });

  test.fail('D1 — uma recusa de permissão mostra a razão ao utilizador', async ({ page }) => {
    // Hoje: redirecciona para /pagina-inicial com um flash de erro que
    // nenhum layout desenha.
    await page.goto('/comissoes/gerar');
    await expect(page).toHaveURL(/\/pagina-inicial$/);
    await expect(page.getByRole('alert').or(page.locator('[data-sonner-toast]'))).toBeVisible();
  });

  test.fail('F1 — cada página do backoffice tem exactamente um <h1>', async ({ page }) => {
    for (const path of ['/pagina-inicial', '/leads', '/processos', '/comissoes']) {
      await gotoReady(page, path);
      await expect(page.getByRole('heading', { level: 1 }), path).toHaveCount(1);
    }
  });

  test.fail('G7 — o menu não oferece páginas «Em breve» (Calendário)', async ({ page }) => {
    await gotoReady(page, '/pagina-inicial');
    const links = await internalLinks(page);
    expect(links).toContain('/leads');
    expect(links).not.toContain('/calendario');
  });

  test.fail('G5 — o título da página inicial do backoffice não é «Homepage»', async ({ page }) => {
    await gotoReady(page, '/pagina-inicial');
    await expect(page).toHaveTitle(/Grupo L&F/);
    await expect(page).not.toHaveTitle(/Homepage/);
  });

  // E2E-1 (card LF-100377) — o formulário /processos/criar NÃO é oferecido ao
  // Consultor (sem botão em /processos — ver process-hub.spec.ts), mas abre
  // por URL directo: o GET dá 200 com o formulário, o POST dá 403
  // (ProcessManagementController::store só aceita CreditManager, CEO, DE,
  // DDJ, coordenadores…) e o ecrã não diz nada. Não é falta de estrutura da
  // conta: a decisão é só pelo papel (`$canCreateProcesso`), igual no create()
  // e no store() — só que o create() não recusa. Aqui só o GET (só-leitura).
  test.fail(
    'E2E-1 (LF-100377) — o formulário /processos/criar é recusado ao Consultor, como o POST',
    async ({ page }) => {
      const res = await page.goto('/processos/criar');
      // Âncora: o servidor respondeu com uma página.
      await expect(page.locator('body')).not.toBeEmpty();
      expect(res?.status()).toBe(403);
      await expect(page.getByRole('button', { name: 'Criar Processo' })).toHaveCount(0);
    },
  );
});
