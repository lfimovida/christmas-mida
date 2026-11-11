import { Browser } from '@playwright/test';
import { test, expect } from '../../../fixtures/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { collectPageErrors, expectNoPageErrors } from '../../../helpers/page-errors.helper';
import { WRITE_URL } from '../../../helpers/env';
import { denyOptionalCookies } from '../../../helpers/cookies.helper';
import { birthDateForAge, e2eEmail, e2eName, e2ePhone } from '../../../helpers/test-data.helper';
import { canDeleteLeads, deleteLeadViaUi, openLeadByName } from '../../../helpers/write/leads.helper';
import { anonymousContext } from '../../../helpers/session.helper';

// Site público → Centro de Leads. Corre no site público DA STAGING (o do
// backoffice): no DEV cada pedido de contacto cria uma lead num dump de
// produção e avisa por email pessoas reais. A Gestora de Crédito (empresa
// toda, Lead::COMPANY_WIDE_ROLES) confirma que a lead chegou e apaga-a pela UI.

async function visitorPage(browser: Browser) {
  const ctx = await anonymousContext(browser, WRITE_URL);
  await denyOptionalCookies(ctx, [WRITE_URL]);
  const page = await ctx.newPage();
  return { ctx, page, errors: collectPageErrors(page) };
}

test.describe('Simulador de crédito → «quero que um gestor me contacte» → lead', () => {
  test.describe.configure({ mode: 'serial' });
  test.use({ role: 'creditManager' });

  const visitor = e2eName('Visitante Simulador Crédito');
  const phone = e2ePhone();
  let leadPath = '';
  let simulatorOn = false;

  test('o visitante simula, vê os resultados e pede contacto', { tag: '@predeploy' }, async ({ browser }) => {
    const { ctx, page, errors } = await visitorPage(browser);
    await gotoReady(page, '/simular-credito');
    // O simulador pode estar desligado nas Definições da staging: nesse caso
    // a página é «Simulador temporariamente indisponível» (e manda para
    // /financiamento, testado abaixo). Salta com a razão no relatório.
    const unavailable = await page.getByRole('heading', { name: 'Simulador temporariamente indisponível' }).count();
    test.skip(unavailable > 0, 'Simulador de crédito desligado nas Definições desta staging');
    simulatorOn = true;
    await page.locator('#loan_amount').fill('180000');
    await page.locator('#acquisition_value').fill('225000');
    await page.locator('#term_years').fill('30');
    await page.locator('#birth_date_1').fill(birthDateForAge(35));
    await page.getByRole('button', { name: 'Ver a minha simulação' }).click();
    await page.waitForURL(/\/simular-credito\/resultados/);

    await page.getByRole('button', { name: 'Quero que um gestor me contacte' }).click();
    const form = page.getByTestId('contact-request-form');
    await expect(form).toBeVisible();
    await form.locator('#client_phone').fill(phone);
    await form.locator('#client_name').fill(visitor);
    await form.locator('#data_consent').check();
    await form.locator('#privacy_consent').check();
    await form.getByRole('button', { name: 'Confirmar pedido' }).click();

    await expect(page.getByRole('heading', { name: 'Pedido registado' })).toBeVisible();
    await expect(page.getByText('Um gestor de crédito vai contactá-lo em breve.')).toBeVisible();
    expectNoPageErrors(errors);
    await ctx.close();
  });

  test('a lead chega ao Centro de Leads', { tag: '@predeploy' }, async ({ page }) => {
    test.skip(!simulatorOn, 'Simulador de crédito desligado nesta staging');
    await gotoReady(page, '/leads');
    leadPath = await openLeadByName(page, visitor);
    await expect(page.getByText(phone).first()).toBeVisible();
  });

  test('limpeza: a lead é apagada pela UI', { tag: '@predeploy' }, async ({ browser }) => {
    test.skip(!simulatorOn, 'Simulador de crédito desligado nesta staging');
    test.skip(!canDeleteLeads(), 'Sem credenciais de Gestor(a) de Crédito');
    expect(leadPath).toMatch(/^\/leads\/\d+$/);
    await deleteLeadViaUi(browser, leadPath, visitor);
  });
});

test.describe('Pedido de financiamento (/financiamento) → lead', () => {
  test.describe.configure({ mode: 'serial' });
  test.use({ role: 'creditManager' });

  const visitor = e2eName('Visitante Financiamento');
  const email = e2eEmail('financiamento');
  let leadPath = '';

  test('o visitante envia o pedido de financiamento', async ({ browser }) => {
    const { ctx, page, errors } = await visitorPage(browser);
    await gotoReady(page, '/financiamento');
    await page.locator('#client_name').fill(visitor);
    await page.locator('#client_email').fill(email);
    await page.locator('#client_phone').fill(e2ePhone());
    await page.locator('#financing_type').selectOption({ index: 1 });
    await page.locator('#requested_capital').fill('150000');
    await page.locator('#data_consent').check();
    await page.locator('#privacy_consent').check();
    await page.getByRole('button', { name: 'Enviar Pedido' }).click();

    await expect(
      page.getByText('O seu pedido de financiamento foi enviado com sucesso! Entraremos em contacto em breve.'),
    ).toBeVisible();
    expectNoPageErrors(errors);
    await ctx.close();
  });

  test('a lead chega ao Centro de Leads com o email do pedido', async ({ page }) => {
    await gotoReady(page, '/leads');
    leadPath = await openLeadByName(page, visitor);
    await expect(page.getByText(email).first()).toBeVisible();
  });

  test('limpeza: a lead é apagada pela UI', async ({ browser }) => {
    test.skip(!canDeleteLeads(), 'Sem credenciais de Gestor(a) de Crédito');
    expect(leadPath).toMatch(/^\/leads\/\d+$/);
    await deleteLeadViaUi(browser, leadPath, visitor);
  });
});
