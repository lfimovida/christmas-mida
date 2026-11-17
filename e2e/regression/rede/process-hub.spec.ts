import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';

// Quem vê «Criar Novo Processo» em /processos. O botão segue
// `canCreateProcesso` (ProcessManagementController): DE e DDJ sim, Consultor
// e Formando não — eles criam pelo assistente de propostas
// (regression/write/rede/credit-process.spec.ts).
for (const [role, offered] of [
  ['teamDirector', true],
  ['districtDirector', true],
  ['consultant', false],
  ['trainee', false],
] as const) {
  test.describe(`${role} — hub de processos`, () => {
    test.use({ role });

    test(`«Criar Novo Processo» ${offered ? 'é' : 'não é'} oferecido`, async ({ page }) => {
      await gotoReady(page, '/processos');
      // Âncora: o hub desenhou o título.
      await expect(page.getByText('PROCESSOS DE CRÉDITO', { exact: true })).toBeVisible();
      await expect(page.getByRole('button', { name: '+ Criar Novo Processo' })).toHaveCount(offered ? 1 : 0);
    });

    // E2E-1 (LF-100377, corrigido no #557, LF-100369 D18): quem não tem o
    // botão também não tem o formulário pelo endereço. Antes o GET abria-o e
    // só o POST recusava, sem mensagem. Agora o create() devolve-o ao hub com
    // a razão no flash, que o toast global (D1) desenha. Só-leitura: é um GET.
    if (!offered) {
      test('/processos/criar pelo endereço volta ao hub com a razão', async ({ page }) => {
        await page.goto('/processos/criar');
        await expect(page).toHaveURL(/\/processos$/);
        // Âncora: o hub desenhou o título.
        await expect(page.getByText('PROCESSOS DE CRÉDITO', { exact: true })).toBeVisible();
        await expect(page.locator('[data-sonner-toast]').filter({ hasText: 'proposta de crédito' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Criar Processo' })).toHaveCount(0);
      });
    }
  });
}
