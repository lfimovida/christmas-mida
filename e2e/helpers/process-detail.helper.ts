import { Page, expect } from '@playwright/test';

/**
 * Detalhe do processo de crédito (/processos/detalhe/<id>). Desde o
 * LF-100369 F6 o detalhe está em separadores (Resumo, Titulares, Documentos,
 * Bancos e simulações, Notas e histórico; lib/processDetailTabs.js). Os
 * painéis inactivos ficam montados mas escondidos, por isso um campo do
 * titular (ex.: «Nome completo») só se encontra com «Titulares» aberto. O
 * separador activo vai para o URL (?tab=) e sobrevive ao recarregar.
 */
export type DetailTab = 'Resumo' | 'Titulares' | 'Documentos' | 'Bancos e simulações' | 'Notas e histórico';

export async function openDetailTab(page: Page, name: DetailTab): Promise<void> {
  const tab = page.getByRole('tablist', { name: 'Secções do processo' }).getByRole('tab', { name, exact: true });
  await tab.click();
  await expect(tab).toHaveAttribute('aria-selected', 'true');
}
