import { defineConfig, devices } from '@playwright/test';
import dotenv from 'dotenv';
import path from 'node:path';
import type { E2EOptions } from './e2e/fixtures/test';

// Credenciais e URLs SÓ do ambiente: `.env.e2e` local (ignorado pelo git; ver
// `.env.e2e.example`) ou, na corrida nocturna, os segredos do repositório.
dotenv.config({ path: path.resolve(process.cwd(), '.env.e2e'), quiet: true });

// Lidos depois do dotenv (env.ts lê process.env quando é importado).
const { PUBLIC_URL, BACKOFFICE_URL, WRITE_URL, ROLES, rolesInGroup } = await import('./e2e/helpers/env');
type RoleKey = (typeof ROLES)[number]['key'];

const desktop = { ...devices['Desktop Chrome'], locale: 'pt-PT', timezoneId: 'Europe/Lisbon' };
const SESSION_ROLES = ROLES.filter((r) => r.group !== null).map((r) => r.key as RoleKey);

// Dois lados (decisão do André, 28/09):
//   - só-leitura → E2E_BACKOFFICE_URL (DEV, contas e2e+): páginas de cada
//     papel, matriz de acesso, guardas. A fixture BLOQUEIA qualquer pedido
//     que não seja GET e falha o teste.
//   - escrita → E2E_WRITE_URL (staging sanitizada): tudo em
//     e2e/regression/write/ (leads, processos, uploads, etapas, contactos,
//     login/logout/recuperação).
//
// Um projecto de setup por papel e por lado: cada um inicia sessão e grava o
// seu storageState em e2e/.auth/[write-]<papel>.json. Isolados (como no
// TheCalendar, CAL-524): a falha de um papel só bloqueia os projectos que o
// usam; um papel sem credenciais é SALTADO, não falha.
const setupFor = (role: RoleKey) => ({
  name: `setup-${role}`,
  testMatch: /auth\.setup\.ts/,
  grep: new RegExp(`iniciar sessão como ${role}$`),
  use: { ...desktop },
});
const setupWriteFor = (role: RoleKey) => ({
  name: `setup-write-${role}`,
  testMatch: /auth\.setup\.ts/,
  grep: new RegExp(`iniciar sessão \\(escrita\\) como ${role}$`),
  use: { ...desktop },
});

const group = (name: string, roles: RoleKey[], extra: RoleKey[] = []) => ({
  name: `${name}-tests`,
  dependencies: [...new Set([...roles, ...extra])].map((r) => `setup-${r}`),
  testMatch: [`**/smoke/${name}.smoke.spec.ts`, `**/regression/${name}/**/*.spec.ts`],
  use: { ...desktop, baseURL: BACKOFFICE_URL || undefined, side: 'read' as const },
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
  // Vestígios (trace/vídeo/screenshot) DESLIGADOS por omissão: um trace grava
  // em claro o que se escreve (passwords do login) e o DOM/rede da página
  // (dados reais no DEV). Só o projecto `write-tests` (staging sanitizada) os
  // liga — e mesmo aí o login.spec desliga-os (revisão A do #425, H1).
  use: {
    trace: 'off',
    screenshot: 'off',
    video: 'off',
    actionTimeout: 20_000,
    navigationTimeout: 60_000,
  },
  projects: [
    ...SESSION_ROLES.map(setupFor),
    ...SESSION_ROLES.map(setupWriteFor),

    // Site público (DEV por omissão): páginas, simuladores até aos resultados.
    // Sem sessão.
    {
      name: 'public-tests',
      testMatch: ['**/smoke/public.smoke.spec.ts', '**/regression/public/**/*.spec.ts'],
      use: { ...desktop, baseURL: PUBLIC_URL },
    },

    // Backoffice só-leitura, por grupo de papéis. `escritorio` e `rede` lêem
    // também o nome do Consultor (a conta-alvo das pesquisas).
    group('direcao', rolesInGroup('direcao')),
    group('escritorio', rolesInGroup('escritorio'), ['consultant']),
    group('rede', rolesInGroup('rede')),
    group('academia', rolesInGroup('academia')),
    group('imobiliario', rolesInGroup('imobiliario')),

    // Tudo o que grava: staging de escrita, contas E2E_WRITE_*.
    {
      name: 'write-tests',
      dependencies: SESSION_ROLES.map((r) => `setup-write-${r}`),
      testMatch: '**/regression/write/**/*.spec.ts',
      use: {
        ...desktop,
        baseURL: WRITE_URL || undefined,
        side: 'write' as const,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        video: 'retain-on-failure',
      },
    },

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
