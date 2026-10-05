import { BrowserContext } from '@playwright/test';

/**
 * Grava a escolha «rejeitar não essenciais» no cookie do aviso de cookies
 * (resources/js/lib/cookieConsent.js, CONSENT_VERSION = 1). Efeitos:
 *   - o aviso não tapa metade do ecrã em cada teste;
 *   - Google Ads / Meta Pixel NUNCA carregam — a suite não pode gerar
 *     conversões falsas no DEV.
 */
export async function denyOptionalCookies(context: BrowserContext, baseUrls: string[]): Promise<void> {
  const value = encodeURIComponent(
    JSON.stringify({
      version: 1,
      analytics: false,
      functionality: false,
      marketing: false,
      decidedAt: new Date().toISOString(),
    }),
  );
  const cookies = baseUrls
    .filter(Boolean)
    .map((url) => ({ name: 'lf_cookie_consent', value, url, sameSite: 'Lax' as const }));
  if (cookies.length > 0) await context.addCookies(cookies);
}
