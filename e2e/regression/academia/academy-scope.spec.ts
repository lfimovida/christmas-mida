import fs from 'node:fs';
import { test } from '../../fixtures/test';
import { expectPageLoads, expectRefused } from '../../helpers/smoke.helper';

// LF-100495 PR-2 (#929): um formador só abre os testes, rascunhos e sessões do
// calendário que são dele (ou da turma dele, ou de uma turma global). Antes
// abria os de qualquer formador pelo id. O seed e2e/seed/seed-staging-academy-scope.php
// repõe uma turma, um teste, um rascunho e uma sessão de OUTRO formador
// (sintético) e grava os ids no JSON de E2E_ACADEMY_SCOPE_FILE. O Diretor da
// Academia (gere a Academia, passa por cima do âmbito) abre os mesmos ids com
// 200: o 403 do formador é âmbito, não um id que não existe.
// Fora daqui (só PHP, AcademyRecordScopeTest): documentos marcados para um
// formando (#12), esquemas dos links (#39), as atribuições POST (422).
// Sem o ficheiro a spec FALHA (nunca salta). Só GETs.

const KEYS = ['quizId', 'directorQuizId', 'draftId', 'scheduleId'] as const;
type ScopeIds = Record<(typeof KEYS)[number], number>;

function loadIds(): ScopeIds {
  const file = process.env.E2E_ACADEMY_SCOPE_FILE?.trim();
  if (!file) {
    throw new Error('E2E_ACADEMY_SCOPE_FILE não definido: aponta para o JSON que e2e/seed/seed-staging.sh escreve');
  }
  if (!fs.existsSync(file)) throw new Error(`E2E_ACADEMY_SCOPE_FILE=${file} não existe: corre o seed antes da spec`);
  const ids = JSON.parse(fs.readFileSync(file, 'utf8')) as Partial<ScopeIds>;
  const missing = KEYS.filter((k) => !Number.isInteger(ids[k]));
  if (missing.length) throw new Error(`${file} sem os ids: ${missing.join(', ')} (seed desactualizado?)`);
  return ids as ScopeIds;
}

const ROUTES: [string, (ids: ScopeIds) => string][] = [
  ['o teste (ver)', (ids) => `/academia/formador/quizzes/${ids.quizId}`],
  ['o teste (atribuir)', (ids) => `/academia/formador/quizzes/${ids.quizId}/atribuir`],
  ['o teste (editar)', (ids) => `/academia/formador/quizzes/${ids.quizId}/editar`],
  ['o rascunho (editar)', (ids) => `/academia/formador/rascunhos/${ids.draftId}/editar`],
  ['a sessão do calendário', (ids) => `/academia/formador/calendario/${ids.scheduleId}`],
];

test.describe('Formador — registos de outro formador', () => {
  test.use({ role: 'trainer' });

  test('não abre o teste, o rascunho nem a sessão de outro formador (403)', async ({ page, pageErrors }) => {
    const ids = loadIds();
    // Controlo positivo: o formador entra na rota do formador e abre um teste
    // do diretor (formador_id null) — o 403 abaixo só pode vir do âmbito.
    await expectPageLoads(page, pageErrors, '/academia/formador/quizzes');
    await expectPageLoads(page, pageErrors, `/academia/formador/quizzes/${ids.directorQuizId}`);
    for (const [, path] of ROUTES) {
      await expectRefused(page, path(ids), '403');
    }
  });
});

test.describe('Diretor da Academia — registos de outro formador', () => {
  test.use({ role: 'academyDirector' });

  for (const [what, path] of ROUTES) {
    test(`abre ${what} (gere a Academia)`, async ({ page, pageErrors }) => {
      await expectPageLoads(page, pageErrors, path(loadIds()));
    });
  }
});
