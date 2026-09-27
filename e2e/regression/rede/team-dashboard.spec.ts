import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';
import { credentials } from '../../helpers/env';
import { displayNameOf, escapeRegExp } from '../../helpers/session.helper';

// Estrutura das contas de teste na staging: o Consultor (dev+54) está na
// equipa do DDJ (dev+7); o DE (dev+14) tem outra equipa. A visibilidade vem
// da estrutura (VisibilityScope, PR #384): cada director vê a SUA equipa.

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
