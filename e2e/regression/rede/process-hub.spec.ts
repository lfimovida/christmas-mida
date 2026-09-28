import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';

// Quem vê «Criar Novo Processo» em /processos. O botão segue
// `canCreateProcesso` (ProcessManagementController): DE e DDJ sim, Consultor
// e Formando não — eles criam pelo assistente de propostas
// (regression/write/rede/credit-process.spec.ts). Ver E2E-1 em KNOWN-BUGS.md.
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
  });
}
