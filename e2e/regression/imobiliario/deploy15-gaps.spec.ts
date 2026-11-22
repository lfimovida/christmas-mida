import { test } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';
import { expectNoHorizontalScroll } from '../../helpers/mobile.helper';
import { expectSideGutter } from '../../helpers/gutter.helper';

// LF-100999 — #1205 (LF-100865): margem lateral no telemóvel, Agente Imobiliário.
test.describe('Agente Imobiliário — margens no telemóvel (#1205)', () => {
  test.use({ role: 'realEstateAgent', viewport: { width: 390, height: 844 } });

  test('Estatísticas: o conteúdo não encosta às margens', async ({ page, pageErrors }) => {
    await gotoReady(page, '/agente-imobiliario/estatisticas');
    await expectSideGutter(page, page.locator('main div.max-w-7xl > *'));
    await expectNoHorizontalScroll(page);
    expectNoPageErrors(pageErrors);
  });
});
