import { Page, expect } from '@playwright/test';

/**
 * LF-1795 / LF-100269 — «um 200 com corpo vazio devia ser uma falha». Um painel
 * em branco deixa no <main> só o título «Dashboard» (33 caracteres, 0 gráficos,
 * medido 16/11 no SuperAdmin em main); um painel desenhado tem gráficos ou mais
 * texto. Espera até o painel aparecer (os gráficos chegam depois do HTML).
 */
export async function expectPanelDrawn(page: Page, path: string): Promise<void> {
  await expect
    .poll(
      () =>
        page.evaluate(() => {
          const main = document.querySelector('main');
          const text = (main?.innerText ?? '').replace(/\s+/g, ' ').trim();
          const charts = main?.querySelectorAll('canvas, svg.recharts-surface').length ?? 0;
          return charts > 0 || text.length > 120;
        }),
      { message: `${path} desenha um painel (não só o título)`, timeout: 15_000 },
    )
    .toBe(true);
}
