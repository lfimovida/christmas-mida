import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';
import { expectNoHorizontalScroll } from '../../helpers/mobile.helper';
import { expectSideGutter } from '../../helpers/gutter.helper';

// LF-100999 — lacunas de cobertura do deploy 15, lado só-leitura, Consultor.

test.describe('Consultor — margens no telemóvel (#1205, LF-100865)', () => {
  test.use({ role: 'consultant', viewport: { width: 390, height: 844 } });

  test('Rascunhos de propostas: o cartão não encosta às margens', async ({ page, pageErrors }) => {
    await gotoReady(page, '/proposta/rascunhos');
    await expectSideGutter(page, page.locator('main div.max-w-7xl > div.bg-white'));
    await expectNoHorizontalScroll(page);
    expectNoPageErrors(pageErrors);
  });
});

test.describe('Consultor — Estúdio de Marketing v1 (#795, LF-1558)', () => {
  test.use({ role: 'consultant' });

  test('o Consultor não entra no Estúdio (404) num alvo com o Estúdio ligado', async ({ page }) => {
    // Com MARKETING_STUDIO_ENABLED desligado é 404 para TODOS, e este 404 não
    // provaria nada. Só corre onde o alvo o declara ligado (o teste do CEO, em
    // direcao/, prova-o na mesma corrida). Um contexto com a sessão do CEO
    // aqui é proibido no lado só-leitura (auditoria «contexto»).
    test.skip(process.env.E2E_MARKETING_STUDIO_ON !== '1', 'E2E_MARKETING_STUDIO_ON≠1: o Estúdio não está declarado ligado neste alvo');
    const res = await page.request.get('/marketing/estudio');
    expect(res.status(), 'o Consultor não está em marketing_studio_roles').toBe(404);
  });
});
