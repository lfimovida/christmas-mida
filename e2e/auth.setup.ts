import fs from 'node:fs';
import { test as setup, expect } from '@playwright/test';
import { AUTH_DIR, ROLES, Side, authFile, baseFor, credentials, assertSafeTargets } from './helpers/env';
import { denyOptionalCookies } from './helpers/cookies.helper';
import { WRONG_CREDENTIALS } from './fixtures/pages/login.page';

// Um teste por papel; cada projecto `setup-<papel>` corre só o seu (grep no
// título). Grava o storageState APENAS depois de um login confirmado — nunca
// um ficheiro vazio que pusesse os testes a correr sem sessão sem ninguém dar
// por isso.
//
// Dois lados: `setup-<papel>` inicia sessão no backoffice só-leitura
// (E2E_BACKOFFICE_URL, contas E2E_<PAPEL>_*) e `setup-write-<papel>` na
// staging de escrita (E2E_WRITE_URL, contas E2E_WRITE_<PAPEL>_*). Iniciar
// sessão é um POST, mas é o único que o lado só-leitura faz — e é aqui, fora
// da guarda da fixture.
const SIDES: Side[] = ['read', 'write'];

for (const side of SIDES)
  for (const role of ROLES.filter((r) => r.group !== null)) {
    const title = side === 'write' ? `iniciar sessão (escrita) como ${role.key}` : `iniciar sessão como ${role.key}`;
    setup(title, async ({ page, context }) => {
      const creds = credentials(role.key, side);
      const url = baseFor(side);
      const prefix = side === 'write' ? 'E2E_WRITE_' : 'E2E_';
      setup.skip(!url, side === 'write' ? 'E2E_WRITE_URL não definido' : 'E2E_BACKOFFICE_URL não definido');
      setup.skip(!creds, `Sem credenciais para ${role.label} (${prefix}${role.env}_EMAIL / _PASSWORD)`);
      assertSafeTargets();

      fs.mkdirSync(AUTH_DIR, { recursive: true });
      const file = authFile(role.key, side);
      if (fs.existsSync(file)) fs.rmSync(file);

      await denyOptionalCookies(context, [url]);

      // Até 3 tentativas: com vários setups em paralelo a staging (um só
      // contentor PHP) pode demorar a servir o formulário. Credenciais erradas
      // NÃO se repetem — falham logo, com a razão.
      const loginError = page.getByText(WRONG_CREDENTIALS);
      let lastError = '';
      for (let attempt = 1; attempt <= 3; attempt++) {
        try {
          await page.goto(`${url}/iniciar-sessao`, { waitUntil: 'domcontentloaded' });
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
      await expect(loginError, `login recusado para ${role.label} (${creds!.email}): credenciais erradas?`).toHaveCount(
        0,
      );
      await expect(page.locator('#email')).toHaveCount(0);

      // Prova positiva de sessão: /perfil só abre autenticado e mostra o email.
      const res = await page.goto(`${url}/perfil`);
      expect(res?.status()).toBe(200);
      expect(new URL(page.url()).pathname).toBe('/perfil');
      await expect(page.locator(`input[value="${creds!.email}"]`).first()).toBeAttached();

      await context.storageState({ path: file });
    });
  }
