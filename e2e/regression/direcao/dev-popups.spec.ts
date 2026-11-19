import { test } from '../../fixtures/test';
import { expectDevPopupsHelpOpen, expectDevPopupsHelpRefused } from '../../helpers/dev-popups.helper';

// LF-101038 (#1411): só CEO e SuperAdmin abrem o simulador de pop-ups do DEV.
// Só GET (lado só-leitura). O Consultor está em regression/rede/dev-popups.spec.ts.

for (const role of ['ceo', 'superAdmin'] as const) {
  test.describe(`${role} — simulador de pop-ups do DEV`, () => {
    test.use({ role });
    test('a ajuda abre (200, JSON com as quatro chaves)', async ({ page }) => {
      await expectDevPopupsHelpOpen(page);
    });
  });
}

for (const role of ['operationsDirector', 'nationalCoordinator', 'marketingDirector'] as const) {
  test.describe(`${role} — simulador de pop-ups do DEV`, () => {
    test.use({ role });
    test('a ajuda dá 404 (já não lista as carteiras dos consultores)', async ({ page }) => {
      await expectDevPopupsHelpRefused(page);
    });
  });
}
