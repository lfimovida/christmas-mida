import { test } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';
import { expectPanelDrawn } from '../../helpers/panel-drawn.helper';

// LF-1795 / LF-100269: o SuperAdmin entrava nestas 8 rotas do painel
// (DashboardAccess::ROUTE_ROLES) e via a página vazia, porque o Index.jsx lhe
// dava o painel de Consultor. Desde o #1167 herda o painel do CEO. Só leitura.
const SUPERADMIN_ROUTES = [
  '/painel/analisar',
  '/painel/contratos',
  '/painel/pagamentos',
  '/painel/despesas',
  '/painel/total',
  '/painel/credito',
  '/painel/carteiras',
  '/painel/producao',
];

test.describe('SuperAdmin — o painel nunca abre em branco', () => {
  test.use({ role: 'superAdmin' });

  for (const path of SUPERADMIN_ROUTES) {
    test(`${path} desenha um painel`, async ({ page, pageErrors }) => {
      await gotoReady(page, path);
      await expectPanelDrawn(page, path);
      expectNoPageErrors(pageErrors);
    });
  }
});

// LF-1796: a coordenação tem o cartão «Leads» na página inicial, que abre
// /painel/leads; o painel dela não desenhava as leads.
test.describe('Coordenador(a) — /painel/leads (cartão «Leads» da página inicial)', () => {
  test.use({ role: 'coordinator' });

  test('/painel/leads desenha um painel', async ({ page, pageErrors }) => {
    await gotoReady(page, '/painel/leads');
    await expectPanelDrawn(page, '/painel/leads');
    expectNoPageErrors(pageErrors);
  });
});

// Controlo: o painel do CEO (inalterado pelo #1167) passa esta verificação,
// por isso um vermelho acima é o painel em branco, não a verificação.
test.describe('CEO — controlo da verificação', () => {
  test.use({ role: 'ceo' });

  test('/painel/analisar desenha um painel', async ({ page, pageErrors }) => {
    await gotoReady(page, '/painel/analisar');
    await expectPanelDrawn(page, '/painel/analisar');
    expectNoPageErrors(pageErrors);
  });
});
