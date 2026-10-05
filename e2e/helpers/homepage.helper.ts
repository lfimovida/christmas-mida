import { Page, expect } from '@playwright/test';

/**
 * Fecha os pop-ups da página inicial do backoffice (aniversários de clientes,
 * apólices em risco). Aparecem ou não conforme os dados do dia — por isso é o
 * único sítio da suite com um «se existir»: nada a afirmar sobre eles aqui,
 * só tirá-los da frente. Não tocar no simulador DEV de pop-ups.
 */
export async function dismissHomepagePopups(page: Page): Promise<void> {
  const overlay = page.locator('div.fixed.inset-0.bg-black\\/70');
  for (let i = 0; i < 10 && (await overlay.count()) > 0; i++) {
    const closeAll = overlay.getByRole('button', { name: 'Fechar tudo' });
    if ((await closeAll.count()) > 0) {
      await closeAll.first().click();
    } else {
      await overlay.getByRole('button', { name: 'Fechar', exact: true }).first().click();
    }
  }
  await expect(overlay).toHaveCount(0);
}
