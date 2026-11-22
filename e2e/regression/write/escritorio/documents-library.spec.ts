import type { Browser, Locator, Page } from '@playwright/test';
import { test, expect } from '../../../fixtures/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors } from '../../../helpers/page-errors.helper';
import { fieldByTitle } from '../../../helpers/form.helper';
import { e2eName } from '../../../helpers/test-data.helper';
import { displayNameOf } from '../../../helpers/session.helper';
import { authFile, hasAuthState } from '../../../helpers/env';

// Biblioteca de documentos: a Coordenadora Administrativa carrega um PDF em
// /admin/documentos/criar, atribuído a UM utilizador (o Consultor de teste —
// a atribuição mais estreita que a UI oferece, fora «privado sem ninguém»).
// O Consultor vê-o em /documentos (Document::accessibleBy: público OU
// atribuído a ele). Depois a Coordenadora apaga-o pela UI e ele desaparece
// para os dois.
//
// A lista /admin/documentos tem milhares de documentos, alguns de clientes
// (H1): só se toca no documento desta corrida, sempre pelo nome exacto —
// nunca se abre, pré-visualiza ou descarrega outro.

// PDF mínimo válido (uma página em branco).
const PDF = Buffer.from(
  '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n' +
    '2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n' +
    '3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\n' +
    'trailer<</Root 1 0 R>>\n%%EOF\n',
);

const NO_CONSULTANT =
  'Sem sessão do Consultor (e2e/.auth/consultant.json): corre o setup-consultant (projecto rede-tests) antes';

/** O cartão do documento na gestão, pelo nome exacto (o <h3> do cartão). */
function docCard(page: Page, name: string): Locator {
  return page.locator('div.border-2').filter({ has: page.getByRole('heading', { level: 3, name, exact: true }) });
}

async function consultantPage(browser: Browser) {
  const ctx = await browser.newContext({ storageState: authFile('consultant', 'write') });
  const page = await ctx.newPage();
  await gotoReady(page, '/documentos');
  // Âncora positiva: a sessão do Consultor está viva e a biblioteca abriu.
  await expect(page).toHaveURL(/\/documentos$/);
  await expect(page.getByText('Todos os documentos que vais necessitar.')).toBeVisible();
  return { ctx, page };
}

test.describe('Biblioteca de documentos — carregar, atribuir, apagar', () => {
  test.describe.configure({ mode: 'serial' });
  test.use({ role: 'adminCoordinator' });

  const docName = e2eName('Documento Biblioteca');
  let consultantName = '';
  let created = false;

  test.afterAll(async ({ browser }) => {
    // Limpeza de recurso, só se um teste falhou antes do apagamento.
    for (const pending of created ? [docName] : []) {
      const ctx = await browser.newContext({ storageState: authFile('adminCoordinator', 'write') });
      const page = await ctx.newPage();
      await gotoReady(page, '/admin/documentos');
      const card = docCard(page, pending);
      const n = await card.count();
      for (let i = 0; i < n; i++) {
        page.once('dialog', (d) => d.accept());
        const destroy = page.waitForResponse((r) => r.request().method() === 'DELETE');
        await card.first().getByRole('button', { name: 'Eliminar' }).click();
        await destroy;
      }
      await ctx.close();
    }
  });

  test('a Coordenadora carrega um PDF atribuído ao Consultor e ele persiste', async ({ page, browser, pageErrors }) => {
    test.skip(!hasAuthState('consultant', 'write'), NO_CONSULTANT);
    consultantName = await displayNameOf(browser, 'consultant', 'write');

    await gotoReady(page, '/admin/documentos/criar');
    const form = page.locator('form');
    await form.locator('input[type=file]').setInputFiles({
      name: 'e2e-biblioteca.pdf',
      mimeType: 'application/pdf',
      buffer: PDF,
    });
    await expect(form.getByText('Ficheiro selecionado: e2e-biblioteca.pdf')).toBeVisible();
    // Depois do ficheiro: escolhê-lo preenche o nome com o nome do ficheiro.
    const name = fieldByTitle(form, 'Nome do Documento');
    await name.fill(docName);
    await expect(name).toHaveValue(docName);

    // Privado, sem função: só o utilizador escolhido.
    await expect(form.getByRole('checkbox')).not.toBeChecked();
    await expect(fieldByTitle(form, 'Atribuir a função (opcional)')).toHaveValue('');
    await form.getByText('Pesquisar e selecionar utilizadores...').click();
    await form.getByPlaceholder('Pesquisar utilizadores...').fill(consultantName);
    await form.getByRole('button', { name: consultantName, exact: true }).click();
    await expect(form.getByText('1 utilizador selecionado')).toBeVisible();
    // A lista aberta tapa o botão de gravar: fecha-se com um clique fora dela.
    await name.click();
    await expect(form.getByPlaceholder('Pesquisar utilizadores...')).toBeHidden();
    await expect(form.getByText(consultantName, { exact: true })).toBeVisible();

    const store = page.waitForResponse(
      (r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/admin/documentos',
    );
    await form.getByRole('button', { name: 'Guardar Documento' }).click();
    expect((await store).status()).toBeLessThan(400);
    created = true;
    // LF-1622: a mensagem do servidor ganha ao texto da página (ponto final, não «!»).
    await expect(page.getByText('Documento criado com sucesso.')).toBeVisible();
    // LF-1622: o texto da própria página («…sucesso!», Documents/Create.jsx)
    // não aparece ao lado: um aviso só. Contado já, sem retry (ver credit-manager).
    expect(await page.getByText('Documento criado com sucesso!').count()).toBe(0);
    expect(await page.locator('[data-sonner-toast]').filter({ hasText: /Documento criado com sucesso/ }).count()).toBe(1);

    // Persistência: recarregar a gestão e encontrar o cartão pelo nome.
    await gotoReady(page, '/admin/documentos');
    await page.reload();
    const card = docCard(page, docName);
    await expect(card).toHaveCount(1);
    await expect(card.getByText('Privado', { exact: true })).toBeVisible();
    await expect(card.getByText(`Atribuído a: ${consultantName}`, { exact: true })).toBeVisible();
    expectNoPageErrors(pageErrors);
  });

  test('o Consultor vê o documento em /documentos', async ({ browser }) => {
    test.skip(!hasAuthState('consultant', 'write'), NO_CONSULTANT);
    expect(created, 'o teste anterior tem de ter criado o documento').toBe(true);
    const { ctx, page } = await consultantPage(browser);
    await expect(page.getByText(docName, { exact: true })).toBeVisible();
    await ctx.close();
  });

  test('a Coordenadora apaga o documento e ele desaparece da gestão e do Consultor', async ({ page, browser }) => {
    test.skip(!hasAuthState('consultant', 'write'), NO_CONSULTANT);
    expect(created, 'o primeiro teste tem de ter criado o documento').toBe(true);

    await gotoReady(page, '/admin/documentos');
    const card = docCard(page, docName);
    await expect(card).toHaveCount(1);
    page.once('dialog', (d) => d.accept());
    const destroy = page.waitForResponse(
      (r) => r.request().method() === 'DELETE' && new URL(r.url()).pathname.startsWith('/admin/documentos/'),
    );
    await card.getByRole('button', { name: 'Eliminar' }).click();
    expect((await destroy).status()).toBeLessThan(400);
    created = false;

    // Persistência: depois de recarregar, a lista abre (âncora) sem o documento.
    await gotoReady(page, '/admin/documentos');
    await page.reload();
    await expect(page.getByRole('link', { name: 'Criar Novo Documento' })).toBeVisible();
    await expect(page.locator('div.border-2').first()).toBeVisible();
    await expect(docCard(page, docName)).toHaveCount(0);

    const { ctx, page: consultant } = await consultantPage(browser);
    await expect(consultant.getByText(docName, { exact: true })).toHaveCount(0);
    await ctx.close();
  });
});
