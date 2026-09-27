import fs from 'node:fs';
import { test as setup, expect } from '@playwright/test';
import { AUTH_DIR, ROLES, BACKOFFICE_URL, authFile, credentials, assertNotDevBackoffice } from './helpers/env';
import { denyOptionalCookies } from './helpers/cookies.helper';

// Um teste por papel; cada projecto `setup-<papel>` corre só o seu (grep no
// título). Grava o storageState APENAS depois de um login confirmado — nunca
// um ficheiro vazio que pusesse os testes a correr sem sessão sem ninguém dar
// por isso.
for (const role of ROLES.filter((r) => r.group !== null)) {
  setup(`iniciar sessão como ${role.key}`, async ({ page, context }) => {
    const creds = credentials(role.key);
    setup.skip(!BACKOFFICE_URL, 'E2E_BACKOFFICE_URL não definido');
    setup.skip(!creds, `Sem credenciais para ${role.label} (E2E_${role.env}_EMAIL / _PASSWORD)`);
    assertNotDevBackoffice();

    fs.mkdirSync(AUTH_DIR, { recursive: true });
    const file = authFile(role.key);
    if (fs.existsSync(file)) fs.rmSync(file);

    await denyOptionalCookies(context, [BACKOFFICE_URL]);

    // Até 3 tentativas: com vários setups em paralelo a staging (um só
    // contentor PHP) pode demorar a servir o formulário. Credenciais erradas
    // NÃO se repetem — falham logo, com a razão.
    const loginError = page.getByText('Utilizador ou password errados.');
    let lastError = '';
    for (let attempt = 1; attempt <= 3; attempt++) {
      try {
        await page.goto('/iniciar-sessao', { waitUntil: 'domcontentloaded' });
        await page.locator('#email').fill(creds!.email, { timeout: 30_000 });
        await page.locator('#password').fill(creds!.password);
        await page.locator('form button[type="submit"]').click();
        await Promise.race([
          page.waitForURL((url) => !url.pathname.startsWith('/iniciar-sessao'), { timeout: 60_000 }),
          loginError.waitFor({ state: 'visible', timeout: 60_000 }),
        ]);
        lastError = '';
        break;
      } catch (err) {
        lastError = (err as Error).message;
        await page.waitForTimeout(1_000 * attempt);
      }
    }
    expect(lastError, `login de ${role.label} falhou 3 vezes`).toBe('');
    await expect(loginError, `login recusado para ${role.label} (${creds!.email}): credenciais erradas?`).toHaveCount(0);
    await expect(page.locator('#email')).toHaveCount(0);

    // Prova positiva de sessão: /perfil só abre autenticado e mostra o email.
    const res = await page.goto('/perfil');
    expect(res?.status()).toBe(200);
    expect(new URL(page.url()).pathname).toBe('/perfil');
    await expect(page.locator(`input[value="${creds!.email}"]`).first()).toBeAttached();

    await context.storageState({ path: file });
  });
}
