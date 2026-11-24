import fs from 'node:fs';
import path from 'node:path';
import type { Page } from '@playwright/test';
import { test, expect } from '../../../fixtures/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors } from '../../../helpers/page-errors.helper';

// LF-100936 — #1281 (LF-100932): o painel de comissões (/comissoes/painel) só
// liga ao detalhe os processos que quem vê o painel abre. O âmbito do painel é
// o dos extratos (a estrutura do coordenador); o do detalhe é o de /processos.
// Um processo na linha de um extrato mas criado por alguém fora da estrutura
// aparecia ligado e dava 404 ao coordenador. Agora fica em texto.
//
// Os registos vêm do seed e2e/seed/seed-staging-commission-links.php (corrido
// por e2e/seed/seed-staging.sh; ids em e2e/.auth/commission-links.json ou no
// ficheiro E2E_COMMISSION_LINKS_FILE): um extrato com duas linhas, uma de um
// processo na estrutura do Coordenador (DENTRO) e outra de um processo fora
// dela (FORA). Sem esse ficheiro a spec é SALTADA. Nenhum valor monetário nem
// pessoal entra numa mensagem.

type SeedProcess = { number: string; proposalId: number };
type Seed = { period: string; inside: SeedProcess; outside: SeedProcess };

const SEED_FILE = process.env.E2E_COMMISSION_LINKS_FILE || path.resolve(process.cwd(), 'e2e/.auth/commission-links.json');
const seed: Seed | null = fs.existsSync(SEED_FILE) ? (JSON.parse(fs.readFileSync(SEED_FILE, 'utf8')) as Seed) : null;

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Json = any;

async function pageProps(page: Page): Promise<Json> {
  const raw = await page.locator('#app').getAttribute('data-page');
  expect(raw, 'o servidor entregou o data-page').toBeTruthy();
  return JSON.parse(raw as string).props;
}

/** A linha «Por processo» deste número (a célula do número é a primeira). */
function processRow(page: Page, number: string) {
  return page.locator('#painel-processo').locator('xpath=ancestor::section[1]').locator('tbody tr').filter({ has: page.getByText(number, { exact: true }) });
}

async function openPanel(page: Page) {
  const s = seed!;
  const res = await gotoReady(page, `/comissoes/painel?from=${s.period}&to=${s.period}`);
  expect(res?.status(), 'o painel abre').toBe(200);
  await expect(page.locator('#painel-processo')).toBeVisible();
}

/** O detalhe por id responde com redirecção para a página do processo (200 no fim) ou 404. */
async function detailStatus(page: Page, proposalId: number): Promise<number> {
  const res = await page.goto(`/processos/por-id/${proposalId}`, { waitUntil: 'domcontentloaded' });
  return res?.status() ?? 0;
}

test.describe('#1281 — o painel de comissões só liga o que o utilizador abre', () => {
  // adv-1 MED-1: sem o ficheiro a spec FALHA (nunca salta). O seed só recusa quando falta a
  // conta do coordenador, e aí o resto está partido de qualquer forma; um salto passava verde.
  test.beforeEach(() => {
    expect(seed, `Sem ${SEED_FILE}: corre e2e/seed/seed-staging.sh (seed-staging-commission-links.php); o seed recusou ou não correu`).not.toBeNull();
  });

  test.describe('Coordenador', () => {
    test.use({ role: 'coordinator' });

    test('lista os dois processos; só o da sua estrutura é link, e abre', async ({ page, pageErrors }) => {
      const s = seed!;
      await openPanel(page);

      const inside = processRow(page, s.inside.number);
      const outside = processRow(page, s.outside.number);
      await expect(inside, 'o processo dentro da estrutura aparece').toHaveCount(1);
      await expect(outside, 'o processo fora da estrutura aparece (o extrato é dele)').toHaveCount(1);

      // Nos props: o de dentro leva o id, o de fora vai a null.
      const processes = (await pageProps(page)).processes as Json[];
      const byNumber = (n: string) => processes.find((p) => p.number === n);
      expect(byNumber(s.inside.number)?.proposal_id, 'props: dentro tem proposal_id').toBe(s.inside.proposalId);
      expect(byNumber(s.outside.number)?.proposal_id, 'props: fora tem proposal_id null').toBeNull();

      // No ecrã: o de dentro é um link para o seu detalhe, o de fora é texto.
      const link = inside.getByRole('link', { name: s.inside.number, exact: true });
      await expect(link, 'dentro: o número é um link').toHaveCount(1);
      await expect(link).toHaveAttribute('href', new RegExp(`/${s.inside.proposalId}$`));
      await expect(outside.getByRole('link', { name: s.outside.number, exact: true }), 'fora: o número não é um link').toHaveCount(0);
      await expect(outside.locator('td').first(), 'fora: o número aparece em texto').toHaveText(s.outside.number);

      // O link que fica abre mesmo.
      await link.click();
      await page.waitForURL((u) => !u.pathname.startsWith('/comissoes/painel'));
      // adv LOW: não procurar «404» no texto (um número ou valor com 404 dava falso vermelho);
      // o estado HTTP do detalhe é o que decide.
      expect(await detailStatus(page, s.inside.proposalId), 'dentro: o detalhe abre (200)').toBe(200);
      expect(new URL(page.url()).pathname, 'o detalhe abre fora do painel').not.toContain('/comissoes');
      expectNoPageErrors(pageErrors);
    });

    test('controlo: o detalhe do processo de fora é 404 (e a sessão está viva)', async ({ page }) => {
      const s = seed!;
      expect(await detailStatus(page, s.outside.proposalId), 'fora: 404 para o coordenador').toBe(404);
      // A sessão não caiu: o 404 acima é o do processo, não um logout.
      const perfil = await page.goto('/perfil', { waitUntil: 'domcontentloaded' });
      expect(perfil?.status(), 'a sessão continua viva (/perfil)').toBe(200);
      expect(new URL(page.url()).pathname, 'sem redirecção para o login').toBe('/perfil');
      // E o de dentro abre (redirecciona para o detalhe e acaba em 200).
      expect(await detailStatus(page, s.inside.proposalId), 'dentro: abre').toBe(200);
    });

    test('todos os links do painel abrem, nenhum dá 404', async ({ page }) => {
      const s = seed!;
      await openPanel(page);
      const hrefs = await page
        .locator('#painel-processo')
        .locator('xpath=ancestor::section[1]')
        .locator('tbody tr td:first-child a')
        .evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).getAttribute('href') || ''));
      expect(hrefs.length, 'há pelo menos o link do processo de dentro (âncora)').toBeGreaterThanOrEqual(1);
      expect(hrefs.some((h) => h.endsWith(`/${s.inside.proposalId}`)), 'o link de dentro está lá').toBe(true);
      expect(hrefs.some((h) => h.endsWith(`/${s.outside.proposalId}`)), 'o de fora nunca é um link').toBe(false);
      for (const href of hrefs) {
        const res = await page.goto(href, { waitUntil: 'domcontentloaded' });
        expect(res?.status(), `o link ${new URL(href, page.url()).pathname} abre`).toBe(200);
      }
    });
  });

  test.describe('CEO (controlo)', () => {
    test.use({ role: 'ceo' });

    test('os dois processos são links e os dois abrem', async ({ page, pageErrors }) => {
      const s = seed!;
      await openPanel(page);
      const processes = (await pageProps(page)).processes as Json[];
      for (const p of [s.inside, s.outside]) {
        expect(processes.find((x) => x.number === p.number)?.proposal_id, `props: ${p.number} tem proposal_id`).toBe(p.proposalId);
        const link = processRow(page, p.number).getByRole('link', { name: p.number, exact: true });
        await expect(link, `${p.number}: o número é um link`).toHaveCount(1);
        await expect(link).toHaveAttribute('href', new RegExp(`/${p.proposalId}$`));
      }
      for (const p of [s.inside, s.outside]) {
        expect(await detailStatus(page, p.proposalId), `${p.number}: abre para o CEO`).toBe(200);
      }
      expectNoPageErrors(pageErrors);
    });
  });
});
