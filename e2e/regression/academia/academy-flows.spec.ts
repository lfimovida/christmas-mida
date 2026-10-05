import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';

// Academia, só de leitura.
test.describe('Diretor(a) da Academia — candidatos', () => {
  test.use({ role: 'academyDirector' });

  test('a lista de candidatos abre o detalhe de um candidato', async ({ page, pageErrors }) => {
    await gotoReady(page, '/academia/candidatos');
    await expect(page.getByRole('heading', { name: 'Candidatos à Academia' })).toBeVisible();
    const details = page.getByRole('link', { name: 'Ver Detalhes' });
    await expect(details.first()).toBeVisible();
    await details.first().click();
    await page.waitForURL(/\/academia\/candidatos\/\d+$/);
    await expect(page.locator('#app')).not.toBeEmpty();
    expectNoPageErrors(pageErrors);
  });

  test('«Criar Candidato» abre o formulário', async ({ page }) => {
    await gotoReady(page, '/academia/candidatos');
    await page.getByRole('link', { name: 'Criar Candidato' }).click();
    await expect(page).toHaveURL(/\/academia\/candidatos\/criar$/);
    await expect(page.locator('main input').first()).toBeVisible();
  });
});

test.describe('Formador(a) — turmas', () => {
  test.use({ role: 'trainer' });

  test('a página de turmas oferece criar uma turma', async ({ page, pageErrors }) => {
    await gotoReady(page, '/academia/formador/turmas');
    await expect(page.getByRole('heading', { name: 'Turmas', level: 2 })).toBeVisible();
    await page.getByRole('link', { name: '+ Criar Turma' }).click();
    await expect(page).toHaveURL(/\/academia\/formador\/turmas\/criar$/);
    expectNoPageErrors(pageErrors);
  });
});
