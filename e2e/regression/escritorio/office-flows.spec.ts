import { test, expect } from '../../fixtures/test';
import { gotoReady, waitForInertiaReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';
import { credentials } from '../../helpers/env';
import { displayNameOf, escapeRegExp } from '../../helpers/session.helper';

// Fluxos próprios do escritório, só de leitura. O «alvo» é sempre a conta de
// teste do Consultor (nome lido da sessão dele, não escrito aqui).

test.describe('Coordenadora Administrativa — Consulta de Contratos', () => {
  test.use({ role: 'adminCoordinator' });

  test('encontra o Consultor pelo nome e abre a ficha de contrato dele', async ({ page, browser, pageErrors }) => {
    test.skip(!credentials('consultant'), 'Sem credenciais do Consultor');
    const name = await displayNameOf(browser, 'consultant');

    await gotoReady(page, '/painel/consulta-contratos');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Consulta de Contratos');
    await page.getByPlaceholder('Procurar consultor pelo nome…').fill(name);
    // A pesquisa é uma visita Inertia (?nome=…): esperar que a lista filtrada
    // chegue antes de clicar, senão o clique cai na lista antiga.
    await page.waitForURL((u) => u.searchParams.get('nome') === name);
    await waitForInertiaReady(page);

    const row = page.getByRole('link', { name: new RegExp(`^${escapeRegExp(name)} `) });
    await expect(row).toBeVisible();
    await row.click();
    await page.waitForURL(/\/painel\/consulta-contratos\/\d+$/);
    await expect(page.getByText(name).first()).toBeVisible();
    expectNoPageErrors(pageErrors);
  });
});

test.describe('Diretora Financeira — comissões por utilizador', () => {
  test.use({ role: 'financialDirector' });

  test('a pesquisa filtra a lista pelo nome do Consultor', async ({ page, browser }) => {
    test.skip(!credentials('consultant'), 'Sem credenciais do Consultor');
    const name = await displayNameOf(browser, 'consultant');

    await gotoReady(page, '/comissoes/financeira');
    const cards = page.getByRole('heading', { level: 3 });
    // Âncora: antes de filtrar há mais de um utilizador na lista.
    await expect(cards.nth(1)).toBeVisible();

    await page.getByPlaceholder('Pesquisar por nome, código de agente, email ou mês/ano...').fill(name);
    // O mesmo utilizador pode ter mais de um cartão (um por período).
    const mine = page.getByRole('heading', { level: 3, name: new RegExp(`^${escapeRegExp(name)}(Cód\\.|$)`) });
    await expect(mine.locator('visible=true').first()).toBeVisible();
    await expect(page.getByRole('heading', { level: 3 }).filter({ hasNotText: name })).toHaveCount(0);
  });
});
