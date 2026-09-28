import { Browser, Page, expect } from '@playwright/test';
import { gotoReady, retryOnNetworkBlip } from '../wait.helper';
import { authFile, credentials } from '../env';

/**
 * Procura uma lead pelo nome no Centro de Leads (já com a página aberta),
 * abre o detalhe e devolve a morada (`/leads/<id>`).
 */
export async function openLeadByName(page: Page, name: string): Promise<string> {
  await page.getByPlaceholder('Procurar nome/contacto').fill(name);
  const card = page.getByText(name).first();
  await expect(card).toBeVisible();
  await card.click();
  await page.waitForURL(/\/leads\/\d+$/);
  await expect(page.getByText(name).first()).toBeVisible();
  return new URL(page.url()).pathname;
}

/** Há conta (lado de escrita) para limpar leads pela UI? */
export function canDeleteLeads(): boolean {
  return credentials('creditManager', 'write') !== null;
}

/**
 * Apaga uma lead pela UI (apagamento RGPD) com a conta de Gestor(a) de
 * Crédito e prova que desapareceu (o detalhe passa a 404).
 */
export async function deleteLeadViaUi(browser: Browser, leadPath: string, leadName: string): Promise<void> {
  const ctx = await browser.newContext({ storageState: authFile('creditManager', 'write') });
  try {
    const page = await ctx.newPage();
    await gotoReady(page, leadPath);
    await expect(page.getByText(leadName).first()).toBeVisible();

    await page.getByRole('button', { name: 'Apagar lead' }).click();
    const confirm = page.getByRole('dialog').filter({ hasText: 'Apagar lead' });
    await expect(confirm).toContainText(leadName);
    const del = page.waitForResponse(
      (r) => r.request().method() === 'DELETE' && new URL(r.url()).pathname === leadPath,
    );
    await confirm.getByRole('button', { name: 'Apagar Definitivamente' }).click();
    expect((await del).status()).toBeLessThan(400);

    const after = await retryOnNetworkBlip(() => page.goto(leadPath));
    expect(after?.status()).toBe(404);
  } finally {
    await ctx.close();
  }
}
