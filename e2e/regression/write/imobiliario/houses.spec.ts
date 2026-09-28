import type { Browser, Locator, Page } from '@playwright/test';
import { test, expect } from '../../../fixtures/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors } from '../../../helpers/page-errors.helper';
import { fieldByTitle } from '../../../helpers/form.helper';
import { e2eName } from '../../../helpers/test-data.helper';
import { displayNameOf, escapeRegExp } from '../../../helpers/session.helper';
import { authFile, hasAuthState } from '../../../helpers/env';

// Gestão de Casas (/admin/imoveis): o Agente Imobiliário só vê as casas de que
// é o agente (HouseController::index filtra por agent_id); a Gestão vê todas.
//
// Estado de uma casa criada pelo agente: `status = pending`, `is_active = 0`
// (HouseController::store) — aparece em «Pendentes» (e «Inativas»), nunca em
// «Ativas», até a Gestão aprovar. Uma casa criada pela Gestão fica `pending`
// (valor por omissão da coluna) e activa.
//
// O agente não apaga casas (HousePolicy::delete): a limpeza é da Gestão, pela
// UI («Eliminar» + confirmação).

type House = { location: string; title: string };

const agentHouse: House = (() => {
  const location = e2eName('Casa Agente');
  return { location, title: `${location} título` };
})();
const managerHouse: House = (() => {
  const location = e2eName('Casa Gestão');
  return { location, title: `${location} título` };
})();

/** O cartão da casa na lista, pelo título da localização (o <h3> do cartão). */
function houseCard(page: Page, location: string): Locator {
  return page
    .locator('div.border-2')
    .filter({ has: page.getByRole('heading', { level: 3, name: location, exact: true }) });
}

/** Abre a lista, escolhe o separador e pesquisa pela localização. */
async function openTab(page: Page, tab: 'Ativas' | 'Inativas' | 'Pendentes', location: string): Promise<void> {
  await expect(page.getByRole('heading', { level: 1, name: 'Casas' })).toBeVisible();
  await page.getByRole('button', { name: new RegExp(`^${tab} \\(\\d+\\)$`) }).click();
  await fieldByTitle(page, 'Pesquisar').fill(location);
}

/** Preenche e grava o formulário «Criar Casa»; devolve quando o servidor respondeu. */
async function createHouse(page: Page, house: House): Promise<void> {
  const form = page.locator('form');
  await fieldByTitle(form, 'Tipo de Anúncio').selectOption('buy');
  await fieldByTitle(form, 'Título (Opcional)').fill(house.title);
  await fieldByTitle(form, 'Localização Completa').fill(house.location);
  await fieldByTitle(form, 'Cidade').fill('Lisboa');
  await fieldByTitle(form, 'Tipologia').fill('T2');
  await fieldByTitle(form, 'Preço (€)').fill('250000');
  await fieldByTitle(form, 'Quartos').fill('2');
  await fieldByTitle(form, 'Casas de Banho').fill('1');
  await fieldByTitle(form, 'Área (m²)').fill('85');

  const store = page.waitForResponse(
    (r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/admin/imoveis',
  );
  await form.getByRole('button', { name: 'Guardar Casa' }).click();
  // Inertia: 302 para a lista (sucesso) ou de volta ao formulário (erros).
  expect((await store).status()).toBeLessThan(400);
  await expect(page).toHaveURL(/\/admin\/imoveis$/);
}

/** A Gestão apaga a casa pela UI (se ainda existir) e confirma que desapareceu. */
async function deleteHouseAsManager(page: Page, location: string): Promise<void> {
  await gotoReady(page, '/admin/imoveis');
  await openTab(page, 'Pendentes', location);
  const card = houseCard(page, location);
  await expect(card).toHaveCount(1);

  page.once('dialog', (d) => d.accept());
  const destroy = page.waitForResponse(
    (r) => r.request().method() === 'DELETE' && new URL(r.url()).pathname.startsWith('/admin/imoveis/'),
  );
  await card.getByRole('button', { name: 'Eliminar' }).click();
  expect((await destroy).status()).toBeLessThan(400);

  // Persistência: depois de recarregar, nem em «Pendentes» nem em «Inativas».
  await gotoReady(page, '/admin/imoveis');
  await openTab(page, 'Pendentes', location);
  await expect(page.getByText('Não há casas pendentes de aprovação.')).toBeVisible();
  await expect(houseCard(page, location)).toHaveCount(0);
  await openTab(page, 'Inativas', location);
  await expect(page.getByText('Não há casas inativas com os filtros selecionados.')).toBeVisible();
  await expect(houseCard(page, location)).toHaveCount(0);
}

async function managerPage(browser: Browser) {
  const ctx = await browser.newContext({ storageState: authFile('realEstateManager', 'write') });
  return { ctx, page: await ctx.newPage() };
}

test.describe('Casas — o Agente Imobiliário só vê as suas', () => {
  test.describe.configure({ mode: 'serial' });
  test.use({ role: 'realEstateAgent' });

  // As casas que esta corrida criou e ainda não apagou (limpeza de recurso).
  const created = new Set<string>();

  test.afterAll(async ({ browser }) => {
    // Só corre alguma coisa se um teste falhou a meio: a limpeza normal é o
    // último teste. Apaga pela UI, como a Gestão faria.
    for (const location of created) {
      const { ctx, page } = await managerPage(browser);
      await gotoReady(page, '/admin/imoveis');
      await openTab(page, 'Pendentes', location);
      const leftovers = await houseCard(page, location).count();
      for (let i = 0; i < leftovers; i++) await deleteHouseAsManager(page, location);
      await ctx.close();
    }
  });

  test('o Agente cria uma casa: fica «Pendente», fora das «Ativas», e persiste', async ({ page, pageErrors }) => {
    await gotoReady(page, '/admin/imoveis/criar');
    // O agente não escolhe o agente: a casa é sempre dele.
    await expect(page.locator('form').getByText('Localização Completa')).toBeVisible();
    await expect(page.locator('form').getByText(/^Agente\s*\*?$/)).toHaveCount(0);

    await createHouse(page, agentHouse);
    created.add(agentHouse.location);

    await gotoReady(page, '/admin/imoveis');
    await page.reload();
    await openTab(page, 'Pendentes', agentHouse.location);
    const card = houseCard(page, agentHouse.location);
    await expect(card).toBeVisible();
    await expect(card.getByText(agentHouse.title, { exact: true })).toBeVisible();
    await expect(card.getByText('Pendente', { exact: true })).toBeVisible();
    // O agente não apaga nem aprova.
    await expect(card.getByRole('link', { name: 'Editar' })).toBeVisible();
    await expect(card.getByRole('button', { name: 'Eliminar' })).toHaveCount(0);
    await expect(card.getByRole('button', { name: 'Aprovar' })).toHaveCount(0);

    // Inactiva até ser aprovada.
    await openTab(page, 'Inativas', agentHouse.location);
    await expect(houseCard(page, agentHouse.location)).toBeVisible();
    await openTab(page, 'Ativas', agentHouse.location);
    await expect(page.getByText('Não há casas ativas com os filtros selecionados.')).toBeVisible();
    await expect(houseCard(page, agentHouse.location)).toHaveCount(0);
    expectNoPageErrors(pageErrors);
  });

  test('a Gestão vê a casa do agente, pendente de aprovação', async ({ browser }) => {
    test.skip(
      !hasAuthState('realEstateManager', 'write'),
      'Sem sessão do Gestor(a) Imobiliário (E2E_REAL_ESTATE_MANAGER_*)',
    );
    const { ctx, page } = await managerPage(browser);
    await gotoReady(page, '/admin/imoveis');
    await openTab(page, 'Pendentes', agentHouse.location);
    const card = houseCard(page, agentHouse.location);
    await expect(card).toBeVisible();
    await expect(card.getByText('Pendente', { exact: true })).toBeVisible();
    await expect(card.getByRole('button', { name: 'Aprovar' })).toBeVisible();
    await expect(card.getByRole('button', { name: 'Rejeitar' })).toBeVisible();
    await expect(card.getByRole('button', { name: 'Eliminar' })).toBeVisible();
    await ctx.close();
  });

  test('uma casa da Gestão atribuída a OUTRO agente não aparece ao Agente', async ({ browser, page }) => {
    test.skip(
      !hasAuthState('realEstateManager', 'write'),
      'Sem sessão do Gestor(a) Imobiliário (E2E_REAL_ESTATE_MANAGER_*)',
    );
    const agentName = await displayNameOf(browser, 'realEstateAgent', 'write');
    const { ctx, page: manager } = await managerPage(browser);
    await gotoReady(manager, '/admin/imoveis/criar');

    // A Gestão escolhe o agente numa lista SEM opção vazia (SelectInput não
    // opcional): só dá para criar uma casa «de outro» se houver outro agente.
    const agentSelect = fieldByTitle(manager.locator('form'), 'Agente');
    const options = await agentSelect
      .locator('option')
      .evaluateAll((els) => els.map((e) => ({ value: (e as HTMLOptionElement).value, text: e.textContent ?? '' })));
    expect(options.length, 'a lista de agentes tem pelo menos o agente de teste').toBeGreaterThan(0);
    const mine = new RegExp(`^${escapeRegExp(agentName)} \\(`);
    const other = options.find((o) => !mine.test(o.text));
    test.skip(
      !other,
      'A staging só tem um Agente Imobiliário (o de teste): a UI não deixa criar uma casa de outro agente',
    );

    await agentSelect.selectOption(other!.value);
    await createHouse(manager, managerHouse);
    created.add(managerHouse.location);
    await gotoReady(manager, '/admin/imoveis');
    await openTab(manager, 'Pendentes', managerHouse.location);
    await expect(houseCard(manager, managerHouse.location)).toBeVisible();
    await ctx.close();

    // Âncora positiva: a casa do próprio agente está lá; a da Gestão não.
    await gotoReady(page, '/admin/imoveis');
    await openTab(page, 'Pendentes', agentHouse.location);
    await expect(houseCard(page, agentHouse.location)).toBeVisible();
    for (const tab of ['Pendentes', 'Inativas', 'Ativas'] as const) {
      await openTab(page, tab, managerHouse.location);
      await expect(houseCard(page, managerHouse.location)).toHaveCount(0);
    }
  });

  test('a Gestão apaga as casas criadas e elas desaparecem para os dois', async ({ browser, page }) => {
    test.skip(
      !hasAuthState('realEstateManager', 'write'),
      'Sem sessão do Gestor(a) Imobiliário: as casas ficam na staging com o prefixo E2E',
    );
    expect(created.size, 'o primeiro teste tem de ter criado a casa do agente').toBeGreaterThan(0);
    const { ctx, page: manager } = await managerPage(browser);
    for (const location of [...created]) {
      await deleteHouseAsManager(manager, location);
      created.delete(location);
    }
    await ctx.close();

    // O agente também já não a vê (âncora: a página e os separadores abriram).
    await gotoReady(page, '/admin/imoveis');
    await openTab(page, 'Pendentes', agentHouse.location);
    await expect(page.getByText('Não há casas pendentes de aprovação.')).toBeVisible();
    await expect(houseCard(page, agentHouse.location)).toHaveCount(0);
  });
});
