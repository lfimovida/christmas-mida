import type { Locator, Page } from '@playwright/test';
import { test, expect } from '../../../fixtures/test';
import { gotoReady, waitForInertiaReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors } from '../../../helpers/page-errors.helper';
import { fieldByTitle } from '../../../helpers/form.helper';
import { credentials } from '../../../helpers/env';
import { displayNameOf } from '../../../helpers/session.helper';
import { openDetailTab } from '../../../helpers/process-detail.helper';
import { birthDateForAge, e2eEmail, e2eName, e2ePhone } from '../../../helpers/test-data.helper';

// Fluxos das Gestoras de Crédito sobre UM processo criado aqui:
//   Super Gestora (CreditManager) cria-o em nome do Consultor de teste →
//   o portão RGPD recusa avançar → atribui-o à Gestora (CreditTeamManager) →
//   a Gestora vê-o (e só o que o papel dela oferece) → a Super Gestora
//   descontinua-o.
//
// O que NÃO está aqui, e porquê (medido no código de main, que é o que a
// staging corre):
//   - «Registo manual de RGPD» (PR #94, f8cf102c2) NÃO está em main: não há
//     rota nem UI. Sem ele, o RGPD só se aceita na página pública
//     /public/rgpd/{token}, e o token só existe no email ao cliente (na
//     staging, no log) — a UI do processo não o mostra. Não se lê da BD.
//   - Por isso também não há validação de documentos: o pedido de documentos
//     (e o token de /publico/docs/…) só nasce quando todos os titulares
//     aceitam o RGPD. «Aprovar selecionados» fica sem cobertura até haver
//     forma de aceitar o RGPD pela UI da staging.
//   - Avançar para uma etapa «normal» (ex.: «Crédito Aprovado») é recusado
//     pelo portão RGPD — é isso que se afirma. A única mudança de etapa
//     possível num processo com RGPD pendente é fechá-lo (Descontinuado /
//     Cancelado, isentos do portão), e é essa que se grava.
//
// Sem limpeza: nenhum papel apaga um processo de crédito pela UI; o processo
// fica na staging, descontinuado, com o prefixo «E2E ».

const client = e2eName('Cliente GC');
const clientEmail = e2eEmail('cliente-gc');
const phone = e2ePhone();
/** /processos/detalhe/<id> do processo criado no 1.º teste. */
let detailPath = '';

/**
 * O cartão (mobile e desktop desenham ambos; só um está visível) com este
 * título. Desde o LF-100369 (paleta única, separadores) os cartões são
 * `bg-white rounded-2xl … shadow-sm` e o da etapa tem um <h2>, os
 * intervenientes um <h3>: o nível não conta, o cartão é o primeiro antepassado
 * branco arredondado.
 */
function card(page: Page, title: string): Locator {
  return page
    .getByRole('heading', { name: title, exact: true })
    .locator('visible=true')
    .locator('xpath=ancestor::div[contains(@class,"rounded-2xl") and contains(@class,"bg-white")][1]');
}

/** A caixa (sr-only, com nome) de uma etapa no cartão «Em que etapa se encontra o processo?». */
function stageBox(page: Page, stage: string): Locator {
  return card(page, STAGE_CARD).getByRole('checkbox', { name: stage, exact: true });
}

/** Escolhe uma etapa: clica no rótulo (a caixa é sr-only). */
async function pickStage(page: Page, stage: string): Promise<void> {
  await stageBox(page, stage).locator('xpath=ancestor::label[1]').click();
}

const STAGE_CARD = 'Em que etapa se encontra o processo?';
const STAGE_RGPD = '/processos/etapa/RGPD%20enviado';

test.describe.configure({ mode: 'serial' });

test.describe('Super Gestora de Crédito — cria, esbarra no RGPD, atribui', () => {
  test.use({ role: 'creditManager' });

  test('cria um processo em nome do Consultor em /processos/criar e ele persiste', { tag: '@predeploy' }, async ({ page, pageErrors }) => {
    const consultant = credentials('consultant', 'write');
    test.skip(!consultant, 'Sem credenciais do Consultor (o processo é associado a ele)');

    await gotoReady(page, '/processos/criar');
    // LF-100693: o texto também está na migalha de pão; afirma-se o título.
    await expect(page.getByRole('heading', { level: 1, name: 'CRIAR NOVO PROCESSO DE CRÉDITO' })).toBeVisible();

    // «Associar Agente»: a lista traz nome + email. Procura-se pelo email da
    // conta de teste (lido do ambiente) — um só resultado, sem depender do nome.
    await expect(page.getByRole('heading', { name: 'Associar Agente' })).toBeVisible();
    await page.getByPlaceholder('Pesquisar por nome ou email...').fill(consultant!.email);
    const agents = page.locator('label').filter({ has: page.locator('input[type=radio][name=creator_id]') });
    const agent = agents.filter({ hasText: consultant!.email.toLowerCase() });
    await expect(agent).toHaveCount(1);
    const agentName = (await agent.locator('span.font-medium').innerText()).trim();
    await agent.locator('input[type=radio]').check();
    await expect(agent.locator('input[type=radio]')).toBeChecked();

    await fieldByTitle(page, 'Nome do Cliente').fill(client);
    await fieldByTitle(page, 'Data de Nascimento').fill(birthDateForAge(40));
    await fieldByTitle(page, 'Email').fill(clientEmail);
    await fieldByTitle(page, 'Telefone').fill(phone);
    await fieldByTitle(page, /^Capital Requisitado/).fill('180000');

    const store = page.waitForResponse(
      (r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/processos/criar',
    );
    await page.getByRole('button', { name: 'Criar Processo' }).click();
    expect((await store).status()).toBeLessThan(400);
    await page.waitForURL(/\/processos\/detalhe\/\d+$/);
    detailPath = new URL(page.url()).pathname;
    await waitForInertiaReady(page);
    // O flash «Processo criado com sucesso!» do store não é desenhado (nenhum
    // layout lê flash.success — a família do D1); a prova é a página seguinte.
    // Os campos do titular estão no separador «Titulares» (LF-100369 F6).
    await openDetailTab(page, 'Titulares');
    await expect(page.getByRole('textbox', { name: 'Nome completo' })).toHaveValue(client);

    // Persistência: depois de recarregar (o separador fica no ?tab=), o
    // titular; no «Resumo», o capital e o agente.
    await page.reload();
    await waitForInertiaReady(page);
    await expect(page.getByRole('textbox', { name: 'Nome completo' })).toHaveValue(client);
    await expect(page.getByRole('textbox', { name: 'cliente@email.pt' })).toHaveValue(clientEmail);
    await openDetailTab(page, 'Resumo');
    await expect(page.getByText('180 000,00 €')).toBeVisible();
    // Criador = responsável = o agente escolhido: um só cartão com os dois papéis.
    await expect(card(page, 'Responsável / Submetido por').getByText(agentName, { exact: true })).toBeVisible();
    // A criação pela equipa dispara logo o pedido de RGPD (dispatchForProposal):
    // o processo nasce em «RGPD enviado», à espera do cliente.
    await expect(page.getByRole('heading', { name: 'RGPD pendente', level: 3 })).toBeVisible();
    await expect(stageBox(page, 'RGPD enviado')).toBeChecked();
    expectNoPageErrors(pageErrors);
  });

  test('o portão RGPD recusa avançar para «Crédito Aprovado» e a etapa não muda', { tag: '@predeploy' }, async ({ page, pageErrors }) => {
    test.skip(!detailPath, 'O processo do 1.º teste não foi criado');
    await gotoReady(page, detailPath);
    await expect(stageBox(page, 'RGPD enviado')).toBeChecked();

    await pickStage(page, 'Crédito Aprovado');
    await expect(stageBox(page, 'Crédito Aprovado')).toBeChecked();
    const save = page.waitForResponse(
      (r) => r.request().method() === 'PATCH' && new URL(r.url()).pathname.endsWith('/stage-detail'),
    );
    await card(page, STAGE_CARD).getByRole('button', { name: 'Guardar' }).click();
    await save;
    // ensureRgpdConsentAllowsStage: a mensagem nomeia o titular em falta.
    await expect(
      page
        .getByRole('region', { name: /Notifications/ })
        .getByText(
          `Não é possível avançar com esta proposta enquanto o RGPD não for aceite por todos os titulares. Em falta: ${client}.`,
        ),
    ).toBeVisible();
    // A página volta à etapa gravada…
    await expect(stageBox(page, 'RGPD enviado')).toBeChecked();
    // …e o servidor também (recarregar).
    await page.reload();
    await waitForInertiaReady(page);
    await expect(stageBox(page, 'RGPD enviado')).toBeChecked();
    await expect(stageBox(page, 'Crédito Aprovado')).not.toBeChecked();

    // A recusa é um erro de validação (422 → redirect): a página regista-o na
    // consola (Detail.jsx, onError) — é o único erro esperado.
    expect(pageErrors.http).toEqual([]);
    expect(pageErrors.pageErrors).toEqual([]);
    expect(pageErrors.console.every((m) => m.startsWith('Error saving stage: stage'))).toBe(true);
  });

  test('o processo está em «Sem Gestor(a) de Crédito» e é atribuído à Gestora de Crédito', async ({
    page,
    browser,
    pageErrors,
  }) => {
    test.skip(!detailPath, 'O processo do 1.º teste não foi criado');
    test.skip(!credentials('creditTeamManager', 'write'), 'Sem credenciais da Gestora de Crédito');
    const gcName = await displayNameOf(browser, 'creditTeamManager', 'write');

    // Fila de triagem: criado em nome de um Consultor, nasce sem GC
    // (ProcessAssignmentService::creditManagerOnCreate só guarda o processo a
    // quem é, ela própria, gestora).
    await gotoReady(page, '/processos/gestor-credito/por-atribuir');
    await expect(page.getByText('Sem Gestor(a) de Crédito').locator('visible=true').first()).toBeVisible();
    await page.getByPlaceholder('Nome do cliente ou GC...').locator('visible=true').fill(client);
    await expect(page.getByRole('heading', { name: client, level: 3 }).locator('visible=true')).toBeVisible();

    await gotoReady(page, detailPath);
    const gc = card(page, 'Gestor(a) de Crédito');
    await expect(gc.getByText('Por atribuir', { exact: true })).toBeVisible();
    await gc.getByRole('button', { name: 'Atribuir' }).click();
    await gc.getByRole('combobox').selectOption({ label: gcName });
    const assign = page.waitForResponse(
      (r) => r.request().method() === 'POST' && new URL(r.url()).pathname.endsWith('/gestora-credito'),
    );
    await gc.getByRole('button', { name: 'Guardar' }).click();
    expect((await assign).status()).toBeLessThan(400);
    await expect(
      // LF-1622: a mensagem do servidor ganha (ProcessManagementController::updateCreditManager).
      page.getByRole('region', { name: /Notifications/ }).getByText(`Gestor(a) de Crédito atribuída: ${gcName}.`),
    ).toBeVisible();
    // LF-1622: UM aviso só. Contado já (sem esperar): o duplicado nasceria no
    // mesmo instante, e um toHaveCount com retry passava quando ele expirasse.
    expect(
      await page.locator('[data-sonner-toast]').filter({ hasText: /Gestor\(a\) de Crédito (atualizada|atribuída)/ }).count(),
    ).toBe(1);
    // Sem responsável, a página ofereceria a GC também como responsável — aqui
    // o responsável é o Consultor, e a pergunta não aparece.
    await expect(page.getByText('Definir também como responsável?')).toHaveCount(0);

    await page.reload();
    await waitForInertiaReady(page);
    await expect(card(page, 'Gestor(a) de Crédito').getByText(gcName, { exact: true })).toBeVisible();
    await expect(card(page, 'Gestor(a) de Crédito').getByText('Histórico de atribuições (1)')).toBeVisible();

    // E saiu da fila de triagem.
    await gotoReady(page, '/processos/gestor-credito/por-atribuir');
    await expect(page.getByText('Sem Gestor(a) de Crédito').locator('visible=true').first()).toBeVisible();
    // A pesquisa filtra a lista já carregada: o estado vazio é o sinal de que
    // filtrou (e não de que a lista ainda não chegou).
    await page.getByPlaceholder('Nome do cliente ou GC...').locator('visible=true').fill(client);
    await expect(
      page.getByText(`Nenhum processo desta lista corresponde a «${client}».`).locator('visible=true'),
    ).toBeVisible();
    await expect(page.getByRole('heading', { name: client, level: 3 })).toHaveCount(0);
    expectNoPageErrors(pageErrors);
  });
});

test.describe('Gestora de Crédito — vê os processos atribuídos a ela', () => {
  test.use({ role: 'creditTeamManager' });

  test('o painel de processos abre sem o agrupamento por GC nem a fila de triagem', async ({ page, pageErrors }) => {
    await gotoReady(page, '/processos');
    // Âncora positiva: o painel dela, com as etapas.
    await expect(page.getByText('PROCESSOS DE CRÉDITO', { exact: true })).toBeVisible();
    await expect(page.getByText('POR ETAPA', { exact: true })).toBeVisible();
    // canViewCreditManagerGrouping: só CEO, Super Gestora e DDJ veem o
    // agrupamento «Por Gestor(a) de Crédito» e a fila «à espera de Gestor(a)» —
    // à Gestora não são oferecidos, e a rota da fila dá 404.
    await expect(page.getByText('POR GESTOR(A) DE CRÉDITO', { exact: true })).toHaveCount(0);
    await expect(page.getByText(/à espera de Gestor\(a\) de Crédito/)).toHaveCount(0);
    expectNoPageErrors(pageErrors);

    const res = await page.goto('/processos/gestor-credito/por-atribuir');
    expect(res?.status()).toBe(404);
  });

  test('abre o processo que lhe foi atribuído, sem poder mudar a GC', async ({ page, pageErrors }) => {
    test.skip(!detailPath, 'O processo do 1.º teste não foi criado');
    // Âmbito da Gestora (getFilteredProposalsQuery): credit_manager_id = ela,
    // ou criado/atribuído a ela. O processo entrou pelo teste anterior.
    await gotoReady(page, STAGE_RGPD);
    // A etapa lista os mais antigos primeiro: pesquisa-se pelo nome.
    await page.getByPlaceholder('Nome do cliente ou GC...').locator('visible=true').fill(client);
    const row = page.getByRole('heading', { name: client, level: 3 }).locator('visible=true');
    await expect(row).toBeVisible();
    await row.click();
    // A lista liga pelo NÚMERO do processo (N° GC 50xx); o redirect da criação
    // usa o id. /processos/detalhe/{x} aceita os dois (number OR id) — por isso
    // a identidade prova-se pelo cliente, não pela morada.
    await page.waitForURL(/\/processos\/detalhe\/\d+/);
    await waitForInertiaReady(page);

    await openDetailTab(page, 'Titulares');
    await expect(page.getByRole('textbox', { name: 'Nome completo' })).toHaveValue(client);
    await openDetailTab(page, 'Resumo');
    const gc = card(page, 'Gestor(a) de Crédito');
    await expect(gc).toBeVisible();
    // canAssignGc: só CEO / Super Gestora / DDJ — ela vê-se como GC, sem «Alterar».
    await expect(gc.getByRole('button', { name: /Alterar|Atribuir/ })).toHaveCount(0);
    expectNoPageErrors(pageErrors);
  });
});

test.describe('Super Gestora de Crédito — fecha o processo', () => {
  test.use({ role: 'creditManager' });

  // LF-100700 (validation): tagged too, so the pre-deploy smoke closes the process it creates.
  test('descontinua o processo com motivo e a etapa fica gravada', { tag: '@predeploy' }, async ({ page, pageErrors }) => {
    test.skip(!detailPath, 'O processo do 1.º teste não foi criado');
    await gotoReady(page, detailPath);
    await expect(stageBox(page, 'RGPD enviado')).toBeChecked();

    await pickStage(page, 'Descontinuado');
    await card(page, STAGE_CARD).getByRole('button', { name: 'Guardar' }).click();
    // O motivo é obrigatório (mín. 5) e segue no email ao cliente.
    const modal = page.getByRole('heading', { name: 'Motivo para descontinuar o processo' }).locator('xpath=..');
    await expect(modal).toBeVisible();
    const confirm = modal.getByRole('button', { name: 'Confirmar e notificar cliente' });
    await expect(confirm).toBeDisabled();
    await modal.getByRole('textbox').fill('teste automático E2E');
    await expect(confirm).toBeEnabled();
    const save = page.waitForResponse(
      (r) => r.request().method() === 'PATCH' && new URL(r.url()).pathname.endsWith('/stage-detail'),
    );
    await confirm.click();
    expect((await save).status()).toBeLessThan(400);
    await expect(page.getByRole('region', { name: /Notifications/ }).getByText(/^Processo guardado/)).toBeVisible();

    await page.reload();
    await waitForInertiaReady(page);
    await expect(stageBox(page, 'Descontinuado')).toBeChecked();
    await expect(stageBox(page, 'RGPD enviado')).not.toBeChecked();
    expectNoPageErrors(pageErrors);
  });
});
