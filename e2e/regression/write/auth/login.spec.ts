import { test, expect } from '../../../fixtures/test';
import { LoginPage } from '../../../fixtures/pages/login.page';
import { AccountMenu } from '../../../fixtures/pages/account-menu.page';
import { credentials, WRITE_URL } from '../../../helpers/env';
import { gotoReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors } from '../../../helpers/page-errors.helper';
import { e2eEmail } from '../../../helpers/test-data.helper';
import { dismissHomepagePopups } from '../../../helpers/homepage.helper';
import { mockApiSlow } from '../../../helpers/api-mock.helper';

/** lang/pt/passwords.php `sent` — a resposta neutra da recuperação (LF-100369 G9). */
const RESET_LINK_SENT =
  'Se este email estiver registado na plataforma, vai receber uma mensagem com um link para redefinir a palavra-passe.';

// Login / logout / recuperação de password / teclado. Cada teste inicia a sua
// própria sessão com a conta do Consultor (a sessão guardada pelo setup não é
// tocada: o logout do Laravel só invalida a sessão corrente).
// Estes testes escrevem passwords: sem trace, vídeo nem screenshot — um trace
// guarda em claro o que o `fill` escreveu (revisão A do #425, H1). Tem de ser
// ao nível do ficheiro (trace é opção de worker).
test.use({ trace: 'off', video: 'off', screenshot: 'off' });

test.describe('Autenticação', () => {
  test.skip(!WRITE_URL, 'E2E_WRITE_URL não definido');
  const consultant = credentials('consultant', 'write');
  test.skip(!consultant, 'Sem credenciais do Consultor');

  test('login com credenciais válidas leva à página inicial', { tag: '@predeploy' }, async ({ page, pageErrors }) => {
    const login = new LoginPage(page);
    await login.open();
    await login.login(consultant!.email, consultant!.password);
    await login.expectLoggedIn();
    expectNoPageErrors(pageErrors);
  });

  test('password errada: fica no login com a mensagem de erro', async ({ page }) => {
    const login = new LoginPage(page);
    await login.open();
    await login.login(consultant!.email, 'password-errada-E2E');
    await expect(login.wrongCredentials()).toBeVisible();
    await expect(page).toHaveURL(/\/iniciar-sessao$/);
  });

  test('conta inactiva é recusada com a razão', async ({ page }) => {
    const inactive = credentials('inactive', 'write');
    test.skip(!inactive, 'Sem credenciais da conta inactiva (E2E_INACTIVE_*)');
    const login = new LoginPage(page);
    await login.open();
    await login.login(inactive!.email, inactive!.password);
    await expect(page.getByText('O seu user está inativo, contate o suporte')).toBeVisible();
    await expect(page).toHaveURL(/\/iniciar-sessao$/);
  });

  test('teclado: Tab do email para a password e Enter submete', async ({ page }) => {
    const login = new LoginPage(page);
    await login.open();
    await login.email().focus();
    await page.keyboard.type(consultant!.email);
    await page.keyboard.press('Tab');
    await expect(login.password()).toBeFocused();
    await page.keyboard.type(consultant!.password);
    await page.keyboard.press('Enter');
    await login.expectLoggedIn();
  });

  test('logout pelo menu da conta termina a sessão', { tag: '@predeploy' }, async ({ page }) => {
    const login = new LoginPage(page);
    await login.open();
    await login.login(consultant!.email, consultant!.password);
    await login.expectLoggedIn();

    await dismissHomepagePopups(page);
    const menu = new AccountMenu(page);
    await menu.openWithMouse();
    await menu.logoutItem().click();
    await page.waitForURL((u) => u.pathname !== '/pagina-inicial');

    // A sessão acabou: a página inicial do backoffice manda para o login.
    await page.goto('/pagina-inicial');
    await expect(page).toHaveURL(/\/iniciar-sessao$/);
    await expect(login.email()).toBeVisible();
  });

  test('recuperar password: pedido para uma conta existente confirma o envio', { tag: '@predeploy' }, async ({ page }) => {
    // A staging envia email para o log (MAIL_MAILER=log). Desde o LF-100369 G9
    // a resposta é a mesma frase neutra para uma conta que existe, para uma
    // que não existe e para o pedido repetido dentro do minuto (travado):
    // PasswordResetLinkController::store → passwords.sent.
    await gotoReady(page, '/recuperar-password');
    await page.locator('#email').fill(consultant!.email);
    await page.getByRole('button', { name: 'Enviar link' }).click();
    await expect(page.getByRole('status')).toHaveText(RESET_LINK_SENT);
    await expect(page.getByText('Utilizador não está registado na nossa plataforma.')).toHaveCount(0);
  });

  test('o link «Esqueci-me da palavra-passe» abre a recuperação', async ({ page }) => {
    const login = new LoginPage(page);
    await login.open();
    await page.getByRole('link', { name: 'Esqueci-me da palavra-passe' }).click();
    await expect(page).toHaveURL(/\/recuperar-password$/);
    await expect(page.getByRole('button', { name: 'Enviar link' })).toBeVisible();
  });

  test('três cliques em «Login» com o servidor lento enviam um só pedido', async ({ page }) => {
    const login = new LoginPage(page);
    await login.open();
    await login.email().fill(consultant!.email);
    await login.password().fill('password-errada-E2E');
    // D6 dizia «3 cliques = 3 POSTs»; não se reproduz em ccf67d2b5 (o botão
    // fica bloqueado durante o pedido). Fica como teste normal, a guardar isso.
    // Servidor lento (2 s): os cliques seguintes caem com o primeiro pedido
    // ainda a decorrer — é aí que o botão tem de estar bloqueado.
    await mockApiSlow(page, /\/iniciar-sessao$/, 2_000, { method: 'POST' });
    let posts = 0;
    page.on('request', (r) => {
      if (r.method() === 'POST' && new URL(r.url()).pathname === '/iniciar-sessao') posts++;
    });
    await login.submit().click();
    await login.submit().click({ force: true });
    await login.submit().click({ force: true });
    await expect(login.wrongCredentials()).toBeVisible();
    expect(posts).toBe(1);
  });

  // ---- Problemas conhecidos (KNOWN-BUGS.md). Ficam verdes quando corrigidos. ----

  // Corrigidos no LF-100369 (B2, C1, C3, G9): ficam como testes normais.
  test('B2 — o menu da conta abre com o teclado', async ({ page }) => {
    const login = new LoginPage(page);
    await login.open();
    await login.login(consultant!.email, consultant!.password);
    await login.expectLoggedIn();
    await dismissHomepagePopups(page);
    const trigger = new AccountMenu(page).trigger();
    await trigger.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('button', { name: 'Terminar Sessão' })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button', { name: 'Terminar Sessão' })).toBeHidden();
  });

  test('C1 — os campos do login têm nome acessível', async ({ page }) => {
    const login = new LoginPage(page);
    await login.open();
    await expect(page.getByLabel('Email', { exact: true })).toBeVisible();
    await expect(page.getByLabel('Palavra-passe', { exact: true })).toBeVisible();
  });

  test('C3 — o botão de mostrar a password tem nome em pt-PT', async ({ page }) => {
    const login = new LoginPage(page);
    await login.open();
    await expect(page.getByRole('button', { name: /mostrar/i })).toBeVisible();
  });

  test('B1 — o campo com foco tem indicador visível', async ({ page }) => {
    const login = new LoginPage(page);
    await login.open();
    // Corrigido no LF-100369: o anel é desenhado na caixa à volta do campo
    // (`has-[input:focus]:ring-2` no LoginInput), não no <input> (que é
    // border-none / ring-0). Por isso conta o campo OU a caixa que o envolve
    // (avô: LoginInput > TextInput > input). Um indicador conta se for um
    // contorno, uma sombra ou uma borda com largura e cor visíveis.
    const indicatorVisible = () =>
      login.email().evaluate((input) =>
        [input, input.parentElement, input.parentElement?.parentElement].some((el) => {
          if (!el) return false;
          const s = getComputedStyle(el);
          const opaque = (c: string) => !/rgba\([^)]*,\s*0\)/.test(c) && c !== 'transparent';
          const outline = s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) > 0 && opaque(s.outlineColor);
          const shadow = s.boxShadow
            .split(/,(?![^(]*\))/)
            .some((sh) => opaque(sh) && /\s[1-9]\d*(\.\d+)?px/.test(sh.replace(/rgba?\([^)]*\)/, '')));
          const border = s.borderStyle !== 'none' && parseFloat(s.borderWidth) > 0 && opaque(s.borderColor);
          return outline || shadow || border;
        }),
      );
    await login.email().focus();
    await expect(login.email()).toBeFocused();
    expect(await indicatorVisible()).toBe(true);
  });

  test('G9 — recuperar password não revela se a conta existe', async ({ page }) => {
    await gotoReady(page, '/recuperar-password');
    await page.locator('#email').fill(e2eEmail('nao-existe'));
    await page.getByRole('button', { name: 'Enviar link' }).click();
    // Mensagem neutra, igual à de uma conta existente.
    await expect(page.getByRole('status')).toHaveText(RESET_LINK_SENT);
    await expect(page.getByText('Utilizador não está registado na nossa plataforma.')).toHaveCount(0);
  });
});
