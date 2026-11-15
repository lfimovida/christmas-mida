import crypto from 'node:crypto';
import { APIResponse } from '@playwright/test';
import { test, expect } from '../../../fixtures/test';

// LF-100876 (#1234): as páginas de /publico com {token} têm um tecto de
// leituras por IP (120/min) que conta GET **e** HEAD — o Route::get também
// responde a HEAD, e antes um HEAD passava ao lado do tecto e o 404/200 dizia
// na mesma se um token existe. Todas levam Referrer-Policy: no-referrer; os
// simuladores (sem token) não têm tecto nem o cabeçalho.
//
// Sem gastar o tecto: o servidor inteiro sai pelo mesmo IP e outras specs
// abrem páginas com token na mesma corrida. Três pedidos chegam: o
// X-RateLimit-Remaining do mesmo balde tem de descer em GET → HEAD → GET.
// Outras specs em paralelo só o fazem descer mais (a comparação é «menor»).
// Token aleatório de 64 caracteres: 404, nenhum dado real.

const bogus = () => crypto.randomBytes(32).toString('hex');

function remaining(res: APIResponse, what: string): number {
  const raw = res.headers()['x-ratelimit-remaining'];
  expect(raw, `${what}: sem X-RateLimit-Remaining (sem tecto de leituras?)`).toBeDefined();
  return Number(raw);
}

test.describe('Links públicos com token — tecto de leituras e Referrer-Policy', () => {
  for (const path of ['/publico/rgpd', '/publico/docs', '/publico/escolha']) {
    test(`${path}/{token}: HEAD conta para o mesmo tecto que o GET`, async ({ request }) => {
      const url = `${path}/${bogus()}`;
      const triple = async () => {
        const get1 = await request.get(url, { maxRedirects: 0 });
        const head = await request.head(url, { maxRedirects: 0 });
        const get2 = await request.get(url, { maxRedirects: 0 });
        const r = [
          remaining(get1, `GET ${path}`),
          remaining(head, `HEAD ${path}`),
          remaining(get2, `GET ${path} (depois do HEAD)`),
        ];
        return { get1, head, r };
      };
      // A janela de 1 min do balde do IP pode virar entre os 3 pedidos (o
      // contador volta a 120): uma nova tentativa, nunca mais do que uma.
      let t = await triple();
      if (!(t.r[1] < t.r[0] && t.r[2] < t.r[1])) t = await triple();
      const [r1, rh, r2] = t.r;
      expect(t.head.headers()['x-ratelimit-limit'], 'o HEAD está no balde das leituras (120/min)').toBe('120');
      expect(rh, 'o HEAD gastou uma leitura').toBeLessThan(r1);
      expect(r2, 'e o GET seguinte vê-a gasta').toBeLessThan(rh);

      for (const [method, res] of [['GET', t.get1], ['HEAD', t.head]] as const) {
        expect(res.status(), `${method} ${path} com um token que não existe`).toBe(404);
        expect(res.headers()['referrer-policy'], `${method} ${path}: Referrer-Policy`).toBe('no-referrer');
      }
    });
  }

  test('um simulador (sem token) não tem tecto nem Referrer-Policy', async ({ request }) => {
    for (const res of [
      await request.get('/publico/simular/vida-pleno', { maxRedirects: 0 }),
      await request.head('/publico/simular/vida-pleno', { maxRedirects: 0 }),
    ]) {
      expect(res.status()).toBe(200);
      expect(res.headers()['x-ratelimit-remaining'], 'simulador sem tecto de leituras').toBeUndefined();
      // Uma política do site inteiro mais tarde não é defeito; o no-referrer dos tokens é.
      expect(res.headers()['referrer-policy'], 'simulador sem o no-referrer dos tokens').not.toBe('no-referrer');
    }
  });
});
