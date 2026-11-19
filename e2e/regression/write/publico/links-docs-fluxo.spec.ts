import fs from 'node:fs';
import type { Page } from '@playwright/test';
import { test, expect } from '../../../fixtures/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors } from '../../../helpers/page-errors.helper';

// LF-101053 (prod bug since deploy 15): the client documents page sends no
// Referer (no-referrer, LF-100874/LF-100876), so every `back()` after an
// upload or a removal fell back to the session's last full-page GET:
//
//   1. «👁 Ver» a file (new tab) → back to the page → upload another file →
//      back() pointed at /ver/{id} (a file, not the page) → redirect loop →
//      «O pedido não chegou ao fim…». The file WAS saved but not listed, so
//      the client sends it again (duplicates).
//   2. Two client links open in one browser: an action on tab A landed on
//      tab B's link (the last page opened).
//
// The two links are seeded only for this spec (docsFlowA/B in
// e2e/seed/seed-staging-client-links.php); the seed deletes the files this
// spec uploads, so every run starts from an empty request. File names carry a
// per-attempt suffix so a retry never matches the previous attempt's rows.
// Without E2E_CLIENT_LINKS_FILE or the two keys the spec FAILS, never skips.

const NETWORK_ERROR = 'O pedido não chegou ao fim';

// Minimal valid PDF (one blank page).
const PDF = Buffer.from(
  '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n' +
    '2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n' +
    '3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\n' +
    'trailer<</Root 1 0 R>>\n%%EOF\n',
);

function loadFlowLinks(): { a: string; b: string } {
  const file = process.env.E2E_CLIENT_LINKS_FILE?.trim();
  if (!file) throw new Error('E2E_CLIENT_LINKS_FILE não definido: corre o seed e2e/seed/seed-staging-client-links.php');
  if (!fs.existsSync(file)) throw new Error(`E2E_CLIENT_LINKS_FILE=${file} não existe: corre o seed antes da spec`);
  const links = JSON.parse(fs.readFileSync(file, 'utf8')) as Record<string, unknown>;
  const { docsFlowA: a, docsFlowB: b } = links;
  if (typeof a !== 'string' || !a || typeof b !== 'string' || !b) {
    throw new Error(`${file} sem docsFlowA/docsFlowB (seed desactualizado?)`);
  }
  return { a, b };
}

const pathOf = (token: string) => `/publico/docs/${token}`;

/**
 * Uploads one PDF into the first generic row of the page (the first two file
 * inputs are the Cartão de Cidadão front/back, which have their own rules).
 */
async function upload(page: Page, name: string): Promise<void> {
  const inputs = page.locator('input[type="file"]');
  await expect(inputs.nth(2)).toBeAttached();
  await inputs.nth(2).setInputFiles({ name, mimeType: 'application/pdf', buffer: PDF });
}

/**
 * One uploaded file's row (name + «👁 Ver» + «✕ Remover»). The name span's text
 * also carries «· por submeter», so it is found by its `title` (the bare name).
 */
const fileRow = (page: Page, name: string) => page.locator('div.rounded-lg', { has: page.getByTitle(name, { exact: true }) });

/** The page is still client A's link: same URL and A's holder name, not B's. */
async function expectOnLink(page: Page, token: string, holder: string, other: string): Promise<void> {
  await expect(page).toHaveURL(new RegExp(`${pathOf(token)}$`));
  await expect(page.getByText(holder).first()).toBeVisible();
  await expect(page.getByText(other)).toHaveCount(0);
}

test.describe('Link de documentos: depois de «Ver», e com dois links no mesmo browser (LF-101053)', () => {
  test.describe.configure({ mode: 'serial' });

  let links: { a: string; b: string };
  test.beforeAll(() => {
    links = loadFlowLinks();
  });

  test('«👁 Ver» um ficheiro, voltar à página e carregar outro: aparece na lista, sem erro de rede nem duplicados', async ({
    page,
    pageErrors,
  }, testInfo) => {
    const tag = `${Date.now().toString(36)}-${testInfo.retry}`;
    const first = `e2e-ver-1-${tag}.pdf`;
    const second = `e2e-ver-2-${tag}.pdf`;

    await gotoReady(page, pathOf(links.a));
    await upload(page, first);
    await expect(page.getByText(first)).toBeVisible();

    // «👁 Ver» opens the file in a new tab: the last full-page GET of the
    // session is now /ver/{id}.
    const row = fileRow(page, first);
    // Headless Chromium downloads the PDF instead of rendering it, so the tab
    // never fires «load»: wait for the server to answer /ver/{id} (that GET is
    // what the session remembers), as a response or as a download.
    const viewed = page.context().waitForEvent('response', (r) => /\/ver\/\d+$/.test(new URL(r.url()).pathname));
    const [viewer] = await Promise.all([page.waitForEvent('popup'), row.getByRole('link', { name: '👁 Ver' }).click()]);
    const response = await Promise.race([viewed, viewer.waitForEvent('download').then(() => null)]);
    if (response) expect(response.status(), '/ver/{id}').toBeLessThan(400);
    await viewer.close();

    // Back on the page: the next upload must land on the page, listed.
    await page.bringToFront();
    await upload(page, second);
    await expect(page.getByText(second)).toBeVisible();
    await expect(page.getByText(NETWORK_ERROR)).toHaveCount(0);
    await expect(page).toHaveURL(new RegExp(`${pathOf(links.a)}$`));

    // Reload: each file is there exactly once (the bug made clients resend).
    await gotoReady(page, pathOf(links.a));
    await expect(page.getByTitle(first, { exact: true })).toHaveCount(1);
    await expect(page.getByTitle(second, { exact: true })).toHaveCount(1);
    expectNoPageErrors(pageErrors, 'docs depois de Ver');
  });

  test('dois links do cliente no mesmo browser: carregar e remover no separador A fica no link A', async ({
    page,
    context,
    pageErrors,
  }, testInfo) => {
    const tag = `${Date.now().toString(36)}-${testInfo.retry}`;
    const name = `e2e-dois-links-${tag}.pdf`;

    await gotoReady(page, pathOf(links.a));
    await expectOnLink(page, links.a, 'Docs Fluxo A E2E', 'Docs Fluxo B E2E');

    // Tab B opened AFTER tab A: B is the session's last full-page GET.
    const tabB = await context.newPage();
    await gotoReady(tabB, pathOf(links.b));
    await expectOnLink(tabB, links.b, 'Docs Fluxo B E2E', 'Docs Fluxo A E2E');

    // Upload in tab A: the file is A's, and tab A is still A's page.
    await page.bringToFront();
    await upload(page, name);
    await expect(page.getByText(name)).toBeVisible();
    await expect(page.getByText(NETWORK_ERROR)).toHaveCount(0);
    await expectOnLink(page, links.a, 'Docs Fluxo A E2E', 'Docs Fluxo B E2E');

    // Remove it in tab A (with the «Remover? É permanente.» confirmation).
    const row = fileRow(page, name);
    await row.getByRole('button', { name: '✕ Remover' }).click();
    await row.getByRole('button', { name: 'Sim' }).click();
    await expect(page.getByText(name)).toHaveCount(0);
    await expect(page.getByText(NETWORK_ERROR)).toHaveCount(0);
    await expectOnLink(page, links.a, 'Docs Fluxo A E2E', 'Docs Fluxo B E2E');

    // Tab B never got A's file.
    await gotoReady(tabB, pathOf(links.b));
    await expect(tabB.getByText(name)).toHaveCount(0);
    await tabB.close();
    expectNoPageErrors(pageErrors, 'dois links');
  });
});
