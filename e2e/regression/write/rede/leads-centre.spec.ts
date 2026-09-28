import { test, expect } from '../../../fixtures/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors } from '../../../helpers/page-errors.helper';
import { dialogWithTitle, fieldByTitle } from '../../../helpers/form.helper';
import { e2eEmail, e2eName, e2ePhone } from '../../../helpers/test-data.helper';
import { canDeleteLeads, deleteLeadViaUi, openLeadByName } from '../../../helpers/write/leads.helper';
import { authFile, credentials } from '../../../helpers/env';

// Centro de Leads: o Consultor cria uma lead pela UI, ela persiste depois de
// recarregar e abre no detalhe; no fim a Gestora de Crédito apaga-a
// (apagamento RGPD, também pela UI) — é a limpeza E um teste: depois disso o
// detalhe dá 404.
test.describe('Centro de Leads — criar, persistir, apagar', () => {
  test.describe.configure({ mode: 'serial' });
  test.use({ role: 'consultant' });

  const leadName = e2eName('Lead Centro');
  const leadEmail = e2eEmail('lead-centro');
  const phone = e2ePhone();
  let leadPath = '';

  test('Consultor cria uma lead e ela aparece na lista', async ({ page, pageErrors }) => {
    await gotoReady(page, '/leads');
    await page.getByRole('button', { name: '+ Nova lead' }).click();

    const dialog = dialogWithTitle(page, 'Nova lead');
    await expect(dialog).toBeVisible();
    await fieldByTitle(dialog, 'Nome').fill(leadName);
    await fieldByTitle(dialog, 'Telefone').fill(phone);
    await fieldByTitle(dialog, 'Email').fill(leadEmail);

    const store = page.waitForResponse(
      (r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/leads',
    );
    await dialog.getByRole('button', { name: 'Criar lead' }).click();
    expect((await store).status()).toBeLessThan(400);
    await expect(dialog).toBeHidden();

    await expect(page.getByText(leadName).first()).toBeVisible();
    expectNoPageErrors(pageErrors);
  });

  test('a lead persiste depois de recarregar e abre no detalhe', async ({ page }) => {
    await gotoReady(page, '/leads');
    await page.reload();
    leadPath = await openLeadByName(page, leadName);
    await expect(page.getByText(leadEmail).first()).toBeVisible();
  });

  // E2E-2 (card LF-100378) — o SuperAdmin está em LeadController::LEAD_ADMIN_ROLES (pode apagar
  // leads, e o detalhe mostra-lhe «Apagar lead»), mas NÃO em
  // Lead::COMPANY_WIDE_ROLES: Lead::visibleScopeIds() dá-lhe só a própria
  // estrutura (getAllSubordinates) — vazia — e findScopedLead() responde 403
  // «Esta lead não pertence à sua estrutura.» a uma lead de um Consultor.
  // Não é falta de ligação da conta: nenhum SuperAdmin supervisiona a rede.
  // Resultado: a permissão de apagar existe mas nunca se pode usar numa lead
  // da rede. Decidir: SuperAdmin passa a empresa-toda, ou sai de LEAD_ADMIN_ROLES.
  test.fail(
    'E2E-2 (LF-100378) — o SuperAdmin, que pode apagar leads, abre a lead de um Consultor',
    async ({ browser }) => {
      test.skip(!credentials('superAdmin', 'write'), 'Sem credenciais de SuperAdmin');
      expect(leadPath).toMatch(/^\/leads\/\d+$/);
      const ctx = await browser.newContext({ storageState: authFile('superAdmin', 'write') });
      const page = await ctx.newPage();
      const res = await page.goto(leadPath);
      expect(res?.status()).toBe(200);
      await expect(page.getByText(leadName).first()).toBeVisible();
      await ctx.close();
    },
  );

  test('Gestora de Crédito apaga a lead (RGPD) e o detalhe deixa de existir', async ({ browser }) => {
    test.skip(!canDeleteLeads(), 'Sem credenciais de Gestor(a) de Crédito: a lead fica na staging com o prefixo E2E');
    expect(leadPath, 'o teste anterior tem de ter aberto o detalhe').toMatch(/^\/leads\/\d+$/);
    await deleteLeadViaUi(browser, leadPath, leadName);
  });
});
