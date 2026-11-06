import { test, expect } from '../../../fixtures/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { collectPageErrors, expectNoPageErrors } from '../../../helpers/page-errors.helper';
import { fieldByTitle } from '../../../helpers/form.helper';
import { e2eEmail, e2eName, e2ePhone } from '../../../helpers/test-data.helper';
import { WRITE_URL, MICROSITE_SLUG } from '../../../helpers/env';
import { denyOptionalCookies } from '../../../helpers/cookies.helper';
import { canDeleteLeads, deleteLeadViaUi, openLeadByName } from '../../../helpers/write/leads.helper';
import { anonymousContext } from '../../../helpers/session.helper';

// Microsite → lead: um visitante (sem sessão) pede contacto na página pública
// do consultor; a lead chega ao Centro de Leads DESSE consultor, no separador
// «Leads da Microsite». Corre na staging (o DEV tem SMTP real e os
// consultores são pessoas reais).
test.describe('Microsite do consultor → lead do consultor', () => {
  test.describe.configure({ mode: 'serial' });
  test.use({ role: 'consultant' });
  test.skip(!MICROSITE_SLUG, 'E2E_MICROSITE_SLUG não definido');

  const visitor = e2eName('Visitante Microsite');
  const email = e2eEmail('microsite');
  const phone = e2ePhone();
  let leadPath = '';

  test('o visitante envia o pedido de contacto', async ({ browser }) => {
    const ctx = await anonymousContext(browser, WRITE_URL);
    await denyOptionalCookies(ctx, [WRITE_URL]);
    const page = await ctx.newPage();
    const errors = collectPageErrors(page);

    await gotoReady(page, `/consultor/${MICROSITE_SLUG}`);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Vamos falar?');
    // É mesmo um visitante: sem sessão, /pagina-inicial manda para o login.
    const probe = await ctx.request.get('/pagina-inicial', { maxRedirects: 0 });
    expect(probe.status()).toBe(302);
    expect(probe.headers()['location']).toMatch(/\/iniciar-sessao$/);

    const form = page.locator('form').filter({ has: page.locator('[name="product"]') });
    await fieldByTitle(form, 'Nome').fill(visitor);
    await fieldByTitle(form, 'Telefone').fill(phone);
    await fieldByTitle(form, 'Email').fill(email);
    await form.locator('select[name="product"]').selectOption({ index: 1 });
    await form.getByRole('checkbox', { name: /Ao submeter este formulário/ }).check();

    const post = page.waitForResponse(
      (r) => r.request().method() === 'POST' && new URL(r.url()).pathname === `/consultor/${MICROSITE_SLUG}/contacto`,
    );
    await form.getByRole('button', { name: 'ENVIAR PEDIDO' }).click();
    expect((await post).status()).toBeLessThan(400);
    await expect(page.getByText('Obrigado! O seu pedido foi enviado com sucesso.')).toBeVisible();
    expectNoPageErrors(errors);
    await ctx.close();
  });

  test('a lead aparece no Centro de Leads do consultor, em «Leads da Microsite»', async ({ page }) => {
    await gotoReady(page, '/leads');
    await page.getByRole('button', { name: /^Leads da Microsite/ }).click();
    leadPath = await openLeadByName(page, visitor);
    await expect(page.getByText(email).first()).toBeVisible();
  });

  test('limpeza: a lead é apagada pela UI', async ({ browser }) => {
    test.skip(!canDeleteLeads(), 'Sem credenciais de Gestor(a) de Crédito: a lead fica na staging com o prefixo E2E');
    expect(leadPath).toMatch(/^\/leads\/\d+$/);
    await deleteLeadViaUi(browser, leadPath, visitor);
  });

  // D10 — os campos obrigatórios do microsite têm `required` (corrigido no LF-100369).
  test('D10 — os campos obrigatórios do formulário têm `required`', async ({ browser }) => {
    const ctx = await anonymousContext(browser, WRITE_URL);
    const page = await ctx.newPage();
    await gotoReady(page, `/consultor/${MICROSITE_SLUG}`);
    for (const name of ['name', 'phone', 'email', 'product']) {
      await expect(page.locator(`[name="${name}"]`)).toHaveAttribute('required', '');
    }
    await ctx.close();
  });
});
