import type { Locator, Page } from '@playwright/test';
import { test, expect } from '../../../fixtures/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors } from '../../../helpers/page-errors.helper';
import { e2eName } from '../../../helpers/test-data.helper';

// LF-100389 (fase 1, PR #1020): WhatsApp das equipas de Seguros (na apólice) e
// de Imobiliário (no processo). Atrás da flag WHATSAPP_TEAMS_ENABLED e NUNCA
// envia nada: «Enviar» grava uma linha `simulated` («Simulação — não enviado»).
//
// Precisa de uma staging com a flag ligada e de UMA apólice e UM processo de
// imobiliário cujo dono é a conta CEO da staging, criados para o teste:
//   php artisan whatsapp-teams:demo-seed --user=<E2E_WRITE_CEO_EMAIL>
// e os ids em E2E_WRITE_WA_POLICY_ID / E2E_WRITE_WA_PROCESS_ID. Sem eles o
// ficheiro é SALTADO (a staging da corrida nocturna não tem a flag).
// Nunca os registos de demonstração de outra pessoa: o teste escreve mensagens.
// A limpeza (apagar a apólice, o processo e o que o seeder criou à volta) é
// de quem os criou; os modelos apagam as mensagens com eles.

const POLICY_ID = process.env.E2E_WRITE_WA_POLICY_ID?.trim() || '';
const PROCESS_ID = process.env.E2E_WRITE_WA_PROCESS_ID?.trim() || '';
const SIMULATED = 'Simulação — não enviado';

const subjects = [
  { team: 'Seguros', path: () => `/proposta/revisao/apolice/${POLICY_ID}`, route: () => `/whatsapp-equipas/apolice/${POLICY_ID}/mensagens` },
  // LF-1771: no imobiliário o painel vive no separador «Comunicações» (sem painel, cai no Resumo).
  { team: 'Imobiliário', path: () => `/imobiliario/processos/detalhe/${PROCESS_ID}?tab=comunicacoes`, route: () => `/whatsapp-equipas/imobiliario/${PROCESS_ID}/mensagens` },
] as const;

/** POST com a sessão da página (cookie + X-XSRF-TOKEN), como o Inertia faz. */
async function postAsPage(page: Page, url: string, data: Record<string, string>) {
  const xsrf = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '';
  return page.request.post(url, {
    headers: { 'X-XSRF-TOKEN': decodeURIComponent(xsrf), Accept: 'application/json' },
    data,
    maxRedirects: 0,
  });
}

/**
 * The demo records are never reset, so every run adds messages to them; past
 * WHATSAPP_COLLAPSE_THRESHOLD items the panel opens collapsed and hides the
 * list. Expand it (the choice is remembered in localStorage across reloads).
 */
async function expandPanel(panel: Locator) {
  const show = panel.getByRole('button', { name: /^Mostrar (comunicações|conversa)/ });
  if (await show.isVisible()) await show.click();
  await expect(panel.getByRole('button', { name: 'Recolher', exact: true })).toBeVisible();
}

test.describe('WhatsApp das equipas — CEO', () => {
  test.use({ role: 'ceo' });
  test.skip(!POLICY_ID || !PROCESS_ID, 'Sem E2E_WRITE_WA_POLICY_ID / E2E_WRITE_WA_PROCESS_ID (staging com a flag)');

  for (const s of subjects) {
    test(`vê o painel «WhatsApp ${s.team}» e uma mensagem fica «${SIMULATED}»`, async ({ page, pageErrors }) => {
      await gotoReady(page, s.path());
      const panel = page.getByTestId('team-whatsapp-panel');
      await expect(panel).toHaveCount(1);
      // LF-1772 (#1240): o painel passou a «Comunicações <equipa>».
      await expect(panel).toHaveAttribute('aria-label', `Comunicações ${s.team}`);
      await expect(panel.getByTestId('team-whatsapp-simulation-note')).toContainText('O que a equipa escreve aqui não é enviado ao cliente');
      await expandPanel(panel);

      // LF-1772 (#1240): texto livre só com a janela de 24 h aberta. Os
      // registos da demo podem ter mais de 24 h: abre-a com uma mensagem do
      // cliente simulada (só DEV/stagings). A janela em si: team-communications.spec.ts.
      if ((await panel.getByTestId('team-whatsapp-window').getAttribute('data-open')) === 'false') {
        const dev = panel.getByTestId('team-whatsapp-dev-inbound');
        await dev.locator('summary').click();
        await dev.getByLabel('Mensagem do cliente (simulada)').fill(e2eName(`WA ${s.team} cliente`));
        await dev.getByRole('button', { name: 'Simular recebida' }).click();
        await expect(panel.getByTestId('team-whatsapp-window')).toHaveAttribute('data-open', 'true');
        await page.reload();
      }
      // Com a janela aberta à primeira, o ecrã começa em texto livre; depois de
      // a abrir nesta página, recarregou-se: idem.
      await expect(panel.getByTestId('team-whatsapp-template')).toHaveValue('');

      const text = e2eName(`WA ${s.team}`);
      await panel.getByLabel('Mensagem para o cliente').fill(text);
      const sent = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === s.route());
      await panel.getByRole('button', { name: 'Enviar' }).click();
      expect((await sent).status()).toBeLessThan(400);

      // A mensagem nova, do lado da equipa, com a etiqueta de simulação.
      const bubble = panel.locator('[data-direction="outbound"]').filter({ hasText: text });
      await expect(bubble).toHaveCount(1);
      await expect(bubble.getByTestId('team-whatsapp-status')).toHaveText(SIMULATED);

      // Persistiu (não é só estado do ecrã).
      await page.reload();
      await expect(
        page.getByTestId('team-whatsapp-panel').locator('[data-direction="outbound"]').filter({ hasText: text }),
      ).toHaveCount(1);
      expectNoPageErrors(pageErrors);
    });
  }

  test('vê o bloco «WhatsApp das equipas» nas Definições de Email', async ({ page, pageErrors }) => {
    await gotoReady(page, '/admin/definicoes-email');
    const block = page.getByTestId('team-whatsapp-numbers');
    await expect(block).toBeVisible();
    await expect(block.getByRole('heading', { name: 'WhatsApp das equipas' })).toBeVisible();
    expectNoPageErrors(pageErrors);
  });
});

test.describe('WhatsApp das equipas — SuperAdmin', () => {
  test.use({ role: 'superAdmin' });
  test.skip(!POLICY_ID || !PROCESS_ID, 'Sem E2E_WRITE_WA_POLICY_ID / E2E_WRITE_WA_PROCESS_ID (staging com a flag)');

  test('vê o bloco «WhatsApp das equipas» nas Definições de Email', async ({ page, pageErrors }) => {
    await gotoReady(page, '/admin/definicoes-email');
    await expect(page.getByTestId('team-whatsapp-numbers')).toBeVisible();
    expectNoPageErrors(pageErrors);
  });
});

test.describe('WhatsApp das equipas — Diretora de Marketing', () => {
  test.use({ role: 'marketingDirector' });
  test.skip(!POLICY_ID || !PROCESS_ID, 'Sem E2E_WRITE_WA_POLICY_ID / E2E_WRITE_WA_PROCESS_ID (staging com a flag)');

  test('abre as Definições de Email mas sem o bloco das equipas (só CEO e SuperAdmin)', async ({ page, pageErrors }) => {
    await gotoReady(page, '/admin/definicoes-email');
    // Âncora: a página é dela (EmailSettingsAccess); só o bloco é que não.
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    await expect(page.getByTestId('team-whatsapp-numbers')).toHaveCount(0);

    // E pelo PUT: 403 da guarda canManageSettings, que corre ANTES da validação.
    // `teams: {}` nunca grava nada: sem a guarda seria 422 (teams obrigatório).
    const xsrf = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '';
    const put = await page.request.put('/admin/definicoes-email/whatsapp-equipas', {
      headers: { 'X-XSRF-TOKEN': decodeURIComponent(xsrf), Accept: 'application/json' },
      data: { teams: {} },
      maxRedirects: 0,
    });
    expect(put.status(), 'a Diretora de Marketing não grava os números das equipas').toBe(403);
    expectNoPageErrors(pageErrors);
  });
});

test.describe('WhatsApp das equipas — Consultor sem acesso', () => {
  test.use({ role: 'consultant' });
  test.skip(!POLICY_ID || !PROCESS_ID, 'Sem E2E_WRITE_WA_POLICY_ID / E2E_WRITE_WA_PROCESS_ID (staging com a flag)');

  for (const s of subjects) {
    test(`não tem painel «WhatsApp ${s.team}» num registo que não é seu, e não lhe consegue escrever`, async ({ page }) => {
      // Âncora: a sessão é válida (o perfil abre), para a recusa não ser um logout.
      await gotoReady(page, '/perfil');
      await page.goto(s.path());
      await expect(page.getByTestId('team-whatsapp-panel')).toHaveCount(0);
      await expect(page.getByText(SIMULATED)).toHaveCount(0);

      // Escrever por fora do ecrã: 404 (não vê o registo), nunca 2xx.
      const res = await postAsPage(page, s.route(), { body: e2eName('WA consultor') });
      expect(res.status()).toBe(404);
    });
  }

  test('não abre as Definições de Email nem grava os números das equipas', async ({ page }) => {
    await gotoReady(page, '/perfil');
    // EmailSettingsAccess recusa com um redirect para a página inicial e uma
    // mensagem de erro (não um 403).
    await page.goto('/admin/definicoes-email');
    await expect(page).toHaveURL(/\/pagina-inicial$/);
    await expect(page.getByText('Não tem permissão para aceder às configurações de email.')).toBeVisible();
    await expect(page.getByTestId('team-whatsapp-numbers')).toHaveCount(0);

    const xsrf = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '';
    const put = await page.request.put('/admin/definicoes-email/whatsapp-equipas', {
      headers: { 'X-XSRF-TOKEN': decodeURIComponent(xsrf), Accept: 'application/json' },
      data: { teams: { seguros: { phone: '+351910000000', active: true } } },
      maxRedirects: 0,
    });
    // O mesmo redirect, antes do controlador: nada é gravado.
    expect(put.status()).toBe(302);
    expect(new URL(put.headers()['location'] ?? '', 'https://x').pathname).toBe('/pagina-inicial');
  });
});
