import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { backofficeUrl } from '../../helpers/env';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';
import { dismissHomepagePopups } from '../../helpers/homepage.helper';
import { expectNoHorizontalScroll, fontSizePx, tapMobileAccountMenu } from '../../helpers/mobile.helper';
import { accountMenuTrigger } from '../../fixtures/pages/account-menu.page';

// Backoffice num telemóvel, como Consultor (staging).

/** Nome da pesquisa das Comissões (Components/Comissoes/ComissaoMonth.jsx). */
const COMMISSIONS_SEARCH = 'Procurar comissões por mês, ano ou estado';
test.describe('telemóvel — backoffice do Consultor', () => {
  test.use({ role: 'consultant' });

  for (const path of ['/pagina-inicial', '/leads', '/processos', '/comissoes']) {
    test(`${path} abre e cabe no ecrã`, async ({ page, pageErrors }) => {
      await gotoReady(page, backofficeUrl(path));
      await expect(page).toHaveURL(new RegExp(`${path}$`));
      await expect(page.locator('#app')).not.toBeEmpty();
      await expectNoHorizontalScroll(page);
      expectNoPageErrors(pageErrors);
    });
  }

  test('o menu da conta abre com toque e mostra «Terminar Sessão»', async ({ page }) => {
    await gotoReady(page, backofficeUrl('/pagina-inicial'));
    await dismissHomepagePopups(page);
    await tapMobileAccountMenu(page);
    await expect(page.getByRole('link', { name: 'Perfil' })).toBeVisible();
  });

  test('«+ Nova lead» abre o formulário no telemóvel', async ({ page }) => {
    await gotoReady(page, backofficeUrl('/leads'));
    await page.getByRole('button', { name: '+ Nova lead' }).tap();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByRole('heading', { name: 'Nova lead' })).toBeVisible();
    await dialog.getByRole('button', { name: 'Cancelar' }).tap();
    await expect(dialog).toBeHidden();
  });

  test('a pesquisa do Centro de Leads tem ≥16 px (o iOS não faz zoom)', async ({ page }) => {
    await gotoReady(page, backofficeUrl('/leads'));
    await expect(page.getByPlaceholder('Procurar nome/contacto')).toBeVisible();
    expect(await fontSizePx(page, 'input[placeholder="Procurar nome/contacto"]')).toBeGreaterThanOrEqual(16);
  });

  test('E3 — a pesquisa das Comissões tem ≥16 px em ecrãs de toque', async ({ page }) => {
    // A pesquisa mudou no LF-100369 D3 (filtra os resumos por mês/ano/estado):
    // o placeholder antigo «Procura um título de recibo...» já não existe.
    await gotoReady(page, backofficeUrl('/comissoes'));
    const search = page.getByRole('searchbox', { name: COMMISSIONS_SEARCH });
    await expect(search).toBeVisible();
    expect(await fontSizePx(page, `input[aria-label="${COMMISSIONS_SEARCH}"]`)).toBeGreaterThanOrEqual(16);
  });

  test('E4 — o gatilho do menu da conta tem pelo menos 44×44 px', async ({ page }) => {
    await gotoReady(page, backofficeUrl('/pagina-inicial'));
    // Com um pop-up aberto (aria-modal) o gatilho sai da árvore de acessibilidade.
    await dismissHomepagePopups(page);
    const box = await accountMenuTrigger(page).boundingBox();
    expect(box!.width).toBeGreaterThanOrEqual(44);
    expect(box!.height).toBeGreaterThanOrEqual(44);
  });
});
