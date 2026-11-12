// Testes da coerência dos links da página inicial (e2e/smoke/access.ts,
// homeLinksOutsideMatrix): um link-acção só passa se o destino estiver na
// matriz do papel (nota do Ricardo no #1051, LF-100707).
// Correr: npm run test:e2e:unit
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { ACCESS, HOME_ACTION_LINKS, homeLinksOutsideMatrix } from '../smoke/access.ts';

const RESET = '/proposta/resetar-e-redirecionar';
const SECTOR = '/proposta/sector-de-negocio';

test('âncora: link normal na matriz passa, fora da matriz é reportado', () => {
  const access = { allowed: ['/pagina-inicial', '/leads'] };
  assert.deepEqual(homeLinksOutsideMatrix(['/pagina-inicial', '/leads'], access), []);
  assert.deepEqual(homeLinksOutsideMatrix(['/leads', '/x-novo'], access), ['/x-novo']);
});

test('link-acção passa quando o destino está em allowed', () => {
  assert.deepEqual(homeLinksOutsideMatrix([RESET], { allowed: [SECTOR] }), []);
});

test('link-acção é reportado quando o destino só aparece em redirects (o papel não o abre)', () => {
  assert.deepEqual(homeLinksOutsideMatrix([RESET], { allowed: [], redirects: { [SECTOR]: '/painel' } }), [RESET]);
});

test('link-acção sem o destino na matriz é reportado (o buraco do #1051)', () => {
  assert.deepEqual(homeLinksOutsideMatrix([RESET], { allowed: ['/pagina-inicial'] }), [RESET]);
});

test('o padrão é ancorado: variantes do caminho não herdam a excepção', () => {
  const access = { allowed: [SECTOR] };
  assert.deepEqual(homeLinksOutsideMatrix([`${RESET}/x`, `/x${RESET}`], access), [`${RESET}/x`, `/x${RESET}`]);
});

test('defeito conhecido continua aceite (KNOWN_WRONG_HOME_LINKS)', () => {
  assert.deepEqual(homeLinksOutsideMatrix(['/organograma'], { allowed: [] }, ['/organograma']), []);
});

test('cada destino de HOME_ACTION_LINKS existe na matriz de pelo menos um papel', () => {
  for (const { target } of HOME_ACTION_LINKS) {
    const someone = Object.values(ACCESS).some((a) => a.allowed.includes(target));
    assert.ok(someone, `destino ${target} não está em nenhuma matriz (gralha?)`);
  }
});
