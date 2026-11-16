import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';
import { expectPanelDrawn } from '../../helpers/panel-drawn.helper';

// LF-1796: a Diretora Financeira e a Super Gestora de Crédito têm o cartão
// «Leads» na página inicial, que abre /painel/leads; o painel delas não
// desenhava as leads (200 em branco). Desde o #1167 desenha. Só leitura.
for (const role of ['financialDirector', 'creditManager'] as const) {
  test.describe(`${role} — /painel/leads`, () => {
    test.use({ role });

    test('/painel/leads desenha um painel', async ({ page, pageErrors }) => {
      const res = await gotoReady(page, '/painel/leads');
      // Um 403/erro com texto no <main> passaria a verificação do painel: 200 primeiro.
      expect(res?.status(), '/painel/leads').toBe(200);
      await expectPanelDrawn(page, '/painel/leads');
      expectNoPageErrors(pageErrors);
    });
  });
}
