import { test, expect } from '../../../fixtures/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors } from '../../../helpers/page-errors.helper';

// LF-100999 — #1091 (LF-100787): «Criar user» com o formulário por preencher,
// num telemóvel. O servidor recusa (422, nada é gravado) e a página leva a
// pessoa ao PRIMEIRO erro (o do Cargo, no topo), em vez de ficar parada no
// «Submeter», lá em baixo, sem se ver nada a acontecer.
test.describe('CEO — criar colaborador no telemóvel', () => {
  test.use({ role: 'ceo', viewport: { width: 390, height: 844 }, reducedMotion: 'reduce' });

  test('submeter vazio leva ao primeiro erro e não grava', async ({ page, pageErrors }) => {
    await gotoReady(page, '/equipa/criar');
    const submit = page.getByRole('button', { name: 'Submeter' });
    await submit.scrollIntoViewIfNeeded();

    const refused = page.waitForResponse((r) => r.url().includes('/equipa/criar') && r.request().method() === 'POST');
    await submit.click();
    const res = await refused;
    // Inertia: a validação volta como redirect (302/303) para a mesma página, ou 422.
    expect([302, 303, 422]).toContain(res.status());
    await expect(page).toHaveURL(/\/equipa\/criar$/);

    const firstError = page.locator('main form').locator('[aria-invalid="true"], p[aria-live="polite"]').first();
    await expect(firstError).toBeVisible();
    // O que distingue o #1091: o foco SAI do «Submeter» e vai para um campo do
    // formulário (o do primeiro erro). Sem a correção, o Inertia repõe o scroll
    // no topo (o erro do Cargo fica à vista na mesma), mas o foco fica no botão:
    // só a posição no ecrã não provava nada (revisão a2 do #1436).
    await expect
      .poll(
        () =>
          page.evaluate(() => {
            const a = document.activeElement as HTMLElement | null;
            if (!a || !a.closest('main form')) return 'fora do formulário';
            if (a.matches('button[type="submit"], button:not([type])') && /Submeter/.test(a.textContent || '')) return 'no Submeter';
            return a.matches('input, select, textarea, button') ? 'num campo' : `noutro elemento (${a.tagName})`;
          }),
        { message: 'o foco foi para o campo do primeiro erro' },
      )
      .toBe('num campo');
    // O primeiro erro está DENTRO do ecrã (não ficou lá em cima, fora de vista).
    await expect
      .poll(async () => {
        const box = await firstError.boundingBox();
        return box ? box.y >= 0 && box.y + box.height <= 844 : false;
      }, { message: 'o primeiro erro foi trazido para o ecrã' })
      .toBe(true);
    expectNoPageErrors(pageErrors);
  });
});
