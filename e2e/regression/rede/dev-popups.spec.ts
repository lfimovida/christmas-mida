import { test } from '../../fixtures/test';
import { expectDevPopupsHelpRefused } from '../../helpers/dev-popups.helper';

// LF-101038 (#1411): antes, qualquer conta com sessão no DEV lia aqui as
// carteiras dos outros consultores. Agora 404 para quem não é CEO/SuperAdmin.

for (const role of ['consultant', 'teamDirector'] as const) {
  test.describe(`${role} — simulador de pop-ups do DEV`, () => {
    test.use({ role });
    test('a ajuda dá 404', async ({ page }) => {
      await expectDevPopupsHelpRefused(page);
    });
  });
}
