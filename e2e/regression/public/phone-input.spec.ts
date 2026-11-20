import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { publicUrl } from '../../helpers/env';

// LF-100999 — #1202 (LF-100860): o campo do telefone enche a caixa. Antes o
// padding vertical estava na caixa e o <input> tinha ~24 px dentro de uma caixa
// de 40+: um toque fora da linha do número não focava o campo.
for (const viewport of [{ width: 390, height: 844 }, { width: 1440, height: 900 }]) {
  test.describe(`recrutamento a ${viewport.width} px`, () => {
    test.use({ viewport });

    test('o campo do contacto ocupa a altura toda da caixa', async ({ page }) => {
      await gotoReady(page, publicUrl('/recrutamento'));
      const input = page.getByPlaceholder('O seu contacto telefónico');
      await expect(input).toBeVisible();
      const { inputH, boxH } = await input.evaluate((el) => {
        const box = el.closest('.min-h-10') as HTMLElement | null;
        return { inputH: el.getBoundingClientRect().height, boxH: box ? box.getBoundingClientRect().height : -1 };
      });
      expect(boxH, 'a caixa do PhoneInput (.min-h-10) existe').toBeGreaterThan(0);
      // A borda da caixa (até 2 px de cada lado) é a única diferença permitida.
      expect(inputH, `campo ${inputH}px numa caixa de ${boxH}px`).toBeGreaterThanOrEqual(boxH - 4);
    });
  });
}
