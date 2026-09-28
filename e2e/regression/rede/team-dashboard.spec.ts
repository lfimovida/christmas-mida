import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';
import { credentials } from '../../helpers/env';
import { displayNameOf, escapeRegExp } from '../../helpers/session.helper';

// Estrutura que estes testes pressupõem nas contas só-leitura: o Consultor
// está na equipa do DDJ; o DE tem OUTRA equipa, com pelo menos um membro, sem
// o Consultor. Na staging (hoje): dev+54 sob dev+7; dev+14 com a sua equipa.
// No DEV, as contas e2e+ têm de ter a mesma forma — o seed põe o Consultor
// sob o DDJ e o Formando sob o DE (revisão B, F12). A visibilidade vem da
// estrutura (VisibilityScope, PR #384): cada director vê a SUA equipa.

test.describe('DE — painel da equipa', () => {
  test.use({ role: 'teamDirector' });

  test('o separador EQUIPA do painel lista a equipa do DE', async ({ page, pageErrors }) => {
    await gotoReady(page, '/painel');
    // O separador diz «EQUIPA» só por CSS (uppercase); há outro link
    // «Equipa» (/equipa) no rodapé do painel — vai-se pelo destino.
    await page.locator('a[href$="/painel/equipa"]').click();
    await page.waitForURL(/\/painel\/equipa$/);

    const members = page.getByRole('button', { name: /Consultor/ });
    await expect(members.first()).toBeVisible();
    expect(await members.count()).toBeGreaterThan(0);
    await expect(page.getByPlaceholder('Procura aqui um consultor...')).toBeVisible();
    expectNoPageErrors(pageErrors);
  });

  test('a equipa do DE não inclui o Consultor de outro ramo', async ({ page, browser }) => {
    test.skip(!credentials('consultant'), 'Sem credenciais do Consultor');
    const consultantName = await displayNameOf(browser, 'consultant');

    await gotoReady(page, '/painel/equipa');
    // Âncora positiva: a lista tem membros.
    await expect(page.getByRole('button', { name: /Consultor/ }).first()).toBeVisible();
    await expect(page.getByRole('button', { name: new RegExp(`^${escapeRegExp(consultantName)} `) })).toHaveCount(0);
  });

  test('/equipa lista os membros com acção de editar', async ({ page }) => {
    await gotoReady(page, '/equipa');
    await expect(page.getByPlaceholder('Procura aqui um utilizador...')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Editar' }).first()).toBeVisible();
  });
});

test.describe('DDJ — a equipa inclui o Consultor', () => {
  test.use({ role: 'districtDirector' });

  test('o Consultor aparece no painel da equipa do DDJ e a pesquisa encontra-o', async ({ page, browser }) => {
    test.skip(!credentials('consultant'), 'Sem credenciais do Consultor');
    const consultantName = await displayNameOf(browser, 'consultant');

    await gotoReady(page, '/painel/equipa');
    const member = page.getByRole('button', { name: new RegExp(`^${escapeRegExp(consultantName)} `) });
    await expect(member).toBeVisible();

    await page.getByPlaceholder('Procura aqui um consultor...').fill(consultantName);
    await expect(member).toBeVisible();
  });
});
