import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';
import { PUBLIC_URL } from '../../helpers/env';

test.describe('página inicial pública', () => {
  test('«Quero simular» leva aos simuladores', async ({ page, pageErrors }) => {
    await gotoReady(page, '/inicio');
    await page.getByRole('link', { name: 'Quero simular' }).first().click();
    await expect(page).toHaveURL(/\/simular$/);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(/FAZ A TUA SIMULAÇÃO GRATUITA/i);
    expectNoPageErrors(pageErrors);
  });

  test('«Conheça-nos melhor» abre a página Sobre', async ({ page }) => {
    await gotoReady(page, '/inicio');
    await page.getByRole('link', { name: 'Conheça-nos melhor' }).click();
    await expect(page).toHaveURL(/\/sobre$/);
  });

  test('o rodapé leva às páginas legais', async ({ page }) => {
    await gotoReady(page, '/inicio');
    const footer = page.locator('footer');
    await expect(footer.getByRole('link', { name: 'Política de Privacidade' })).toHaveAttribute(
      'href',
      /\/politica-privacidade$/,
    );
    await expect(footer.getByRole('link', { name: 'Condições gerais de utilização' })).toHaveAttribute(
      'href',
      /\/condicoes-gerais$/,
    );
    await expect(footer.getByRole('link', { name: 'Cookies', exact: true })).toHaveAttribute('href', /\/cookies$/);
  });

  test('aviso de cookies: «Rejeitar não essenciais» fica guardado depois de recarregar', async ({ page, context }) => {
    // A fixture responde ao aviso por omissão; aqui apaga-se essa resposta
    // para ver o aviso como um visitante novo.
    await context.clearCookies({ name: 'lf_cookie_consent' });
    await gotoReady(page, '/inicio');
    const reject = page.getByRole('button', { name: 'Rejeitar não essenciais' });
    await expect(reject).toBeVisible();
    await reject.click();
    await expect(reject).toBeHidden();

    await page.reload();
    await expect(page.getByRole('link', { name: 'Quero simular' }).first()).toBeVisible();
    await expect(page.getByRole('button', { name: 'Rejeitar não essenciais' })).toBeHidden();
    const cookie = (await context.cookies(PUBLIC_URL)).find((c) => c.name === 'lf_cookie_consent');
    expect(decodeURIComponent(cookie?.value ?? '')).toContain('"marketing":false');
  });

  test.fixme('G4 — as páginas legais têm uma data de actualização fixa (não a de hoje)', async ({ page }) => {
    await gotoReady(page, '/politica-privacidade');
    // Hoje: «Última atualização: <data de hoje>» (new Date() no componente).
    const today = new Date().toLocaleDateString('pt-PT', { day: 'numeric', month: 'long', year: 'numeric' });
    await expect(page.locator('#app')).toContainText('Última atualização:');
    await expect(page.locator('#app')).not.toContainText(`Última atualização: ${today}`);
  });
});
