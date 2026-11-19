import type { Page } from '@playwright/test';
import { test, expect } from '../../../fixtures/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors } from '../../../helpers/page-errors.helper';
import { e2eName } from '../../../helpers/test-data.helper';

// LF-100907 (E2E do PR #1240, LF-1772 fatia 1): «Comunicações» no processo de
// imobiliário — uma linha do tempo (WhatsApp + emails), filtros Tudo /
// WhatsApp / Email, e a janela de 24 h da Meta, aplicada no SERVIDOR: sem
// mensagem do cliente nas últimas 24 h só sai um modelo, e o texto do modelo é
// o do servidor (o `body` do browser não conta). Fase 1: nada é enviado.
//
// Precisa de uma staging com WHATSAPP_TEAMS_ENABLED e do processo do seed
// e2e/seed/seed-staging-wa-comms.php (dono = a conta CEO de escrita), que a
// cada corrida apaga as mensagens desse processo (janela FECHADA) e deixa um
// lembrete por email. O id vai em E2E_WRITE_WA_COMMS_PROCESS_ID; sem ele o
// ficheiro é SALTADO (a staging da nocturna não tem a flag). Corre o seed
// antes de cada corrida: a própria spec abre a janela (mensagem simulada).

const PROCESS_ID = process.env.E2E_WRITE_WA_COMMS_PROCESS_ID?.trim() || '';
const SIMULATED = 'Simulação — não enviado';
const REMINDER_SUBJECT = 'Assunto: E2E Comunicações — lembrete de teste';
// LF-1771: o painel vive no separador «Comunicações» do detalhe do imóvel.
const path = () => `/imobiliario/processos/detalhe/${PROCESS_ID}?tab=comunicacoes`;
const sendRoute = () => `/whatsapp-equipas/imobiliario/${PROCESS_ID}/mensagens`;

/** POST com a sessão da página (cookie + X-XSRF-TOKEN), como o Inertia faz; sem seguir o redirect. */
async function postAsPage(page: Page, url: string, data: Record<string, string>) {
  const xsrf = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '';
  return page.request.post(url, {
    headers: { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) },
    form: data,
    maxRedirects: 0,
  });
}

test.describe('Comunicações do processo de imobiliário — CEO', () => {
  test.use({ role: 'ceo' });
  test.describe.configure({ mode: 'serial' });
  test.skip(!PROCESS_ID, 'Sem E2E_WRITE_WA_COMMS_PROCESS_ID (staging com a flag + seed-staging-wa-comms.php)');

  test('janela fechada: só modelo; o servidor recusa texto livre e modelos de outra equipa', async ({ page, pageErrors }) => {
    await gotoReady(page, path());
    const panel = page.getByTestId('team-whatsapp-panel');
    await expect(panel).toHaveAttribute('aria-label', 'Comunicações Imobiliário');
    await expect(panel.getByTestId('team-whatsapp-window'), 'o seed apaga as mensagens: a janela começa fechada').toHaveAttribute('data-open', 'false');
    await expect(panel.getByTestId('team-whatsapp-window')).toContainText('só pode enviar um modelo');

    // O ecrã já escolheu um modelo e não deixa escolher texto livre. Since the
    // #1240 validation (bcb1d5289) a template is shown as fixed text with a
    // «não se altera» note, and the free-text box is not rendered at all.
    const select = panel.getByTestId('team-whatsapp-template');
    await expect(select).not.toHaveValue('');
    await expect(select.locator('option[value=""]')).toBeDisabled();
    await expect(panel.getByTestId('team-whatsapp-template-text')).not.toBeEmpty();
    await expect(panel.getByTestId('team-whatsapp-template-fixed')).toHaveText('O texto do modelo não se altera: é o que a Meta aprova.');
    await expect(panel.getByLabel('Mensagem para o cliente')).toHaveCount(0);

    // Linha do tempo: só o lembrete por email; o WhatsApp está vazio.
    const timeline = panel.getByTestId('team-communications-timeline');
    const filters = timeline.getByRole('group', { name: 'Filtrar por canal' });
    await expect(filters.getByRole('button', { name: 'Tudo' })).toHaveAttribute('aria-pressed', 'true');
    await expect(timeline.locator('li[data-channel="email"]').filter({ hasText: REMINDER_SUBJECT })).toHaveCount(1);
    await expect(timeline.locator('li[data-channel="whatsapp"]')).toHaveCount(0);
    await filters.getByRole('button', { name: 'WhatsApp' }).click();
    await expect(timeline.getByText('Ainda não há comunicações neste canal.')).toBeVisible();
    await filters.getByRole('button', { name: 'Email' }).click();
    await expect(timeline.locator('li[data-channel="email"]').filter({ hasText: REMINDER_SUBJECT })).toHaveCount(1);

    // Por fora do ecrã: texto livre com a janela fechada, e um modelo dos
    // Seguros, são recusados (redirect de volta com erro) e nada é gravado.
    for (const data of [{ body: e2eName('WA texto livre fora da janela') }, { template: 'apolice_emitida' }, { template: 'nao_existe' }]) {
      const res = await postAsPage(page, sendRoute(), data);
      expect(res.status(), JSON.stringify(data)).toBe(302);
    }
    await page.reload();
    await expect(page.getByTestId('team-communications-timeline').locator('li[data-channel="whatsapp"]')).toHaveCount(0);
    expectNoPageErrors(pageErrors);
  });

  test('um modelo sai com o texto do servidor, em cima na linha do tempo', async ({ page, pageErrors }) => {
    await gotoReady(page, path());
    const panel = page.getByTestId('team-whatsapp-panel');
    await panel.getByTestId('team-whatsapp-template').selectOption('lembrete_acao');
    // Preenchido no servidor: primeiro nome do proprietário (fixed text, no box).
    await expect(panel.getByTestId('team-whatsapp-template-text')).toHaveText(/^Olá Proprietária! O processo de mediação do seu imóvel aguarda/);

    const sent = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === sendRoute());
    await panel.getByRole('button', { name: 'Enviar' }).click();
    expect((await sent).status()).toBeLessThan(400);

    const timeline = panel.getByTestId('team-communications-timeline');
    const first = timeline.locator('li').first();
    await expect(first).toHaveAttribute('data-channel', 'whatsapp');
    await expect(first).toHaveAttribute('data-direction', 'outbound');
    await expect(first).toContainText('O processo de mediação do seu imóvel aguarda');
    await expect(first.getByTestId('team-whatsapp-status')).toHaveText(SIMULATED);

    // O `body` que o browser junta a um modelo não conta: grava-se o do modelo.
    const tampered = e2eName('WA corpo do browser');
    const res = await postAsPage(page, sendRoute(), { template: 'cpcv_assinado', body: tampered });
    expect(res.status()).toBe(302);
    await page.reload();
    const tl = page.getByTestId('team-communications-timeline');
    await expect(tl.getByText(tampered)).toHaveCount(0);
    await expect(tl.locator('li[data-channel="whatsapp"]').filter({ hasText: 'falta-nos o contrato-promessa (CPCV) assinado' })).toHaveCount(1);
    // Os dois canais na mesma lista, o email por baixo (é de há 2 dias).
    await expect(tl.locator('li').last()).toHaveAttribute('data-channel', 'email');
    expectNoPageErrors(pageErrors);
  });

  test('uma mensagem do cliente abre a janela e o texto livre passa a sair', async ({ page, pageErrors }) => {
    await gotoReady(page, path());
    const panel = page.getByTestId('team-whatsapp-panel');
    const dev = panel.getByTestId('team-whatsapp-dev-inbound');
    await dev.locator('summary').click();
    const inbound = e2eName('WA cliente responde');
    await dev.getByLabel('Mensagem do cliente (simulada)').fill(inbound);
    await dev.getByRole('button', { name: 'Simular recebida' }).click();
    await expect(panel.getByTestId('team-communications-timeline').locator('li[data-direction="inbound"]').filter({ hasText: inbound })).toHaveCount(1);
    await expect(panel.getByTestId('team-whatsapp-window')).toHaveAttribute('data-open', 'true');
    await expect(panel.getByTestId('team-whatsapp-window')).toContainText('pode escrever livremente');
    // #1240 validation (bcb1d5289): the composer follows the window without a
    // reload — free text is chosen and the box appears.
    await expect(panel.getByTestId('team-whatsapp-template')).toHaveValue('');
    await expect(panel.getByLabel('Mensagem para o cliente')).toBeVisible();

    await page.reload();
    const select = page.getByTestId('team-whatsapp-panel').getByTestId('team-whatsapp-template');
    await expect(select.locator('option[value=""]')).toBeEnabled();
    await select.selectOption('');
    const text = e2eName('WA texto livre na janela');
    await page.getByTestId('team-whatsapp-panel').getByLabel('Mensagem para o cliente').fill(text);
    const sent = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === sendRoute());
    await page.getByTestId('team-whatsapp-panel').getByRole('button', { name: 'Enviar' }).click();
    expect((await sent).status()).toBeLessThan(400);
    const bubble = page.getByTestId('team-communications-timeline').locator('li[data-direction="outbound"]').filter({ hasText: text });
    await expect(bubble).toHaveCount(1);
    await expect(bubble.getByTestId('team-whatsapp-status')).toHaveText(SIMULATED);
    expectNoPageErrors(pageErrors);
  });
});
