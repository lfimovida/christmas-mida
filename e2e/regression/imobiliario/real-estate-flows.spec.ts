import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';

// Imobiliário, só de leitura.
test.describe('Agente Imobiliário — casas', () => {
  test.use({ role: 'realEstateAgent' });

  test('a gestão de casas abre e oferece «Criar Nova Casa»', async ({ page, pageErrors }) => {
    await gotoReady(page, '/admin/imoveis');
    await expect(page.getByRole('heading', { level: 1, name: 'Casas' })).toBeVisible();
    await page.getByRole('link', { name: 'Criar Nova Casa' }).click();
    await expect(page).toHaveURL(/\/admin\/imoveis\/criar$/);
    await expect(page.locator('main input').first()).toBeVisible();
    expectNoPageErrors(pageErrors);
  });

  test('os processos de imobiliário abrem', async ({ page, pageErrors }) => {
    await gotoReady(page, '/imobiliario/processos');
    await expect(page.locator('#app')).not.toBeEmpty();
    expectNoPageErrors(pageErrors);
  });
});
