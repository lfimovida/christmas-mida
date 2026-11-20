import { test } from '../fixtures/test';
import { expectPageLoads } from '../helpers/smoke.helper';

// Site público (DEV por omissão): cada página abre sem erro de consola nem
// 4xx/5xx da própria origem. Só leitura — nenhum formulário é submetido aqui.
const PUBLIC_PAGES = [
  '/inicio',
  '/sobre',
  '/simular',
  '/publico/simular/vida-habitacao',
  '/publico/simular/vida-pleno',
  '/publico/simular/saude',
  '/publico/simular/acidentes-pessoais',
  '/simular-credito',
  '/financiamento',
  '/recrutamento',
  '/imobiliario',
  '/condicoes-gerais',
  '/politica-privacidade',
  '/cookies',
  '/publico/simulacoes',
  '/iniciar-sessao',
  '/recuperar-password',
];

test.describe('smoke — site público', () => {
  for (const path of PUBLIC_PAGES) {
    test(`abre ${path}`, async ({ page, pageErrors }) => {
      await expectPageLoads(page, pageErrors, path);
    });
  }

  test('/ leva à página inicial pública', { tag: '@predeploy' }, async ({ page, pageErrors }) => {
    await expectPageLoads(page, pageErrors, '/', '/inicio');
  });
});
