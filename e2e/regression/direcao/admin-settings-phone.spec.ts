import type { Locator } from '@playwright/test';
import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';

// LF-100986 — Admin no telemóvel (390 px): em «Definições de comissões» o
// «+ Adicionar exceção» da Gestora de Crédito ficava em x≈487, e em «Documentos
// exigidos» o seletor «Pedido de documentos» chegava a x≈619 (media a opção mais
// longa). Só leitura: abre e mede, não grava nada.

const WIDTH = 390;

// Mede sem scrollIntoView: esse desliza na horizontal o contentor que transborda
// e o elemento parece caber (aconteceu: 487 px lidos como «dentro»).
async function rightEdge(el: Locator): Promise<number> {
  return Math.round(await el.evaluate((e) => e.getBoundingClientRect().right));
}

test.describe('CEO — Admin no telemóvel', () => {
  test.use({ role: 'ceo', viewport: { width: WIDTH, height: 844 } });

  test('Definições de comissões: «+ Adicionar exceção» cabe no ecrã', async ({ page, pageErrors }) => {
    await gotoReady(page, '/admin/definicoes-comissoes');
    // As secções são acordeões fechados: abre-se a da Gestora de Crédito.
    await page.getByRole('button', { name: 'Comissão Gestor(a) de Crédito (por processo)' }).click();
    const add = page.getByRole('button', { name: '+ Adicionar exceção' });
    await expect(add).toBeVisible();
    expect(await rightEdge(add), '«+ Adicionar exceção» acaba dentro do ecrã').toBeLessThanOrEqual(WIDTH);
    expectNoPageErrors(pageErrors);
  });

  test('Documentos exigidos: o «Pedido de documentos» cabe no ecrã', async ({ page, pageErrors }) => {
    await gotoReady(page, '/admin/documentos-exigidos');
    // O seletor só existe na lista de financiamento (abre na do imóvel).
    await page.getByRole('button', { name: 'Crédito — Documentos de Financiamento' }).click();
    const selects = page.locator('main select[id^="mode-"]').locator('visible=true');
    // Âncora: pelo menos um seletor de modo desenhado.
    await expect(selects.first()).toBeVisible();
    const n = await selects.count();
    for (let i = 0; i < n; i++) {
      const id = await selects.nth(i).getAttribute('id');
      expect(await rightEdge(selects.nth(i)), `${id} acaba dentro do ecrã`).toBeLessThanOrEqual(WIDTH);
    }
    expectNoPageErrors(pageErrors);
  });
});
