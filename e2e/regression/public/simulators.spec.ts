import { Page, Response } from '@playwright/test';
import { test, expect } from '../../fixtures/test';
import { gotoReady, clickAndWaitForVisit } from '../../helpers/wait.helper';
import { expectNoPageErrors, PageErrors } from '../../helpers/page-errors.helper';
import { birthDateForAge, isoInDays } from '../../helpers/test-data.helper';
import { mockApiError } from '../../helpers/api-mock.helper';

/**
 * Os 5 simuladores públicos, do formulário aos resultados.
 *
 * O DEV é um dump de produção: só dados falsos, NIF vazio (é opcional),
 * nenhum campo de contacto. O modal «Deseja ser contactado?»
 * (ContactPreferenceModal) abre 20 s depois dos resultados e responder-lhe
 * cria uma lead e avisa a equipa — estes testes NUNCA lhe respondem; acabam
 * antes de ele abrir.
 *
 * Os POST de simulação têm um limite de 20/min por IP (throttle
 * `public-forms`): o ficheiro corre em série, com um POST por simulador.
 *
 * Seguradora: os simuladores de seguros chamam a Real Vida. Numa staging sem
 * credenciais a resposta é um erro e o ecrã mostra o painel «Dados não
 * disponíveis». `E2E_EXPECT_INSURER=0` aceita esse desfecho; por omissão (DEV)
 * a simulação TEM de dar resultados.
 */

const expectInsurer = process.env.E2E_EXPECT_INSURER !== '0';

test.describe.configure({ mode: 'serial', timeout: 180_000 });

/** Formato dos montantes nos resultados (pt-PT, 2 casas; o grupo de milhares é um espaço). */
const EURO_AMOUNT = /\d[\d\s.]*,\d{2}\s?€/;

function euros(value: number): string {
  return new Intl.NumberFormat('pt-PT', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value);
}

/** «11,50» → regex que aceita espaço normal/não separável no grupo de milhares. */
function amountRe(value: number): RegExp {
  return new RegExp(euros(value).replace(/\s/g, '\\s').replace(/\./g, '\\.'));
}

interface SimulateOutcome {
  ok: boolean;
  status: number;
  body: Record<string, any>;
  url: string;
}

/**
 * Clica em «Simular» e lê a resposta do POST da simulação. O desfecho
 * (resultados ou painel de erro) decide-se AQUI, pela resposta, e não pelo
 * que o ecrã mostrar.
 */
async function simulate(page: Page, path: string): Promise<SimulateOutcome> {
  const responsePromise = page.waitForResponse(
    (r: Response) => r.request().method() === 'POST' && new URL(r.url()).pathname === path,
    { timeout: 90_000 },
  );
  await page.getByRole('button', { name: 'Simular', exact: true }).click();
  const response = await responsePromise;
  const body = await response.json().catch(() => ({}));
  const ok = response.ok() && body?.success === true;
  if (expectInsurer) {
    expect(ok, `A simulação falhou (HTTP ${response.status()}): ${JSON.stringify(body).slice(0, 300)}`).toBe(true);
  }
  return { ok, status: response.status(), body, url: response.url() };
}

/** Painel que substitui os resultados quando a seguradora falha (SimulatorResultError). */
function insurerErrorPanel(page: Page) {
  return page.getByRole('alert').filter({ hasText: 'Dados não disponíveis' });
}

/**
 * Sem erros na página; no ramo de erro da seguradora o 4xx/5xx do próprio
 * POST é o desfecho aceite, não ruído.
 */
function expectNoErrorsBut(errors: PageErrors, outcome: SimulateOutcome): void {
  if (outcome.ok) {
    expectNoPageErrors(errors);
  } else {
    const path = new URL(outcome.url).pathname;
    expect(errors.all().filter((e) => !e.includes(path) && !/status of \d{3}/.test(e))).toEqual([]);
  }
}

test.describe('Simuladores públicos', () => {
  test('/simular liga cada cartão ao seu simulador', async ({ page, pageErrors }) => {
    await gotoReady(page, '/simular');

    const cards: [RegExp, string][] = [
      [/Seguro de Vida Habitação/, '/publico/simular/vida-habitacao'],
      [/Seguro de Vida Pleno/, '/publico/simular/vida-pleno'],
      [/Seguro de Saúde/, '/publico/simular/saude'],
      [/Seguro de Acidentes Pessoais/, '/publico/simular/acidentes-pessoais'],
      [/Crédito Habitação/, '/simular-credito'],
    ];

    for (const [name, path] of cards) {
      const link = page.getByRole('link', { name });
      await expect(link).toBeVisible();
      const href = await link.getAttribute('href');
      expect(new URL(href ?? '', page.url()).pathname, `destino de «${name.source}»`).toBe(path);
      // GET simples (não é o POST limitado): o destino existe e responde.
      const res = await page.request.get(path);
      expect(res.status(), `GET ${path}`).toBe(200);
    }

    expectNoPageErrors(pageErrors);
  });

  test('Vida Habitação: formulário até aos resultados', async ({ page, pageErrors }) => {
    await gotoReady(page, '/publico/simular/vida-habitacao');
    await expect(page.getByText('SIMULADOR VIDA HABITAÇÃO', { exact: true })).toBeVisible();

    // Inputs sem <label> (C1): por `name`.
    await page.locator('input[name="dataNascimento1"]').fill(birthDateForAge(40));
    await page.locator('input[name="spread"]').fill('1');
    await page.locator('input[name="capitalEmDivida"]').fill('150000');
    await page.locator('input[name="dataInicio"]').fill(isoInDays(10));
    await page.locator('input[name="prazo"]').fill('30');
    await page.locator('input[name="projeccao"]').fill('5');

    const outcome = await simulate(page, '/publico/simular/vida-habitacao');

    if (outcome.ok) {
      await expect(page).toHaveURL(/\/simulacao-concluida-vida-habitacao$/);
      await expect(page.getByText('SEGURO DE VIDA HABITAÇÃO', { exact: true })).toBeVisible();
      await expect(page.getByRole('button', { name: /^Prémio: / })).toHaveText(
        new RegExp(`^Prémio: ${EURO_AMOUNT.source}`),
      );
      // Tabela por ano: o 1.º ano leva o capital em dívida pedido.
      // Há uma versão móvel e uma de ecrã largo da tabela: só uma está visível.
      await expect(
        page
          .getByText(/^150\s000,00\s€$/)
          .locator('visible=true')
          .first(),
      ).toBeVisible();
    } else {
      await expect(insurerErrorPanel(page)).toBeVisible();
    }

    expectNoErrorsBut(pageErrors, outcome);
  });

  test('Vida Pleno: formulário até aos resultados', async ({ page, pageErrors }) => {
    await gotoReady(page, '/publico/simular/vida-pleno');
    await expect(page.getByText('SIMULADOR VIDA PLENO', { exact: true })).toBeVisible();

    // A data de nascimento não tem `name` nem <label>: chega-se a ela pelo título do campo.
    await page
      .getByText('Data de nascimento da 1º Pessoa Segura', { exact: true })
      .locator('xpath=ancestor::div[contains(@class,"flex-col")][1]//input[@type="date"]')
      .fill(birthDateForAge(40));
    // Capital mínimo do produto: 120 000 € (a API recusa abaixo disso).
    await page.locator('input[name="capital"]').fill('150000');
    // Fracionamento: dropdown próprio (PaymentSplittingSelector), input readonly sem nome.
    const splitting = page.getByText('Fracionamento', { exact: true }).locator('xpath=following-sibling::div[1]');
    await splitting.locator('input').click();
    await splitting.locator('div.cursor-pointer', { hasText: /^Mensal$/ }).click();
    await page.locator('input[name="date"]').fill(isoInDays(10));

    const outcome = await simulate(page, '/publico/simular/vida-pleno');

    if (outcome.ok) {
      await expect(page).toHaveURL(/\/simulacao-concluida-vida-pleno$/);
      await expect(page.getByText('SEGURO DE VIDA PLENO', { exact: true })).toBeVisible();
      // O prémio no ecrã é o `premioTotalFrac` da resposta, no fracionamento pedido.
      const premium = Number(outcome.body.data?.premioTotalFrac);
      expect(premium, 'premioTotalFrac na resposta').toBeGreaterThan(0);
      await expect(page.getByRole('button', { name: /^Prémio: / })).toHaveText(
        new RegExp(`^Prémio: ${amountRe(premium).source}\\s?€/mensal$`),
      );
    } else {
      await expect(insurerErrorPanel(page)).toBeVisible();
    }

    expectNoErrorsBut(pageErrors, outcome);
  });

  test('Vida Pleno: «Simular» vazio mostra os erros junto aos campos (LF-100259)', async ({ page, pageErrors }) => {
    await gotoReady(page, '/publico/simular/vida-pleno');
    const posts: string[] = [];
    page.on('request', (r) => {
      if (r.method() === 'POST') posts.push(r.url());
    });

    await page.getByRole('button', { name: 'Simular', exact: true }).click();

    // Resumo junto ao botão, com os quatro campos em falta.
    const summary = page.getByRole('alert').filter({ hasText: 'Verifique os campos assinalados' });
    await expect(summary).toBeVisible();
    for (const label of [
      'Data de nascimento da 1ª Pessoa Segura',
      'Capital Seguro',
      'Fracionamento',
      'Data de Início do Contrato',
    ]) {
      await expect(summary).toContainText(label);
    }
    // Um erro por campo, no próprio campo (<p> do InputError; o toast usa <div>).
    await expect(page.locator('p', { hasText: /^Campo obrigatório$/ })).toHaveCount(4);
    await expect(page.locator('input[name="capital"] + p')).toHaveText('Campo obrigatório');
    await expect(page.locator('input[name="date"] + p')).toHaveText('Campo obrigatório');

    expect(posts, 'nenhum POST com o formulário inválido').toEqual([]);
    expectNoPageErrors(pageErrors);
  });

  test('Saúde: formulário até aos resultados', async ({ page, pageErrors }) => {
    await gotoReady(page, '/publico/simular/saude');
    await expect(page.getByText('SIMULADOR SAÚDE', { exact: true })).toBeVisible();

    // A caixa «Este seguro é para si?» não tem <label>: o clique no texto não a marca.
    await page
      .getByText('Este seguro é para si?', { exact: true })
      .locator('xpath=preceding-sibling::input[@type="checkbox"]')
      .check();
    await page.locator('input[name="policyHolderAge"]').fill('35');

    const outcome = await simulate(page, '/publico/simular/saude');

    if (outcome.ok) {
      await expect(page).toHaveURL(/\/simulacao-concluida-saude$/);
      await expect(page.getByText('RESULTADOS DA SIMULAÇÃO', { exact: true })).toBeVisible();
      await expect(page.getByText('Seguro de saúde para 1 pessoa')).toBeVisible();
      // Cada plano mostra o prémio mensal em euros.
      await expect(
        page
          .getByText(new RegExp(`^${EURO_AMOUNT.source}$`))
          .locator('visible=true')
          .first(),
      ).toBeVisible();
    } else {
      await expect(insurerErrorPanel(page)).toBeVisible();
    }

    expectNoErrorsBut(pageErrors, outcome);
  });

  test('Acidentes Pessoais: formulário com profissão até aos resultados', async ({ page, pageErrors }) => {
    await gotoReady(page, '/publico/simular/acidentes-pessoais');

    await page.locator('input[name="birthday"]').fill(birthDateForAge(40));
    await page.locator('select[name="payment"]').selectOption({ label: 'Anual' });
    await page.locator('select[name="version"]').selectOption({ label: 'Profissional e Extra Profissional' });

    // ProfessionAutocomplete: botão que abre uma lista com pesquisa.
    await page.getByRole('button', { name: /Selecione ou pesquise uma profissão/ }).click();
    await page.getByPlaceholder('Digite para pesquisar profissão...').fill('professor');
    await page.getByRole('button', { name: /^PROFESSOR\s+Código: \d+/ }).click();
    await expect(page.getByRole('button', { name: /^PROFESSOR \(Código: \d+ \| Risco: \d\)/ })).toBeVisible();
    // As perguntas da profissão carregam antes de «Simular» ficar activo.
    await expect(page.getByRole('button', { name: 'Simular', exact: true })).toBeEnabled();

    const outcome = await simulate(page, '/publico/simular/acidentes-pessoais');

    if (outcome.ok) {
      await expect(page).toHaveURL(/\/simulacao-concluida-acidentes-pessoais$/);
      await expect(page.getByRole('heading', { name: 'Resultado da Simulação - Acidentes Pessoais' })).toBeVisible();
      await expect(page.getByRole('heading', { name: 'Planos Disponíveis' })).toBeVisible();
      const plans: { name: string; value: number }[] = outcome.body.data?.results ?? [];
      expect(plans.length, 'planos na resposta').toBeGreaterThan(0);
      for (const plan of plans) {
        await expect(page.getByRole('heading', { name: plan.name, exact: true, level: 4 })).toBeVisible();
      }
      // O prémio base do 1.º plano é o da resposta, por ano.
      await expect(
        page
          .getByText(new RegExp(`^${amountRe(plans[0].value).source}\\s?€/anual$`))
          .locator('visible=true')
          .first(),
      ).toBeVisible();
    } else {
      await expect(insurerErrorPanel(page)).toBeVisible();
    }

    expectNoErrorsBut(pageErrors, outcome);
  });

  test('Crédito Habitação: formulário até aos cenários', async ({ page, pageErrors }) => {
    await gotoReady(page, '/simular-credito');
    await expect(page.getByRole('heading', { name: 'Simulador de Crédito' })).toBeVisible();

    await page.getByLabel('Montante do empréstimo (€)').fill('150000');
    await page.getByLabel('Valor de aquisição (€)').fill('200000');
    await page.getByLabel('Prazo', { exact: false }).fill('30');
    await page.locator('#birth_date_1').fill(birthDateForAge(35));

    // Cálculo local (sem seguradora para a prestação): POST → 302 → resultados.
    await clickAndWaitForVisit(page, () => page.getByRole('button', { name: 'Ver a minha simulação' }).click());
    await expect(page).toHaveURL(/\/simular-credito\/resultados$/);

    await expect(page.getByRole('heading', { name: 'A sua simulação' })).toBeVisible();
    const summary = page.getByTestId('simulation-summary');
    // LF-100420 (01/10): o resumo passou a mostrar cêntimos («150 000,00 €»); aceita-se com ou sem.
    await expect(summary).toContainText(/150\s000(,00)?\s€/);
    await expect(summary).toContainText('30 anos');
    await expect(page.getByRole('button', { name: 'Taxa variável 6 meses' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Taxa fixa' })).toBeVisible();
    // LF-100420: a tabela deu lugar a linhas rótulo/valor (data-testid="sim-row"), empilhadas no telemóvel.
    await expect(page.getByTestId('sim-row').filter({ hasText: /Mensalidade/ }).first()).toContainText(/\d+,\d{2}\s?€/);
    // O contacto é um passo opcional DEPOIS dos cenários — está lá, e não se usa.
    await expect(page.getByRole('button', { name: 'Quero que um gestor me contacte' })).toBeVisible();

    expectNoPageErrors(pageErrors);
  });

  test.fail('D7 — Vida Habitação mostra os erros junto aos campos e foca o primeiro', async ({ page }) => {
    // D7: o simulador VH valida um campo de cada vez, por toast. Deve mostrar
    // todos os erros junto aos campos (como o VP, LF-100259) e focar o primeiro.
    await gotoReady(page, '/publico/simular/vida-habitacao');
    await page.getByRole('button', { name: 'Simular', exact: true }).click();

    const fieldErrors = page.locator('p', { hasText: /^Campo obrigatório$/ });
    await expect(fieldErrors.first()).toBeVisible();
    expect(await fieldErrors.count(), 'Prazo e Projeção assinalados ao mesmo tempo').toBeGreaterThanOrEqual(2);
    await expect(page.locator('input[name="prazo"]')).toBeFocused();
  });

  test.fail('D4 — erro da seguradora mostra o bloco de contacto', async ({ page }) => {
    // D4: quando a seguradora falha o visitante fica num beco sem saída e a
    // lead perde-se; o painel de erro devia oferecer contacto, como o crédito.
    await mockApiError(
      page,
      /\/publico\/simular\/vida-pleno$/,
      503,
      { success: false, error: 'Erro simulado 503' },
      { method: 'POST' },
    );
    await gotoReady(page, '/publico/simular/vida-pleno');

    await page
      .getByText('Data de nascimento da 1º Pessoa Segura', { exact: true })
      .locator('xpath=ancestor::div[contains(@class,"flex-col")][1]//input[@type="date"]')
      .fill(birthDateForAge(40));
    await page.locator('input[name="capital"]').fill('150000');
    const splitting = page.getByText('Fracionamento', { exact: true }).locator('xpath=following-sibling::div[1]');
    await splitting.locator('input').click();
    await splitting.locator('div.cursor-pointer', { hasText: /^Mensal$/ }).click();
    await page.locator('input[name="date"]').fill(isoInDays(10));
    await page.getByRole('button', { name: 'Simular', exact: true }).click();

    const panel = insurerErrorPanel(page);
    await expect(panel).toBeVisible();
    // Uma forma de contacto DENTRO do painel: telefone ou botão de contacto.
    await expect(
      panel
        .locator('a[href^="tel:"]')
        .or(panel.getByRole('button', { name: /contact/i }))
        .first(),
    ).toBeVisible();
  });
});
