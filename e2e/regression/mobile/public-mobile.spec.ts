import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';
import { expectNoHorizontalScroll, fontSizePx } from '../../helpers/mobile.helper';

// Site público num telemóvel (390×844, toque).
test.describe('telemóvel — site público', () => {
  for (const path of ['/inicio', '/simular', '/publico/simular/vida-pleno', '/financiamento']) {
    test(`${path} cabe no ecrã (sem scroll horizontal)`, async ({ page, pageErrors }) => {
      await gotoReady(page, path);
      await expect(page.locator('#app')).not.toBeEmpty();
      await expectNoHorizontalScroll(page);
      expectNoPageErrors(pageErrors);
    });
  }

  test('tocar em «Quero simular» abre os simuladores', async ({ page }) => {
    await gotoReady(page, '/inicio');
    await page.getByRole('link', { name: 'Quero simular' }).first().tap();
    await expect(page).toHaveURL(/\/simular$/);
    await expect(page.getByRole('link', { name: 'Seguro de Vida Pleno' })).toBeVisible();
  });

  test('os campos do pedido de financiamento têm ≥16 px (o iOS não faz zoom)', async ({ page }) => {
    await gotoReady(page, '/financiamento');
    await expect(page.locator('#client_name')).toBeVisible();
    expect(await fontSizePx(page, '#client_name')).toBeGreaterThanOrEqual(16);
    await expect(page.locator('#client_phone')).toHaveAttribute('type', 'tel');
    await expect(page.locator('#client_email')).toHaveAttribute('type', 'email');
  });

  test.fixme('E7 — o aviso de cookies ocupa no máximo 30% do ecrã', async ({ page, context }) => {
    await context.clearCookies({ name: 'lf_cookie_consent' });
    await gotoReady(page, '/inicio');
    const banner = page
      .getByRole('button', { name: 'Rejeitar não essenciais' })
      .locator('xpath=ancestor::div[contains(@class,"fixed")][1]');
    await expect(banner).toBeVisible();
    const box = await banner.boundingBox();
    expect(box!.height).toBeLessThanOrEqual(844 * 0.3);
  });
});
