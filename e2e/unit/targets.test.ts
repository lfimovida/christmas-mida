// Testes das guardas de alvos (e2e/helpers/targets.ts): URLs escritos de
// propósito para enganar uma comparação de texto (revisão A do #425, M2).
// Correr: npm run test:e2e:unit
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { checkTargets, hostOf, isProductionHost } from '../helpers/targets.ts';

const STAGING = 'https://lf-staging-authz.outsmartis.dev';
const DEV = 'https://lf.outsmartis.dev';

const refusedAsWrite = (writeUrl: string) => checkTargets({ publicUrl: '', backofficeUrl: '', writeUrl }).length > 0;
const refusedAnywhere = (url: string) => checkTargets({ publicUrl: url, backofficeUrl: '', writeUrl: '' }).length > 0;

test('âncora: os alvos normais passam', () => {
  assert.deepEqual(checkTargets({ publicUrl: DEV, backofficeUrl: DEV, writeUrl: STAGING }), []);
  assert.deepEqual(checkTargets({ publicUrl: DEV, backofficeUrl: STAGING, writeUrl: `${STAGING}/` }), []);
});

test('o hostname é o que o browser usa (credenciais, %2e, ponto IDN)', () => {
  assert.equal(hostOf('https://x@lf.outsmartis.dev'), 'lf.outsmartis.dev');
  assert.equal(hostOf('https://lf%2eoutsmartis.dev'), 'lf.outsmartis.dev');
  assert.equal(hostOf('https://lf。outsmartis.dev'), 'lf.outsmartis.dev');
  assert.equal(hostOf('https://lfimovida%2ept'), 'lfimovida.pt');
});

test('o DEV nunca é alvo de escrita, escreva-se como se escrever', () => {
  for (const url of [
    DEV,
    'https://x@lf.outsmartis.dev',
    'https://lf%2eoutsmartis.dev',
    'https://lf。outsmartis.dev',
    'https://LF.OUTSMARTIS.DEV/',
    'https://lf.outsmartis.dev.',
  ]) {
    assert.equal(refusedAsWrite(url), true, url);
  }
});

test('escrita: só lf-staging-*.outsmartis.dev', () => {
  assert.equal(refusedAsWrite('https://lf-staging-authz.outsmartis.dev'), false);
  assert.equal(refusedAsWrite('https://LF-STAGING-AUTHZ.outsmartis.dev'), false);
  for (const url of [
    'https://lf-staging-authz.outsmartis.dev.evil.example',
    'https://evil.example/lf-staging-authz.outsmartis.dev',
    'https://lf-staging-authz.outsmartis.dev@lf.outsmartis.dev',
    'http://f11fk8vyq1avqaxi7wahp0yu.65.108.142.178.sslip.io',
    'https://staging.outsmartis.dev',
  ]) {
    assert.equal(refusedAsWrite(url), true, url);
  }
});

test('produção é recusada em qualquer URL', () => {
  for (const url of [
    'https://lfimovida.pt',
    'https://www.lfimovida.pt',
    'https://lfimovida%2ept',
    'https://www.lfimovida。pt',
    'https://x@www.lfimovida.pt',
    'https://portugalatrabalhar.pt',
    'http://5.75.188.23',
    'http://100.107.20.86:8080',
  ]) {
    assert.equal(refusedAnywhere(url), true, url);
  }
  assert.equal(isProductionHost('notlfimovida.pt'), false);
});

test('só-leitura: só o DEV ou uma staging (é para lá que vão as passwords)', () => {
  const refusedAsRead = (backofficeUrl: string) =>
    checkTargets({ publicUrl: '', backofficeUrl, writeUrl: '' }).length > 0;
  assert.equal(refusedAsRead(DEV), false);
  assert.equal(refusedAsRead(STAGING), false);
  for (const url of [
    'http://f11fk8vyq1avqaxi7wahp0yu.65.108.142.178.sslip.io',
    'https://lf-seguros-prod.tail574592.ts.net',
    'http://[2a01:4f8::1]',
    'https://evil.example',
  ]) {
    assert.equal(refusedAsRead(url), true, url);
  }
});
