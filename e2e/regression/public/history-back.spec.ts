import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';

// LF-1800 (GlitchTip #1004, prod) — os simuladores públicos mudavam o URL para o
// Google Analytics com history.pushState({}, …). Uma entrada `{}` no histórico
// não é uma página Inertia; ao voltar a ela (Back/Forward), o Inertia rebentava
// com «Page not found: ./Pages/undefined.jsx» e a página ficava em branco.
// Aqui cria-se essa entrada à mão (sem correr um simulador: esses chamam a
// seguradora e o nightly salta-os) e prova-se que o Back não rebenta. Só GET.

test.describe('Site público — voltar a uma entrada de histórico sem página', () => {
  test('Back para uma entrada `{}` (URL de «simulação concluída») não rebenta a página', async ({ page, pageErrors }) => {
    await gotoReady(page, '/simular');
    const heading = page.getByRole('heading', { level: 1 }).first();
    await expect(heading).toBeVisible();
    const title = (await heading.innerText()).trim();

    // O que os simuladores faziam: entradas sem estado Inertia.
    await page.evaluate(() => {
      history.pushState({}, '', '/simulacao-concluida-e2e-lf1800');
      history.pushState({}, '', '/simular?e2e-lf1800=2');
    });
    await page.evaluate(() => history.back());
    await expect(page).toHaveURL(/\/simulacao-concluida-e2e-lf1800$/);

    // A página continua desenhada (não ficou em branco) e nenhum erro saiu.
    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();
    // Dá ao Inertia o tempo de reagir ao popstate antes de contar os erros.
    await page.waitForTimeout(1_000);
    expect(pageErrors.pageErrors.filter((e) => /Page not found/.test(e)), 'sem «Page not found»').toEqual([]);
    expectNoPageErrors(pageErrors);
  });
});
