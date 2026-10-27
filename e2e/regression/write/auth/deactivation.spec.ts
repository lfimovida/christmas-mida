import { Browser, BrowserContext, Page } from '@playwright/test';
import { test, expect } from '../../../fixtures/test';
import { LoginPage } from '../../../fixtures/pages/login.page';
import { authFile, credentials, DEACTIVATION_TARGET_EMAIL, WRITE_URL } from '../../../helpers/env';
import { gotoReady } from '../../../helpers/wait.helper';
import { denyOptionalCookies } from '../../../helpers/cookies.helper';
import { anonymousContext, sessionUserName } from '../../../helpers/session.helper';

// Arquivo a meio da sessão (revisão F7): o CEO arquiva, pela UI, um Consultor
// que tem uma sessão aberta; o pedido seguinte dessa sessão já não entra. O
// login recusado sozinho não chegava: não diz nada de uma sessão que já
// existia. No fim o CEO repõe o Consultor, também pela UI.
// Escreve passwords: sem trace, vídeo nem screenshot (H1). Ao nível do ficheiro.
test.use({ trace: 'off', video: 'off', screenshot: 'off' });

const INACTIVE_MESSAGE = 'O seu user está inativo, contate o suporte';

/** Contexto do CEO na staging (sessão guardada pelo setup). */
async function ceoContext(browser: Browser): Promise<BrowserContext> {
  const ctx = await browser.newContext({ baseURL: WRITE_URL, storageState: authFile('ceo', 'write') });
  await denyOptionalCookies(ctx, [WRITE_URL]);
  return ctx;
}

/** Visitante que inicia sessão com a conta a arquivar. */
async function loginAsTarget(browser: Browser): Promise<{ ctx: BrowserContext; page: Page; login: LoginPage }> {
  const target = credentials('deactivationTarget', 'write')!;
  const ctx = await anonymousContext(browser, WRITE_URL);
  await denyOptionalCookies(ctx, [WRITE_URL]);
  const page = await ctx.newPage();
  const login = new LoginPage(page);
  await login.open();
  await login.login(target.email, target.password);
  return { ctx, page, login };
}

/** Secção da lista /equipa pelo título («Consultores», «Inativos»): um <section> com <h2> (TeamDisplay). */
function staffSection(page: Page, title: string) {
  return page.locator('section').filter({ has: page.getByRole('heading', { level: 2, name: title, exact: true }) });
}

/** Cartão de uma pessoa numa secção (o nome é um span solto; sobe ao cartão). */
function memberCard(page: Page, section: string, name: string) {
  return staffSection(page, section).getByText(name, { exact: true }).locator('xpath=..');
}

async function searchStaff(page: Page, name: string): Promise<void> {
  await gotoReady(page, '/equipa');
  await page.getByPlaceholder('Procura aqui um utilizador...').fill(name);
}

/**
 * Repõe o papel de Consultor pela UI: ficha do utilizador → «Cargo a
 * desempenhar» → Consultor(a) → popup do supervisor (mantém o actual) →
 * «Confirmar e Guardar» (StaffController::update, ramo supervisor_confirmation).
 */
async function restoreConsultant(page: Page, editPath: string, onlyIfArchived = false): Promise<void> {
  await gotoReady(page, editPath);
  const roleBox = (label: string) =>
    page
      .locator('div.inline-flex')
      .filter({ has: page.getByText(label, { exact: true }) })
      .locator('input[type="checkbox"]');
  const consultant = roleBox('Consultor(a)');
  // Rede de segurança: o arquivo pode não ter chegado a gravar.
  if (onlyIfArchived && !(await roleBox('Inativo(a)').isChecked())) return;
  await expect(roleBox('Inativo(a)')).toBeChecked();
  await expect(consultant).not.toBeChecked();
  await consultant.check();
  await expect(page.getByText('Confirmar Supervisor')).toBeVisible();
  const save = page.waitForResponse(
    (r) => r.request().method() === 'PATCH' && new URL(r.url()).pathname === editPath.replace(/\/editar$/, ''),
  );
  await page.getByRole('button', { name: 'Confirmar e Guardar' }).click();
  expect((await save).status()).toBeLessThan(400);
  await expect(page.getByText('Cargo e supervisor atualizados com sucesso!')).toBeVisible();
  await page.reload();
  await expect(consultant).toBeChecked();
}

test.describe('Conta arquivada a meio da sessão', () => {
  test.describe.configure({ mode: 'serial' });
  test.skip(!WRITE_URL, 'E2E_WRITE_URL não definido');
  test.skip(!credentials('ceo', 'write'), 'Sem credenciais do CEO na staging');
  test.skip(
    !credentials('deactivationTarget', 'write'),
    'Sem credenciais da conta a arquivar (E2E_WRITE_DEACTIVATION_TARGET_*; ver e2e/seed)',
  );

  let targetCtx: BrowserContext | undefined;
  let targetPage: Page;
  let targetName = '';
  let editPath = '';
  let archived = false;
  let restored = false;

  test('o Consultor inicia sessão e fica com ela aberta', async ({ browser }) => {
    // PIN de identidade (revisão C, M3): este teste ARQUIVA a conta — só pode
    // ser a conta de teste criada pelo seed, nunca a que o ambiente disser.
    expect(credentials('deactivationTarget', 'write')?.email).toBe(DEACTIVATION_TARGET_EMAIL);
    const session = await loginAsTarget(browser);
    targetCtx = session.ctx;
    targetPage = session.page;
    await session.login.expectLoggedIn();
    // O nome lê-se de uma página carregada de raiz (como displayNameOf).
    await gotoReady(targetPage, '/perfil');
    targetName = await sessionUserName(targetPage);
    expect(targetName.length).toBeGreaterThan(0);
  });

  test('o CEO arquiva o Consultor pela UI', async ({ browser }) => {
    expect(targetName, 'o teste anterior tem de ter lido o nome').not.toBe('');
    const ctx = await ceoContext(browser);
    const page = await ctx.newPage();

    await searchStaff(page, targetName);
    const card = memberCard(page, 'Consultores', targetName);
    await expect(card).toBeVisible();
    await card.getByRole('button', { name: 'Editar' }).click();
    await page.waitForURL(/\/equipa\/\d+\/editar$/);
    editPath = new URL(page.url()).pathname;
    // Antes de arquivar: a ficha aberta é mesmo a da conta de teste.
    await expect(page.locator('input#email')).toHaveValue(DEACTIVATION_TARGET_EMAIL);

    // O confirm() nativo; a resposta que interessa é a do GET para onde o POST redirecciona.
    let confirmText = '';
    page.once('dialog', (d) => {
      confirmText = d.message();
      void d.accept();
    });
    const archivePath = editPath.replace(/\/editar$/, '/arquivar');
    const afterArchive = page.waitForResponse(
      (r) =>
        r.request().redirectedFrom()?.method() === 'POST' &&
        new URL(r.request().redirectedFrom()!.url()).pathname === archivePath,
    );
    archived = true;
    await page.getByRole('button', { name: 'Arquivar Utilizador' }).click();
    const res = await afterArchive;
    expect(confirmText).toBe('Tem a certeza que deseja arquivar este utilizador? Esta ação não pode ser desfeita.');
    expect(new URL(res.url()).pathname).toBe('/equipa');
    // A página não mostra este flash (onSuccess faz outra visita): lê-se da resposta Inertia.
    expect((await res.json()).props.flash.success).toBe('Utilizador arquivado com sucesso!');
    await page.waitForURL(/\/equipa$/);

    // Persistiu: depois de recarregar está em «Inativos» e já não em «Consultores».
    await page.reload();
    await searchStaff(page, targetName);
    await expect(memberCard(page, 'Inativos', targetName)).toBeVisible();
    await expect(memberCard(page, 'Inativos', targetName)).toContainText('Inativo(a)');
    await expect(memberCard(page, 'Consultores', targetName)).toHaveCount(0);
    await ctx.close();
  });

  // Quem termina esta sessão, na staging, é o arquivo e não o middleware:
  // User::syncRoles → endAllSessions() apaga as sessões do utilizador
  // (SESSION_DRIVER=database) e roda o remember_token. O pedido seguinte já
  // chega sem utilizador: o `auth` manda para o login, SEM a frase do
  // EnsureUserIsActive (que só se vê quando a sessão sobrevive ao arquivo).
  // Por isso este teste prova «a sessão acaba», não qual das duas defesas a
  // acabou; o middleware sozinho prova-se em tests/Feature/InactiveUserSessionTest.php.
  test('a sessão aberta do Consultor acaba no pedido seguinte', async () => {
    expect(archived, 'o teste anterior tem de ter arquivado a conta').toBe(true);
    // Antes do arquivo esta sessão abria a página inicial (primeiro teste).
    await targetPage.goto('/pagina-inicial');
    await expect(targetPage).toHaveURL(/\/iniciar-sessao$/);
    await expect(new LoginPage(targetPage).email()).toBeVisible();

    // A sessão foi mesmo destruída: um pedido seguinte já não tem utilizador.
    const probe = await targetCtx!.request.get('/perfil', { maxRedirects: 0 });
    expect(probe.status()).toBe(302);
    expect(probe.headers()['location']).toMatch(/\/iniciar-sessao$/);
  });

  test('um login novo com a conta arquivada é recusado com a razão', async ({ browser }) => {
    const { ctx, page } = await loginAsTarget(browser);
    await expect(page.getByText(INACTIVE_MESSAGE)).toBeVisible();
    await expect(page).toHaveURL(/\/iniciar-sessao$/);
    await ctx.close();
  });

  test('o CEO repõe o Consultor pela UI e ele volta a entrar', async ({ browser }) => {
    expect(editPath).toMatch(/^\/equipa\/\d+\/editar$/);
    const ctx = await ceoContext(browser);
    await restoreConsultant(await ctx.newPage(), editPath);
    await ctx.close();
    restored = true;

    const session = await loginAsTarget(browser);
    await session.login.expectLoggedIn();
    await gotoReady(session.page, '/perfil');
    expect(await sessionUserName(session.page)).toBe(targetName);
    await session.ctx.close();
  });

  // Rede de segurança: uma falha a meio não pode deixar a conta arquivada para
  // a próxima corrida. Também repõe: E2E_SEED_ROLES=DeactivationTarget e2e/seed/seed-staging.sh.
  test.afterAll(async ({ browser }) => {
    await targetCtx?.close();
    if (archived && !restored && editPath) {
      const ctx = await ceoContext(browser);
      await restoreConsultant(await ctx.newPage(), editPath, true);
      await ctx.close();
    }
  });
});
