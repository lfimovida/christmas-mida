import type { APIResponse, Browser, Page } from '@playwright/test';
import { test, expect } from '../../../fixtures/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { authFile, baseFor, credentials } from '../../../helpers/env';

// LF-100841 — a entrega de um teste de avaliação pelo formando, nos dois casos
// que davam erro no servidor:
//   - LF-100399 (#1169): o mesmo question_id duas vezes no pedido batia no
//     índice único (attempt_id, question_id) e dava 500; tem de ser 422.
//   - LF-100564: duas entregas ao mesmo tempo (duplo clique, dois separadores)
//     corrigiam a tentativa duas vezes; tem de ficar UMA correção (2 respostas).
//
// O teste é o «E2E · envio duplo (LF-100841)» do seed e2e/seed/seed-staging.sh
// (seed-staging-quiz.php): 2 perguntas de escolha múltipla, correção automática.
// Um teste entregue só se repete depois de voltar a ser atribuído (LF-100237):
// por isso cada corrida começa com o Diretor da Academia a atribuí-lo de novo
// ao formando, pela rota da UI. É só isso que se escreve fora da tentativa.

const QUIZ_TITLE = 'E2E · envio duplo (LF-100841)';
const NO_SEED = `Teste «${QUIZ_TITLE}» não atribuído ao formando de escrita: corre e2e/seed/seed-staging.sh <uuid> nesta staging`;

type Option = { id: number; opcao: string };
type Question = { id: number; options: Option[] };

/** Props Inertia da página corrente (history.state depois de uma visita, senão o data-page). */
async function props<T>(page: Page): Promise<T> {
  return page.evaluate(() => {
    const fromHistory = (window.history.state as { page?: { props?: unknown } } | null)?.page?.props;
    if (fromHistory) return fromHistory;
    const raw = document.getElementById('app')?.getAttribute('data-page');
    return raw ? JSON.parse(raw).props : {};
  }) as Promise<T>;
}

/** Cabeçalho CSRF do Laravel a partir do cookie XSRF-TOKEN do contexto. */
async function xsrf(page: Page): Promise<Record<string, string>> {
  const cookie = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN');
  if (!cookie) throw new Error('Sem cookie XSRF-TOKEN: a sessão não abriu nenhuma página');
  return { 'X-XSRF-TOKEN': decodeURIComponent(cookie.value) };
}

function location(res: APIResponse): string {
  return new URL(res.headers()['location'] ?? '', baseFor('write')).pathname;
}

async function directorReassigns(browser: Browser, quizId: number, traineeEmail: string): Promise<void> {
  const ctx = await browser.newContext({ storageState: authFile('academyDirector', 'write'), baseURL: baseFor('write') });
  try {
    const page = await ctx.newPage();
    await gotoReady(page, `/academia/quizzes/${quizId}/atribuir`);
    const { trainees } = await props<{ trainees: { id: number; user?: { email?: string } }[] }>(page);
    const trainee = trainees.find((t) => t.user?.email?.toLowerCase() === traineeEmail.toLowerCase());
    expect(trainee, `formando ${traineeEmail} na lista de atribuição`).toBeTruthy();
    const res = await page.request.post(`/academia/quizzes/${quizId}/atribuir`, {
      headers: await xsrf(page),
      form: { 'trainee_ids[0]': String(trainee!.id) },
      maxRedirects: 0,
    });
    expect(res.status(), 'atribuir de novo redirecciona').toBe(302);
  } finally {
    await ctx.close();
  }
}

test.describe('Academia — entrega do teste de avaliação (LF-100399, LF-100564)', () => {
  test.use({ role: 'trainee' });

  test('repetir uma pergunta dá 422 e duas entregas simultâneas corrigem uma vez', async ({ page, browser }) => {
    const traineeEmail = credentials('trainee', 'write')?.email;
    test.skip(!traineeEmail, 'Sem E2E_WRITE_TRAINEE_EMAIL');

    // 1. O teste semeado, na lista do formando.
    await gotoReady(page, '/academia/meus-quizzes');
    const { quizzes } = await props<{ quizzes: { quiz: { id: number; titulo: string } }[] }>(page);
    const quizId = quizzes.find((q) => q.quiz.titulo === QUIZ_TITLE)?.quiz.id;
    expect(quizId, NO_SEED).toBeTruthy();

    // 2. Nova atribuição (permite uma nova tentativa depois da da noite anterior).
    await directorReassigns(browser, quizId!, traineeEmail!);

    // 3. Iniciar: redirecciona para a página de responder da tentativa.
    const started = await page.request.post(`/academia/quizzes/${quizId}/iniciar`, {
      headers: await xsrf(page),
      maxRedirects: 0,
    });
    expect(started.status()).toBe(302);
    const takePath = location(started);
    const attemptId = Number(takePath.match(/^\/academia\/tentativas\/(\d+)\/responder$/)?.[1]);
    expect(attemptId, `iniciar levou a ${takePath}, não a uma tentativa`).toBeGreaterThan(0);

    await gotoReady(page, takePath);
    const { quiz } = await props<{ quiz: { questions: Question[] } }>(page);
    expect(quiz.questions).toHaveLength(2);
    // A opção certa pelo texto do seed: a página do formando não tem de expor is_correct.
    const right = (q: Question) => {
      const o = q.options.find((x) => x.opcao === 'Certa');
      if (!o) throw new Error(`pergunta ${q.id} sem a opção «Certa» do seed`);
      return o;
    };
    const [q1, q2] = quiz.questions;
    const submitUrl = `/academia/tentativas/${attemptId}/submeter`;

    // 4. LF-100399: a mesma pergunta duas vezes → erro de validação, não 500.
    const dup = await page.request.post(submitUrl, {
      headers: { ...(await xsrf(page)), Accept: 'application/json' },
      data: {
        answers: [
          { question_id: q1.id, selected_option_id: right(q1).id },
          { question_id: q1.id, selected_option_id: right(q1).id },
        ],
      },
    });
    expect(dup.status(), 'question_id repetido').toBe(422);
    expect(Object.keys((await dup.json()).errors ?? {})).toContain('answers.1.question_id');

    // 5. LF-100564: várias entregas válidas ao mesmo tempo (5, para a corrida
    // acontecer mesmo com a latência da staging). Nível «smoke»: o bloqueio e o
    // índice único (attempt_id, question_id) já impedem respostas a dobrar, por
    // isso o que esta parte apanha é sobretudo um 500 na corrida.
    const answers = [q1, q2].map((q) => ({ question_id: q.id, selected_option_id: right(q).id }));
    const headers = await xsrf(page);
    const both = await Promise.all(
      [0, 1, 2, 3, 4].map(() => page.request.post(submitUrl, { headers, data: { answers }, maxRedirects: 0 })),
    );
    // As que chegam depois de uma acabar voltam para trás («já foi submetido»);
    // as que esperam pelo bloqueio vão para o resultado da primeira. Nunca um 500.
    const showPath = `/academia/tentativas/${attemptId}`;
    for (const res of both) {
      expect(res.status(), 'entrega simultânea').toBe(302);
      expect([showPath, takePath]).toContain(location(res));
    }
    expect(both.map(location), 'pelo menos uma entrega leva ao resultado').toContain(showPath);

    // …e a tentativa foi corrigida UMA vez: avaliada, 2 respostas, 10 pontos.
    await gotoReady(page, showPath);
    const { attempt } = await props<{ attempt: { status: string; score: string | number; answers: unknown[] } }>(page);
    expect(attempt.status).toBe('graded');
    expect(attempt.answers).toHaveLength(2);
    expect(Number(attempt.score)).toBe(10);
  });
});
