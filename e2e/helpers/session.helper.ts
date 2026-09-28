import { Browser, Page } from '@playwright/test';
import { RoleKey, Side, authFile, baseFor } from './env';
import { gotoReady } from './wait.helper';
import { guardReadOnlyContext } from './read-guard';

/** Nome do utilizador com sessão, lido das props partilhadas do Inertia (`auth.user.name`). */
export async function sessionUserName(page: Page): Promise<string> {
  const name = await page.evaluate(() => {
    const state = window.history.state as { page?: { props?: { auth?: { user?: { name?: string } } } } } | null;
    const fromHistory = state?.page?.props?.auth?.user?.name;
    if (fromHistory) return fromHistory;
    const raw = document.getElementById('app')?.getAttribute('data-page');
    return raw ? (JSON.parse(raw).props?.auth?.user?.name ?? null) : null;
  });
  if (!name) throw new Error('Sem auth.user.name nas props do Inertia');
  return name;
}

/** Nome de apresentação da conta de teste de um papel (abre um contexto próprio). */
export async function displayNameOf(browser: Browser, role: RoleKey, side: Side = 'read'): Promise<string> {
  const ctx = await browser.newContext({ storageState: authFile(role, side), baseURL: baseFor(side) });
  // Sessão no lado só-leitura (DEV): a mesma guarda da fixture.
  const blocked: string[] = [];
  if (side === 'read') await guardReadOnlyContext(ctx, baseFor('read'), blocked);
  try {
    const page = await ctx.newPage();
    await gotoReady(page, '/perfil');
    const name = await sessionUserName(page);
    if (blocked.length > 0) throw new Error(`Escrita bloqueada no lado só-leitura: ${blocked.join(', ')}`);
    return name;
  } finally {
    await ctx.close();
  }
}

/** Escapa um texto para usar dentro de uma RegExp (nomes de pessoas). */
export function escapeRegExp(text: string): string {
  return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

/**
 * Contexto de um VISITANTE (sem sessão). Atenção: dentro de um teste,
 * `browser.newContext()` herda as opções do `use` — incluindo o
 * `storageState` do papel. Sem o `storageState` vazio explícito o
 * «visitante» seria o utilizador com sessão (e recebia os flashes dele).
 */
export async function anonymousContext(browser: Browser, baseURL: string) {
  return browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
}
