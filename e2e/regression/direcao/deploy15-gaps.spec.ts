import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';
import { expectNoHorizontalScroll } from '../../helpers/mobile.helper';
import { expectSideGutter } from '../../helpers/gutter.helper';

// LF-100999 — lacunas de cobertura do deploy 15 (triagem t40, 16/11), lado
// só-leitura (a fixture bloqueia qualquer pedido que não seja GET).

const PHONE = { width: 390, height: 844 };

test.describe('CEO — margens no telemóvel (#1205, LF-100865)', () => {
  test.use({ role: 'ceo', viewport: PHONE });

  test('Manual → criar artigo: o conteúdo não encosta às margens', async ({ page, pageErrors }) => {
    await gotoReady(page, '/admin/manual/criar');
    await expectSideGutter(page, page.locator('main div.max-w-5xl > *'));
    await expectNoHorizontalScroll(page);
    expectNoPageErrors(pageErrors);
  });

  test('Manual → editar artigo: o conteúdo não encosta às margens', async ({ page, pageErrors }) => {
    await gotoReady(page, '/admin/manual');
    const edit = page.locator('main a[href*="/admin/manual/"][href$="/editar"]').first();
    // A staging é uma cópia sanitizada com artigos do manual: sem nenhum, falha (não verde por omissão).
    await expect(edit, 'há pelo menos um artigo do manual para editar').toHaveCount(1);
    const href = await edit.getAttribute('href');
    await gotoReady(page, href!);
    await expectSideGutter(page, page.locator('main div.max-w-5xl > *'));
    await expectNoHorizontalScroll(page);
    expectNoPageErrors(pageErrors);
  });

  test('Perfil: os cartões não encostam às margens', async ({ page, pageErrors }) => {
    await gotoReady(page, '/perfil');
    await expectSideGutter(page, page.locator('main div.max-w-7xl > div.bg-white'));
    await expectNoHorizontalScroll(page);
    expectNoPageErrors(pageErrors);
  });
});

test.describe('CEO — editar staff no telemóvel (#1091, LF-100787)', () => {
  test.use({ role: 'ceo', viewport: PHONE });

  test('a ficha de um colaborador cabe a 390 px (cartões p-6 em vez de p-10)', async ({ page, pageErrors }) => {
    await gotoReady(page, '/equipa');
    // «Editar» é um botão (router.visit para staff.edit), não um link.
    const edit = page.locator('main').getByRole('button', { name: 'Editar', exact: true }).first();
    await expect(edit, 'a lista da equipa tem pelo menos um botão «Editar»').toBeVisible();
    await edit.click();
    await page.waitForURL(/\/equipa\/\d+\/editar(\?.*)?$/);
    await page.waitForLoadState('networkidle');
    await expect(page.locator('main form, main .rounded-2xl').first()).toBeVisible();
    await expectNoHorizontalScroll(page);
    // Os cartões da ficha (rounded-2xl) não transbordam o ecrã.
    await expectSideGutter(page, page.locator('main div.bg-white.rounded-2xl:visible'), 0);
    expectNoPageErrors(pageErrors);
  });
});

test.describe('CEO — Estúdio de Marketing v1 (#795, LF-1558)', () => {
  test.use({ role: 'ceo' });

  test('abre para o CEO com o histórico, sem gerar nada', async ({ page, pageErrors }) => {
    // MARKETING_STUDIO_ENABLED está desligado por omissão: aí ninguém o vê
    // (404 para todos) e não há nada a testar neste alvo.
    const res = await page.request.get('/marketing/estudio');
    // Um alvo que declara o Estúdio ligado (E2E_MARKETING_STUDIO_ON=1) e responde 404 é uma falha.
    if (process.env.E2E_MARKETING_STUDIO_ON !== '1') test.skip(res.status() === 404, 'MARKETING_STUDIO_ENABLED desligado neste alvo');
    expect(res.status()).toBe(200);

    await gotoReady(page, '/marketing/estudio');
    await expect(page.getByRole('heading', { level: 1, name: 'Estúdio de Marketing' })).toBeVisible();
    await expect(page).toHaveTitle(/Estúdio de Marketing/);
    // Só leitura: nenhum botão de gerar é carregado (a fixture recusaria o POST).
    expectNoPageErrors(pageErrors);
  });
});
