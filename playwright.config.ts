import { defineConfig, devices } from '@playwright/test';
import dotenv from 'dotenv';
import path from 'node:path';
import type { E2EOptions } from './e2e/fixtures/test';

// Credenciais e URLs SÓ do ambiente: `.env.e2e` local (ignorado pelo git; ver
// `.env.e2e.example`) ou, na corrida nocturna, os segredos do repositório.
dotenv.config({ path: path.resolve(process.cwd(), '.env.e2e'), quiet: true });

// Lidos depois do dotenv (env.ts lê process.env quando é importado).
const { PUBLIC_URL, BACKOFFICE_URL, ROLES, rolesInGroup } = await import('./e2e/helpers/env');
type RoleKey = (typeof ROLES)[number]['key'];

const desktop = { ...devices['Desktop Chrome'], locale: 'pt-PT', timezoneId: 'Europe/Lisbon' };

// Um projecto de setup por papel: cada um inicia sessão e grava o seu
// storageState em e2e/.auth/<papel>.json. Isolados (como no TheCalendar,
// CAL-524): a falha de um papel só bloqueia os projectos que o usam; um papel
// sem credenciais é SALTADO, não falha.
const setupFor = (role: RoleKey) => ({
  name: `setup-${role}`,
  testMatch: /auth\.setup\.ts/,
  grep: new RegExp(`iniciar sessão como ${role}$`),
  use: { ...desktop, baseURL: BACKOFFICE_URL || undefined },
});

const group = (name: string, roles: RoleKey[]) => ({
  name: `${name}-tests`,
  dependencies: [...new Set([...roles, 'creditManager' as RoleKey])].map((r) => `setup-${r}`),
  testMatch: [`**/smoke/${name}.smoke.spec.ts`, `**/regression/${name}/**/*.spec.ts`],
  use: { ...desktop, baseURL: BACKOFFICE_URL || undefined },
});

export default defineConfig<E2EOptions>({
  testDir: './e2e',
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  // 1 nova tentativa em CI: absorve um arranque a frio da staging; mais do que
  // isso só esconde falhas reais.
  retries: process.env.CI ? 1 : 0,
  workers: process.env.CI ? 3 : 4,
  timeout: 120_000,
  expect: { timeout: 20_000 },
  reporter: [
    ['html', { open: 'never', outputFolder: 'playwright-report' }],
    ['junit', { outputFile: 'test-results/e2e-results.xml' }],
    ['list'],
  ],
  outputDir: 'test-results/e2e',
  use: {
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
    actionTimeout: 20_000,
    navigationTimeout: 60_000,
  },
  projects: [
    ...ROLES.filter((r) => r.group !== null).map((r) => setupFor(r.key)),

    // Site público (DEV por omissão): páginas, simuladores até aos resultados.
    // Sem sessão.
    {
      name: 'public-tests',
      testMatch: ['**/smoke/public.smoke.spec.ts', '**/regression/public/**/*.spec.ts'],
      use: { ...desktop, baseURL: PUBLIC_URL },
    },

    // Login / logout / recuperação de password / teclado — cada teste inicia
    // a sua própria sessão na staging.
    {
      name: 'auth-tests',
      testMatch: '**/regression/auth/**/*.spec.ts',
      use: { ...desktop, baseURL: BACKOFFICE_URL || undefined },
    },

    // Backoffice (staging sanitizada), por grupo de papéis. Todos dependem
    // também do setup-creditManager: é a conta que apaga (RGPD) as leads que
    // os testes criam.
    group('direcao', rolesInGroup('direcao')),
    group('escritorio', rolesInGroup('escritorio')),
    group('rede', rolesInGroup('rede')),
    group('academia', rolesInGroup('academia')),
    group('imobiliario', rolesInGroup('imobiliario')),

    // Telemóvel: 390×844, toque, Chromium (o CI só instala o Chromium).
    {
      name: 'mobile',
      dependencies: ['setup-consultant'],
      testMatch: '**/regression/mobile/**/*.spec.ts',
      use: {
        viewport: { width: 390, height: 844 },
        deviceScaleFactor: 3,
        isMobile: true,
        hasTouch: true,
        userAgent:
          'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1',
        locale: 'pt-PT',
        timezoneId: 'Europe/Lisbon',
        baseURL: PUBLIC_URL,
      },
    },
  ],
});
