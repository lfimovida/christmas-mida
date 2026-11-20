import fs from 'node:fs';
import { test, expect } from '../../../fixtures/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors } from '../../../helpers/page-errors.helper';

// Os três links públicos que o cliente recebe por email, abertos num browser
// real (LF-100873). Os caminhos do servidor já têm testes PHP (PublicDocsClosedLinkTest,
// BankChoiceTest, RealEstateCpcvTest…): aqui prova-se que a PÁGINA abre, mostra
// o que o cliente precisa e reage ao clique. Sem sessão: são páginas públicas.
//
//   /publico/docs/{token}                  pedido de documentos (crédito)
//   /publico/escolha/{token}               escolha do banco (mapa de simulações)
//   /publico/cpcv-imobiliario/{token}      CPCV assinado (imobiliário)
//
// Os processos vêm do seed sintético e2e/seed/seed-staging-client-links.php,
// que escreve os tokens num JSON. A spec CONSOME dois deles (escolhe um banco;
// envia o CPCV), por isso cada corrida precisa de um seed novo — o seed repõe
// tudo no estado inicial. Sem E2E_CLIENT_LINKS_FILE, ou com o ficheiro em falta
// ou incompleto, a spec FALHA (nunca salta): uma suite verde sem ter aberto
// página nenhuma era o pior resultado possível.

const KEYS = ['docsOpen', 'docsClosed', 'choiceOpen', 'choiceClosed', 'cpcvPending', 'cpcvExpired'] as const;
type Links = Record<(typeof KEYS)[number], string>;

function loadLinks(): Links {
  const file = process.env.E2E_CLIENT_LINKS_FILE?.trim();
  if (!file) {
    throw new Error(
      'E2E_CLIENT_LINKS_FILE não definido: aponta para o JSON que o seed e2e/seed/seed-staging-client-links.php escreve',
    );
  }
  if (!fs.existsSync(file)) {
    throw new Error(`E2E_CLIENT_LINKS_FILE=${file} não existe: corre o seed antes da spec`);
  }
  const links = JSON.parse(fs.readFileSync(file, 'utf8')) as Partial<Links>;
  const missing = KEYS.filter((k) => !links[k] || typeof links[k] !== 'string');
  if (missing.length) throw new Error(`${file} sem os tokens: ${missing.join(', ')} (seed desactualizado?)`);
  return links as Links;
}

// PDF mínimo válido (uma página em branco).
const PDF = Buffer.from(
  '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n' +
    '2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n' +
    '3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\n' +
    'trailer<</Root 1 0 R>>\n%%EOF\n',
);

const UNAVAILABLE = 'Este link já não está disponível';

let links: Links;
test.beforeAll(() => {
  links = loadLinks();
});

test.describe('Link de documentos — /publico/docs', () => {
  test('aberto: a página abre, com os documentos e o controlo de envio', async ({ page, pageErrors }) => {
    await gotoReady(page, `/publico/docs/${links.docsOpen}`);

    await expect(page.getByRole('heading', { level: 1, name: 'Documentos necessários para' })).toBeVisible();
    await expect(page.getByRole('heading', { level: 2, name: 'Análise de Crédito' })).toBeVisible();
    await expect(page.getByText('Olá, Docs Aberto E2E!')).toBeVisible();
    await expect(page.getByText(UNAVAILABLE)).toHaveCount(0);

    // O controlo de envio: o <input type=file> e um botão «Carregar» acessível por cada documento.
    await expect(page.locator('input[type="file"]').first()).toBeAttached();
    await expect(page.getByRole('button', { name: /^Carregar/ }).first()).toBeEnabled();
    expectNoPageErrors(pageErrors, 'docs aberto');
  });

  test('fechado (processo escriturado): diz que o link já não está disponível e não mostra nada do processo', async ({
    page,
    pageErrors,
  }) => {
    await gotoReady(page, `/publico/docs/${links.docsClosed}`);

    await expect(page.getByRole('heading', { level: 1, name: UNAVAILABLE })).toBeVisible();
    await expect(page.getByText('Docs Fechado E2E')).toHaveCount(0);
    await expect(page.locator('input[type="file"]')).toHaveCount(0);
    await expect(page.getByRole('button', { name: /^Carregar/ })).toHaveCount(0);
    expectNoPageErrors(pageErrors, 'docs fechado');
  });
});

test.describe('Link de escolha do banco — /publico/escolha', () => {
  test.describe.configure({ mode: 'serial' });

  test('mapa de 2 bancos: duas colunas; escolher um regista a escolha e bloqueia a página', async ({
    page,
    pageErrors,
  }) => {
    await gotoReady(page, `/publico/escolha/${links.choiceOpen}`);

    await expect(page.getByRole('heading', { level: 1, name: 'Simulações e Comparações' })).toBeVisible();
    // Duas colunas de banco no cabeçalho do mapa, e uma opção selecionável em cada.
    const columns = page.locator('table thead th button');
    await expect(columns).toHaveCount(2);
    await expect(columns.nth(0)).toHaveText('CGD');
    await expect(columns.nth(1)).toHaveText('BPI');
    await expect(page.getByRole('button', { name: 'Selecionar CGD' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Selecionar BPI' })).toBeVisible();
    await expect(page.getByText('A tua escolha')).toHaveCount(0);

    // Sem escolha, não se pode confirmar.
    await expect(page.getByRole('button', { name: /^Avançar com a escolha do banco/ })).toBeDisabled();

    await page.getByRole('button', { name: 'Selecionar CGD' }).click();
    const advance = page.getByRole('button', { name: 'Avançar com a escolha do banco CGD' });
    await expect(advance).toBeEnabled();
    await advance.click();

    const dialog = page.getByRole('dialog');
    await expect(dialog.getByRole('heading', { name: 'Confirmar a escolha?' })).toBeVisible();
    await dialog.getByRole('button', { name: 'Confirmar escolha' }).click();

    // Escolha registada: o aviso, e as opções de escolher desaparecem.
    await expect(page.getByText(/A tua escolha — CGD — foi registada/)).toBeVisible();
    await expect(page.getByRole('button', { name: /^Selecionar / })).toHaveCount(0);
    expectNoPageErrors(pageErrors, 'escolha do banco');
  });

  test('depois de usado: o mesmo link continua a mostrar a escolha, sem deixar escolher outra vez', async ({
    page,
  }) => {
    await gotoReady(page, `/publico/escolha/${links.choiceOpen}`);

    await expect(page.getByText(/A tua escolha — CGD — foi registada/)).toBeVisible();
    await expect(page.getByRole('button', { name: /^Selecionar / })).toHaveCount(0);
    await expect(page.getByRole('button', { name: /^Avançar com a escolha do banco/ })).toHaveCount(0);
  });

  test('fechado (processo cancelado): diz que o link já não está disponível, sem mapa nem opções', async ({
    page,
    pageErrors,
  }) => {
    await gotoReady(page, `/publico/escolha/${links.choiceClosed}`);

    await expect(page.getByRole('heading', { level: 1, name: UNAVAILABLE })).toBeVisible();
    await expect(page.getByText('Escolha Fechada E2E')).toHaveCount(0);
    await expect(page.locator('table')).toHaveCount(0);
    await expect(page.getByRole('button', { name: /^Selecionar / })).toHaveCount(0);
    expectNoPageErrors(pageErrors, 'escolha fechada');
  });
});

test.describe('Link do CPCV assinado — /publico/cpcv-imobiliario', () => {
  test.describe.configure({ mode: 'serial' });

  test('pendente: pede o CPCV; enviar um PDF passa a «recebido»', async ({ page, pageErrors }) => {
    await gotoReady(page, `/publico/cpcv-imobiliario/${links.cpcvPending}`);

    await expect(page.getByRole('heading', { level: 1, name: 'Envia-nos o CPCV assinado' })).toBeVisible();
    await expect(page.getByText('Olá, Comprador E2E!')).toBeVisible();
    await expect(page.getByText('Rua E2E Links 1, Vila Sintética')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Enviar CPCV assinado' })).toBeEnabled();

    await page.locator('input#file').setInputFiles({ name: 'cpcv-e2e.pdf', mimeType: 'application/pdf', buffer: PDF });
    await page.getByRole('button', { name: 'Enviar CPCV assinado' }).click();

    await expect(page.getByRole('heading', { level: 1, name: 'Recebemos o teu CPCV' })).toBeVisible();
    await expect(page.getByText('cpcv-e2e.pdf')).toBeVisible();
    // Ainda dá para corrigir um ficheiro errado, enquanto o consultor não o confirma.
    await expect(page.getByRole('button', { name: 'Substituir o documento' })).toBeVisible();
    expectNoPageErrors(pageErrors, 'cpcv pendente → recebido');
  });

  test('recebido: ao voltar ao link, a página continua em «recebido»', async ({ page }) => {
    await gotoReady(page, `/publico/cpcv-imobiliario/${links.cpcvPending}`);

    await expect(page.getByRole('heading', { level: 1, name: 'Recebemos o teu CPCV' })).toBeVisible();
    await expect(page.getByText('cpcv-e2e.pdf')).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Envia-nos o CPCV assinado' })).toHaveCount(0);
  });

  test('expirado (pedido substituído): o link já não está ativo e não aceita ficheiros', async ({
    page,
    pageErrors,
  }) => {
    await gotoReady(page, `/publico/cpcv-imobiliario/${links.cpcvExpired}`);

    await expect(page.getByRole('heading', { level: 1, name: 'Este link já não está ativo' })).toBeVisible();
    await expect(page.getByText('Antigo Comprador E2E')).toHaveCount(0);
    await expect(page.locator('input[type="file"]')).toHaveCount(0);
    await expect(page.getByRole('button', { name: /CPCV/ })).toHaveCount(0);
    expectNoPageErrors(pageErrors, 'cpcv expirado');
  });
});
