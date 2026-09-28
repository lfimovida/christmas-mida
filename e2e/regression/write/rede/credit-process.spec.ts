import { test, expect } from '../../../fixtures/test';
import { gotoReady, waitForInertiaReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors } from '../../../helpers/page-errors.helper';
import { fieldByTitle } from '../../../helpers/form.helper';
import { birthDateForAge, e2eEmail, e2eName, e2ePhone } from '../../../helpers/test-data.helper';

// Processo de crédito criado pelo Consultor. O caminho real da rede comercial é
// o assistente de emissão (/proposta/…), não o formulário /processos/criar
// (ver o E2E-1 no fim). Sem limpeza: nenhum papel apaga um processo pela UI;
// os processos ficam na staging, reconhecíveis pelo prefixo «E2E ».

// PDF mínimo válido (uma página em branco) — o upload aceita pdf/jpg/jpeg/png.
const PDF = Buffer.from(
  '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n' +
    '2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n' +
    '3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\n' +
    'trailer<</Root 1 0 R>>\n%%EOF\n',
);
const pdf = (name: string) => ({ name, mimeType: 'application/pdf', buffer: PDF });

// A etapa onde o processo fica depois de emitido (o email RGPD sai logo).
const STAGE_RGPD = '/processos/etapa/RGPD%20enviado';

// Consultor e Formando: os dois emitem pelo assistente (nenhum deles tem
// «Criar Novo Processo» em /processos — ver regression/rede/process-hub).
// O Formando está SEMPRE em modo de simulação (MockModeService::
// isMockModeEnabled): o assistente corre até ao fim e diz «emitida», mas nada
// é gravado — o ecrã avisa «Dados não são reais». É por desenho; o teste
// prova as duas coisas.
for (const [role, persists] of [
  ['consultant', true],
  ['trainee', false],
] as const) {
  test.describe(`Processo de crédito — ${role} emite com o CC carregado`, () => {
    test.describe.configure({ mode: 'serial' });
    test.use({ role });

    const client = e2eName('Cliente Crédito');
    const clientEmail = e2eEmail('cliente-credito');
    const phone = e2ePhone();
    const front = 'e2e-cc-frente.pdf';
    const back = 'e2e-cc-verso.pdf';

    test('emite a proposta de financiamento e carrega o Cartão de Cidadão', async ({ page, pageErrors }) => {
      const toasts = page.getByRole('region', { name: /Notifications/ });

      // 1. Sector de negócio
      await gotoReady(page, '/proposta/sector-de-negocio');
      // A opção é uma caixa que alterna: `check()` (idempotente) e confirmar,
      // senão um segundo clique desmarca-a e «Seguinte» fica no mesmo ecrã.
      // A caixa não tem nome acessível (o texto é um <span> ao lado — C2).
      const sector = page
        .getByText('Financiamentos', { exact: true })
        .locator('xpath=preceding-sibling::input[@type="checkbox"]');
      await sector.check();
      await expect(sector).toBeChecked();
      await page.getByRole('button', { name: 'Seguinte' }).click();

      // 2. 1.º titular, sem 2.º titular
      await page.waitForURL(/\/proposta\/financiamentos\/primeiro-titular$/);
      const form = page.locator('form');
      await fieldByTitle(form, 'NOME DO CLIENTE').fill(client);
      await fieldByTitle(form, 'Data de nascimento').fill(birthDateForAge(35));
      await fieldByTitle(form, 'E-mail').fill(clientEmail);
      await fieldByTitle(form, 'Contato Telefónico').fill(phone);
      await form.getByText('Não', { exact: true }).click();
      await form.getByRole('button', { name: 'Seguinte' }).click();

      // 3. Dados do financiamento (só o capital é obrigatório)
      await page.waitForURL(/\/proposta\/financiamentos\/dados-financiamento$/);
      await fieldByTitle(form, 'Capital requisitado').fill('150000');
      await form.getByRole('button', { name: 'Seguinte' }).click();

      // 4. Documento de identificação: CC = frente + verso. Cada lado é enviado
      //    logo ao ser escolhido (POST /proposta/upload-cc) e fica em sessão até
      //    à emissão. Na staging o passo é opcional, mas carregamos os dois.
      await page.waitForURL(/\/proposta\/financiamentos\/carregar-cc$/);
      await expect(page.getByRole('heading', { name: 'Carregar Documentos de Identificação' })).toBeVisible();
      await expect(form.getByText(client)).toBeVisible();

      const side = (label: string) => form.getByText(label, { exact: true }).locator('xpath=..');
      await side('Frente do CC').locator('input[type=file]').setInputFiles(pdf(front));
      await expect(toasts.getByText('Cartão de Cidadão frente carregado com sucesso!')).toBeVisible();
      await expect(side('Frente do CC').getByText(front)).toBeVisible();

      await side('Verso do CC').locator('input[type=file]').setInputFiles(pdf(back));
      await expect(toasts.getByText('Cartão de Cidadão verso carregado com sucesso!')).toBeVisible();
      await expect(side('Verso do CC').getByText(back)).toBeVisible();

      // 5. Emitir: o assistente leva à etapa «RGPD enviado», com o processo lá.
      const emit = page.waitForResponse(
        (r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/proposta/financiamentos/emitir-post',
      );
      await form.getByRole('button', { name: 'Enviar Proposta' }).click();
      expect((await emit).status()).toBeLessThan(400);
      await page.waitForURL((u) => u.pathname === STAGE_RGPD);
      await expect(toasts.getByText('Proposta de financiamento emitida com sucesso!')).toBeVisible();
      // A etapa lista os processos mais antigos primeiro e só uma página deles
      // (as corridas anteriores deixam lá os seus): pesquisa-se pelo nome.
      await page.getByPlaceholder('Nome do cliente ou GC...').locator('visible=true').fill(client);
      const card = page.getByRole('heading', { name: client, level: 3 }).locator('visible=true');
      if (persists) {
        await expect(card).toBeVisible();
      } else {
        // Âncora: a pesquisa correu e não encontrou nada; o hub avisa o modo.
        await expect(page.getByRole('heading', { name: 'Sem resultados', level: 3 })).toBeVisible();
        await expect(card).toHaveCount(0);
        await gotoReady(page, '/processos');
        await expect(page.getByText('Dados não são reais.')).toBeVisible();
      }
      expectNoPageErrors(pageErrors);
    });

    test('o processo persiste: aparece na etapa depois de recarregar e o detalhe mostra o cliente', async ({
      page,
      pageErrors,
    }) => {
      test.skip(!persists, 'Formando: modo de simulação, nada é gravado (ver o teste anterior)');
      await gotoReady(page, STAGE_RGPD);
      await page.reload();
      await waitForInertiaReady(page);
      // A página desenha a pesquisa duas vezes (layouts móvel e desktop).
      await page.getByPlaceholder('Nome do cliente ou GC...').locator('visible=true').fill(client);
      const card = page.getByRole('heading', { name: client, level: 3 }).locator('visible=true');
      await expect(card).toBeVisible();

      await card.click();
      await page.waitForURL(/\/processos\/detalhe\/\d+/);
      const detailPath = new URL(page.url()).pathname;
      await gotoReady(page, detailPath);

      // Âncoras positivas: o titular e o capital gravados, à espera do RGPD.
      await expect(page.getByRole('textbox', { name: 'Nome completo' })).toHaveValue(client);
      await expect(page.getByRole('textbox', { name: 'cliente@email.pt' })).toHaveValue(clientEmail);
      await expect(page.getByText('150000.00€')).toBeVisible();
      await expect(page.getByRole('heading', { name: 'RGPD pendente', level: 3 })).toBeVisible();

      // O CC carregado NÃO aparece ao Consultor: é decisão de produto (H8 /
      // LF-253 — a rede comercial submete documentos mas não os vê;
      // canViewDocuments=false). E o cartão «Outros Documentos» (upload no
      // detalhe, POST /processos/{id}/documents) só abre depois de o cliente
      // aceitar o RGPD, o que a UI da staging não permite simular ao Consultor —
      // por isso não há segundo upload aqui. Se H8 mudar, este bloco falha: é
      // de propósito, actualizar o teste.
      await expect(page.getByText(front)).toHaveCount(0);
      await expect(page.getByText(back)).toHaveCount(0);
      expectNoPageErrors(pageErrors);
    });
  });
}

// E2E-1 — o formulário /processos/criar NÃO é oferecido ao Consultor (sem
// botão em /processos), mas abre por URL directo: o GET dá 200 com o
// formulário, o POST dá 403 (ProcessManagementController::store só aceita
// CreditManager, CEO, DE, DDJ, coordenadores…) e o ecrã não diz nada.
// Não é falta de estrutura da conta: a decisão é só pelo papel
// (`$canCreateProcesso`), igual no create() e no store() — só que o create()
// não recusa. Correcção esperada: o GET recusar como o POST.
test.describe('E2E-1 — /processos/criar e o Consultor', () => {
  test.use({ role: 'consultant' });

  test.fixme('E2E-1 — o formulário /processos/criar é recusado ao Consultor, como o POST', async ({ page }) => {
    const res = await page.goto('/processos/criar');
    // Âncora: o servidor respondeu com uma página.
    await expect(page.locator('body')).not.toBeEmpty();
    expect(res?.status()).toBe(403);
    await expect(page.getByRole('button', { name: 'Criar Processo' })).toHaveCount(0);
  });
});
