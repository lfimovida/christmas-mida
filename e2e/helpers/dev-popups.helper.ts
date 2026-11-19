import type { Page } from '@playwright/test';
import { expect } from '../fixtures/test';

// LF-101038 (#1411): o simulador de pop-ups do DEV (`/dev/popups/ajuda`
// devolve, em JSON, os aniversariantes e as apólices em risco de TODOS os
// consultores) só abre para CEO e SuperAdmin; qualquer outro papel tem 404.
// O DEV corre num dump de produção: o corpo nunca é escrito no relatório,
// só o estado e os nomes das chaves.
export const DEV_POPUPS_HELP = '/dev/popups/ajuda';

export async function expectDevPopupsHelpOpen(page: Page): Promise<void> {
  const res = await page.request.get(DEV_POPUPS_HELP, { maxRedirects: 0 });
  expect(res.status(), `${DEV_POPUPS_HELP} devia abrir`).toBe(200);
  const keys = Object.keys((await res.json()) as Record<string, unknown>).sort();
  expect(keys).toEqual(['at_risk_levels', 'birthday_dates', 'birthdays_on', 'date']);
}

export async function expectDevPopupsHelpRefused(page: Page): Promise<void> {
  const res = await page.request.get(DEV_POPUPS_HELP, { maxRedirects: 0 });
  expect(res.status(), `${DEV_POPUPS_HELP} devia dar 404 a este papel`).toBe(404);
}
