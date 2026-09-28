import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';

// Direcção: páginas de administração que cada papel abre — SÓ leitura (a
// fixture bloqueia qualquer POST/PUT/DELETE no backoffice só-leitura, por
// isso «abrir sem gravar» é garantido, não só prometido).

test.describe('CEO — definições gerais', () => {
  test.use({ role: 'ceo' });

  test('as Configurações Gerais abrem com o formulário e o botão de guardar', async ({ page, pageErrors }) => {
    await gotoReady(page, '/admin/definicoes-gerais');
    await expect(page.getByRole('heading', { name: 'Configurações Gerais' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Âmbito de visibilidade por cargo' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Guardar Alterações' })).toBeVisible();
    expectNoPageErrors(pageErrors);
  });

  test('as definições do simulador de crédito abrem', async ({ page, pageErrors }) => {
    await gotoReady(page, '/admin/definicoes-simulador-credito');
    await expect(page.locator('main input').first()).toBeVisible();
    expectNoPageErrors(pageErrors);
  });
});

test.describe('SuperAdmin — administração', () => {
  test.use({ role: 'superAdmin' });

  test('o registo de utilizadores mostra o formulário completo', async ({ page, pageErrors }) => {
    // /registar é a única via que cria um SuperAdmin: só este papel a abre
    // (matriz em access.ts). Aqui só se confirma o formulário — não se submete.
    await gotoReady(page, '/registar');
    for (const name of ['name', 'email', 'password', 'password_confirmation']) {
      await expect(page.locator(`[name="${name}"]`)).toBeVisible();
    }
    // O selector de papel não tem `name` (só id).
    await expect(page.locator('select#role')).toBeVisible();
    expectNoPageErrors(pageErrors);
  });

  test('as definições de email e notificações abrem', async ({ page, pageErrors }) => {
    await gotoReady(page, '/admin/definicoes-email');
    await expect(page.getByRole('heading', { level: 1, name: 'Configurações de Email e Notificações' })).toBeVisible();
    await expect(page.getByPlaceholder('Pesquisar emails...')).toBeVisible();
    expectNoPageErrors(pageErrors);
  });
});

test.describe('Diretor(a) de Marketing — notícias', () => {
  test.use({ role: 'marketingDirector' });

  test('a gestão de notícias abre e «Criar Nova Notícia» abre o formulário', async ({ page, pageErrors }) => {
    await gotoReady(page, '/admin/noticias');
    await expect(page.getByRole('heading', { level: 1, name: 'Notícias' })).toBeVisible();
    await page.getByRole('link', { name: 'Criar Nova Notícia' }).first().click();
    await expect(page).toHaveURL(/\/admin\/noticias\/criar$/);
    await expect(page.locator('main input').first()).toBeVisible();
    expectNoPageErrors(pageErrors);
  });
});

// Coordenadores regionais / nacional: processos e academia.
for (const role of ['northCoordinator', 'southCoordinator', 'nationalCoordinator', 'coordinator'] as const) {
  test.describe(`${role} — processos e academia`, () => {
    test.use({ role });

    test('os processos de crédito oferecem «Criar Novo Processo»', async ({ page, pageErrors }) => {
      await gotoReady(page, '/processos');
      await expect(page.getByRole('button', { name: '+ Criar Novo Processo' })).toBeVisible();
      expectNoPageErrors(pageErrors);
    });

    test('os candidatos da academia abrem', async ({ page, pageErrors }) => {
      await gotoReady(page, '/academia/candidatos');
      await expect(page.getByRole('heading', { name: 'Candidatos à Academia' })).toBeVisible();
      expectNoPageErrors(pageErrors);
    });
  });
}
