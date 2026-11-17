import { Page, Response, Route } from '@playwright/test';
import { test, expect } from '../../fixtures/test';
import { gotoReady, clickAndWaitForVisit } from '../../helpers/wait.helper';
import { expectNoPageErrors, PageErrors } from '../../helpers/page-errors.helper';
import { birthDateForAge, isoInDays } from '../../helpers/test-data.helper';
import { mockApiError } from '../../helpers/api-mock.helper';
import { PUBLIC_URL } from '../../helpers/env';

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
 * REGRA DURA (TEAM.md, LF-100956): nenhum pedido pode chegar à Real Vida a
 * partir deste servidor fora de uma demonstração combinada. Por omissão os 4
 * testes «formulário até aos resultados» (Vida Habitação, Vida Pleno, Saúde,
 * Acidentes Pessoais) respondem ao POST da simulação NO NAVEGADOR
 * (`page.route` → `fulfill`) com uma resposta SINTÉTICA (planos e preços
 * inventados, na forma real de cada simulador) e verificam o ecrã até aos
 * resultados com os valores dessa resposta. No Acidentes Pessoais também os
 * dois GET de apoio (profissões e perguntas), que o servidor reencaminharia
 * para a Real Vida, são respondidos assim. Cada teste prova que o pedido real
 * nunca saiu: 1 só interceção, nunca `continue`/`fallback` num POST, o marcador
 * `x-e2e-synthetic` em todas as respostas a POST e nenhum outro POST.
 *
 * Seguradora real (SÓ numa demonstração combinada): `E2E_REAL_INSURER=1`
 * desliga as respostas sintéticas e a guarda; os 4 testes submetem então uma
 * cotação verdadeira ao alvo (que chama a Real Vida). Desligado por omissão e
 * desligado no nightly. Só nesse modo vale `E2E_EXPECT_INSURER=0`: aceita o
 * painel «Dados não disponíveis» de uma staging sem credenciais Real Vida; por
 * omissão a simulação TEM de dar resultados.
 *
 * Nota: «Crédito Habitação» NÃO é interno — o POST dá um 302 e a página de
 * resultados faz a cotação do seguro no servidor (RealVidaHabitacaoSimulator,
 * SOAP em online.realvidaseguros.pt), pelo que não se pode responder no
 * navegador. Por isso, num alvo COM credenciais (DEV, prod) o teste só corre
 * com `E2E_REAL_INSURER=1`; numa staging (sem credenciais Real Vida) o servidor
 * não envia o pedido (RealVidaCredentials → InsurerNotConfiguredException) e o
 * teste corre sempre.
 */

const realInsurer = process.env.E2E_REAL_INSURER === '1';
// Stagings não têm credenciais Real Vida: aí o servidor nunca contacta a seguradora.
const targetIsStaging = /^https:\/\/lf-staging-[a-z0-9-]+\.outsmartis\.dev$/.test(PUBLIC_URL);
// Com respostas sintéticas a simulação tem sempre de dar resultados.
const expectInsurer = !realInsurer || process.env.E2E_EXPECT_INSURER !== '0';

test.describe.configure({ mode: 'serial', timeout: 180_000 });

/** Formato dos montantes nos resultados (pt-PT, 2 casas; o grupo de milhares é um espaço). */
const EURO_AMOUNT = /\d[\d\s.]*,\d{2}\s?€/;

function euros(value: number): string {
  return new Intl.NumberFormat('pt-PT', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(value);
}

/** «11,50» → regex que aceita espaço normal/não separável no grupo de milhares. */
function amountRe(value: number): RegExp {
  return new RegExp(euros(value).replace(/\s/g, '\\s').replace(/\./g, '\\.'));
}

const SYNTHETIC_HEADER = 'x-e2e-synthetic';

/** Respostas sintéticas (valores inventados) na forma dos controladores públicos de SimulateController. */
const VH_RESPONSE = {
  success: true,
  simulation_token: 'e2e-synthetic-token',
  simulation_id: 0,
  capital_adjustment: null,
  data: {
    premioTotalAnual: 1200,
    // 30 anos (o prazo pedido); o capital desce 5 000 € por ano.
    detalheSimulacaoProjectado: Array.from({ length: 30 }, (_, i) => ({
      ano: i + 1,
      capital: 150000 - i * 5000,
      premioTotal: 1200 - i * 30,
    })),
  },
};

const VP_RESPONSE = {
  success: true,
  simulation_token: 'e2e-synthetic-token',
  simulation_id: 0,
  capital_adjustment: null,
  data: {
    capital: 150000,
    numAno: 1,
    premioTotalFrac: 31.25,
    premioComercialAnual: 375,
    premioTotal: 390,
    listoCoberturasRVP: [{ nome: 'MORTE' }, { nome: 'INVALIDEZ TOTAL E PERMANENTE' }],
  },
};

const cob = (codigo: number, descricao: string, capital: number, premioTotal: number) => ({
  codigo,
  descricao,
  capital,
  premioTotal,
});
const SAUDE_RESPONSE = {
  success: true,
  simulation_token: 'e2e-synthetic-token',
  simulation_id: 0,
  data: {
    descontos: [
      { value: 0.05, numberOfProducts: 2 },
      { value: 0.1, numberOfProducts: 4 },
    ],
    // Prémios anuais que dividem por 12 em valores redondos: 12,00 / 20,00 / 50,00 €/mês.
    opcoesPlano: [
      {
        tipo: 40,
        premioTotal: 144,
        melhorOpcao: false,
        coberturasObrigatorias: [cob(0, 'COBERTURA PRINCIPAL', 0, 140)],
      },
      {
        tipo: 41,
        premioTotal: 240,
        melhorOpcao: true,
        coberturasObrigatorias: [cob(0, 'COBERTURA PRINCIPAL', 0, 230)],
      },
      {
        tipo: 42,
        premioTotal: 600,
        melhorOpcao: false,
        coberturasObrigatorias: [cob(0, 'COBERTURA PRINCIPAL', 0, 580)],
      },
    ].map((p) => ({
      ...p,
      coberturasOpcionais: [cob(46, 'CONSULTAS', 0, 60)],
    })),
  },
};

const AP_RESPONSE = {
  success: true,
  simulation_token: 'e2e-synthetic-token',
  simulation_id: 0,
  data: {
    results: [
      { name: 'S', value: 48.5, options: [] },
      { name: 'M', value: 72.25, options: [] },
      { name: 'L', value: 96, options: [] },
      { name: 'XL', value: 133.75, options: [] },
    ],
  },
};
const AP_PROFESSIONS = {
  success: true,
  data: [{ code: 4242, name: 'PROFESSOR', risk: 1 }],
};
const AP_QUESTIONS = { success: true, data: [] };

interface Guard {
  simulatePosts: () => number;
  otherPosts: string[];
  unsyntheticResponses: string[];
}

/**
 * Responde ao POST da simulação no navegador e regista tudo o que sai por POST.
 * Num POST nunca há `continue`/`fallback`: o pedido real não pode sair (um
 * método diferente, p. ex. o GET da própria página, passa com `fallback`).
 * `lookups` (Acidentes Pessoais): GET de apoio que o servidor passaria à Real
 * Vida, também respondidos aqui.
 */
async function guardSimulation(
  page: Page,
  path: string,
  response: unknown,
  lookups: { pattern: RegExp; body: unknown }[] = [],
): Promise<Guard> {
  let hits = 0;
  const otherPosts: string[] = [];
  const unsyntheticResponses: string[] = [];
  const synthetic = (body: unknown) => ({
    status: 200,
    contentType: 'application/json',
    headers: { [SYNTHETIC_HEADER]: '1' },
    body: JSON.stringify(body),
  });
  for (const lookup of lookups) {
    await page.route(
      (url) => lookup.pattern.test(url.pathname),
      async (route: Route) => {
        if (route.request().method() !== 'GET') {
          await route.abort(); // nunca passa à frente
          return;
        }
        await route.fulfill(synthetic(lookup.body));
      },
    );
  }
  await page.route(
    (url) => url.pathname === path,
    async (route: Route) => {
      if (route.request().method() !== 'POST') {
        await route.fallback(); // o GET é a própria página
        return;
      }
      hits++;
      await route.fulfill(synthetic(response));
    },
  );
  page.on('request', (req) => {
    if (req.method() === 'POST' && new URL(req.url()).pathname !== path) otherPosts.push(req.url());
  });
  page.on('response', (res) => {
    if (res.request().method() === 'POST' && res.headers()[SYNTHETIC_HEADER] !== '1') {
      unsyntheticResponses.push(res.url());
    }
  });
  return { simulatePosts: () => hits, otherPosts, unsyntheticResponses };
}

function expectSimulationWasSynthetic(guard: Guard): void {
  expect(guard.simulatePosts(), 'o POST da simulação foi interceptado (1 vez)').toBe(1);
  expect(guard.unsyntheticResponses, 'nenhum POST teve resposta do servidor').toEqual([]);
  expect(guard.otherPosts, 'nenhum outro POST (p. ex. o modal de contacto → lead)').toEqual([]);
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
    const guard = realInsurer ? null : await guardSimulation(page, '/publico/simular/vida-habitacao', VH_RESPONSE);
    await gotoReady(page, '/publico/simular/vida-habitacao');
    // LF-100369 F2: o título é o <h1> do GuestLayout (em maiúsculas só por CSS).
    await expect(
      page.getByRole('heading', {
        level: 1,
        name: 'Simulador Vida Habitação',
        exact: true,
      }),
    ).toBeVisible();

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
      await expect(page.getByRole('button', { name: /^Prémio: / })).toHaveText(new RegExp(`^Prémio: ${EURO_AMOUNT.source}`));
      // Tabela por ano: o 1.º ano leva o capital em dívida pedido.
      // Há uma versão móvel e uma de ecrã largo da tabela: só uma está visível.
      await expect(
        page
          .getByText(/^150\s000,00\s€$/)
          .locator('visible=true')
          .first(),
      ).toBeVisible();
      if (guard) {
        // Valores da resposta sintética: 1 200 €/ano em 12 recibos; 30 anos, o último com 5 000 € de capital.
        await expect(page.getByRole('button', { name: /^Prémio: / })).toHaveText(/^Prémio: 100,00\s?€\/mensal$/);
        await expect(
          page
            .getByText(/^5\s?000,00\s€$/)
            .locator('visible=true')
            .first(),
        ).toBeVisible();
      }
    } else {
      await expect(insurerErrorPanel(page)).toBeVisible();
    }

    expectNoErrorsBut(pageErrors, outcome);
    if (guard) expectSimulationWasSynthetic(guard);
  });

  test('Vida Pleno: formulário até aos resultados', async ({ page, pageErrors }) => {
    const guard = realInsurer ? null : await guardSimulation(page, '/publico/simular/vida-pleno', VP_RESPONSE);
    await gotoReady(page, '/publico/simular/vida-pleno');
    await expect(
      page.getByRole('heading', {
        level: 1,
        name: 'Simulador Vida Pleno',
        exact: true,
      }),
    ).toBeVisible();

    // A data de nascimento não tem `name`; tem <label> (o título do campo).
    await page
      .getByLabel('Data de nascimento da 1.ª Pessoa Segura', {
        exact: true,
      })
      .fill(birthDateForAge(40));
    // Capital mínimo do produto: 120 000 € (a API recusa abaixo disso).
    await page.locator('input[name="capital"]').fill('150000');
    // Fracionamento: <select> nativo com <label> (LF-100369 B7/B10).
    await page.getByLabel('Fracionamento', { exact: true }).selectOption({ label: 'Mensal' });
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
      if (guard) {
        expect(premium, 'prémio da resposta sintética').toBe(VP_RESPONSE.data.premioTotalFrac);
        await expect(page.getByRole('button', { name: /^Prémio: / })).toHaveText(/^Prémio: 31,25\s?€\/mensal$/);
      }
    } else {
      await expect(insurerErrorPanel(page)).toBeVisible();
    }

    expectNoErrorsBut(pageErrors, outcome);
    if (guard) expectSimulationWasSynthetic(guard);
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
    const guard = realInsurer ? null : await guardSimulation(page, '/publico/simular/saude', SAUDE_RESPONSE);
    await gotoReady(page, '/publico/simular/saude');
    await expect(
      page.getByRole('heading', {
        level: 1,
        name: 'Simulador Saúde',
        exact: true,
      }),
    ).toBeVisible();

    // A caixa «Este seguro é para si?» está dentro do seu <label>.
    await page.getByRole('checkbox', { name: 'Este seguro é para si?' }).check();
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
      if (guard) {
        // Prémios mensais da resposta sintética (anual ÷ 12): Simples, Completo, Total.
        for (const monthly of [12, 20, 50]) {
          await expect(
            page
              .getByText(new RegExp(`^${amountRe(monthly).source}\\s?€$`))
              .locator('visible=true')
              .first(),
          ).toBeVisible();
        }
      }
    } else {
      await expect(insurerErrorPanel(page)).toBeVisible();
    }

    expectNoErrorsBut(pageErrors, outcome);
    if (guard) expectSimulationWasSynthetic(guard);
  });

  test('Acidentes Pessoais: formulário com profissão até aos resultados', async ({ page, pageErrors }) => {
    // Profissões e perguntas são GET que o servidor passa à Real Vida: também sintéticos.
    const guard = realInsurer
      ? null
      : await guardSimulation(page, '/publico/simular/acidentes-pessoais', AP_RESPONSE, [
          {
            pattern: /\/acidentes-pessoais\/profissoes$/,
            body: AP_PROFESSIONS,
          },
          {
            pattern: /\/acidentes-pessoais\/perguntas\/\d+$/,
            body: AP_QUESTIONS,
          },
        ]);
    await gotoReady(page, '/publico/simular/acidentes-pessoais');

    await page.locator('input[name="birthday"]').fill(birthDateForAge(40));
    await page.locator('select[name="payment"]').selectOption({ label: 'Anual' });
    await page.locator('select[name="version"]').selectOption({ label: 'Profissional e Extra Profissional' });

    // ProfessionAutocomplete: botão que abre uma lista com pesquisa.
    await page
      .getByRole('button', {
        name: /Selecione ou pesquise uma profissão/,
      })
      .click();
    await page.getByPlaceholder('Digite para pesquisar profissão...').fill('professor');
    await page.getByRole('button', { name: /^PROFESSOR\s+Código: \d+/ }).click();
    await expect(
      page.getByRole('button', {
        name: /^PROFESSOR \(Código: \d+ \| Risco: \d\)/,
      }),
    ).toBeVisible();
    // As perguntas da profissão carregam antes de «Simular» ficar activo.
    await expect(page.getByRole('button', { name: 'Simular', exact: true })).toBeEnabled();

    const outcome = await simulate(page, '/publico/simular/acidentes-pessoais');

    if (outcome.ok) {
      await expect(page).toHaveURL(/\/simulacao-concluida-acidentes-pessoais$/);
      await expect(
        page.getByRole('heading', {
          name: 'Resultado da Simulação - Acidentes Pessoais',
        }),
      ).toBeVisible();
      await expect(page.getByRole('heading', { name: 'Planos Disponíveis' })).toBeVisible();
      const plans: { name: string; value: number }[] = outcome.body.data?.results ?? [];
      expect(plans.length, 'planos na resposta').toBeGreaterThan(0);
      for (const plan of plans) {
        await expect(
          page.getByRole('heading', {
            name: plan.name,
            exact: true,
            level: 4,
          }),
        ).toBeVisible();
      }
      // O prémio base do 1.º plano é o da resposta, por ano.
      await expect(
        page
          .getByText(new RegExp(`^${amountRe(plans[0].value).source}\\s?€/anual$`))
          .locator('visible=true')
          .first(),
      ).toBeVisible();
      if (guard) {
        expect(plans.map((p) => p.name)).toEqual(['S', 'M', 'L', 'XL']);
        await expect(page.getByText('48,50').locator('visible=true').first()).toBeVisible();
      }
    } else {
      await expect(insurerErrorPanel(page)).toBeVisible();
    }

    expectNoErrorsBut(pageErrors, outcome);
    if (guard) expectSimulationWasSynthetic(guard);
  });

  test('Crédito Habitação: formulário até aos cenários', { tag: '@predeploy' }, async ({ page, pageErrors }) => {
    test.skip(
      !realInsurer && !targetIsStaging,
      'Os resultados cotam a Real Vida no servidor: neste alvo só com E2E_REAL_INSURER=1 (demonstração combinada); numa staging corre sempre.',
    );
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
    await expect(
      page
        .getByTestId('sim-row')
        .filter({ hasText: /Mensalidade/ })
        .first(),
    ).toContainText(/\d+,\d{2}\s?€/);
    // O contacto é um passo opcional DEPOIS dos cenários — está lá, e não se usa.
    await expect(
      page.getByRole('button', {
        name: 'Quero que um gestor me contacte',
      }),
    ).toBeVisible();

    expectNoPageErrors(pageErrors);
  });

  test('D7 — Vida Habitação mostra os erros junto aos campos e foca o primeiro', async ({ page }) => {
    // D7 corrigido (LF-100369): o VH mostra todos os erros junto aos campos
    // (como o VP, LF-100259) e foca o primeiro, em vez de um toast por campo.
    await gotoReady(page, '/publico/simular/vida-habitacao');
    // LF-100956 (t3z): um formulário inválido não pode sair; se a validação partir,
    // o POST é BLOQUEADO aqui (nunca chega ao DEV nem à Real Vida) e o teste falha.
    const posts: string[] = [];
    await page.route('**/*', async (route) => {
      if (route.request().method() === 'POST') {
        posts.push(route.request().url());
        await route.abort();
        return;
      }
      await route.fallback();
    });
    await page.getByRole('button', { name: 'Simular', exact: true }).click();

    const fieldErrors = page.locator('p', {
      hasText: /^Campo obrigatório$/,
    });
    await expect(fieldErrors.first()).toBeVisible();
    expect(await fieldErrors.count(), 'Prazo e Projeção assinalados ao mesmo tempo').toBeGreaterThanOrEqual(2);
    await expect(page.locator('input[name="prazo"]')).toBeFocused();
    expect(posts, 'nenhum POST com o formulário inválido').toEqual([]);
  });

  test('D4 — erro da seguradora mostra o bloco de contacto', async ({ page }) => {
    // D4 corrigido (LF-100369): o painel de erro leva ao formulário de contacto
    // (lib/simulatorFailureContact.js) — um link «Pedir … contacto/contacte».
    await mockApiError(
      page,
      /\/publico\/simular\/vida-pleno$/,
      503,
      { success: false, error: 'Erro simulado 503' },
      { method: 'POST' },
    );
    await gotoReady(page, '/publico/simular/vida-pleno');

    await page
      .getByLabel('Data de nascimento da 1.ª Pessoa Segura', {
        exact: true,
      })
      .fill(birthDateForAge(40));
    await page.locator('input[name="capital"]').fill('150000');
    await page.getByLabel('Fracionamento', { exact: true }).selectOption({ label: 'Mensal' });
    await page.locator('input[name="date"]').fill(isoInDays(10));
    await page.getByRole('button', { name: 'Simular', exact: true }).click();

    const panel = insurerErrorPanel(page);
    await expect(panel).toBeVisible();
    // Uma forma de contacto DENTRO do painel: telefone, ou link/botão de contacto.
    await expect(
      panel
        .locator('a[href^="tel:"]')
        .or(panel.getByRole('link', { name: /contact/i }))
        .or(panel.getByRole('button', { name: /contact/i }))
        .first(),
    ).toBeVisible();
  });
});
