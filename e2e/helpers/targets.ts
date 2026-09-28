/**
 * Guardas dos alvos da suite — funções puras (sem process.env), testadas em
 * e2e/unit/targets.test.ts. Tudo se decide pelo `hostname` que o browser vai
 * usar (`new URL(x).hostname`: tira credenciais, descodifica %2e, normaliza
 * pontos IDN como «。»), nunca pelo texto cru.
 *
 *   - produção: recusada em qualquer URL (lfimovida.pt, portugalatrabalhar.pt
 *     e subdomínios; IP público e IP tailnet da máquina de produção);
 *   - escrita: SÓ `lf-staging-<nome>.outsmartis.dev` (lista branca);
 *   - só-leitura: SÓ o DEV ou uma staging (lista branca — é para lá que o
 *     setup envia as passwords; revisão C, L2);
 *   - público: qualquer host que não seja produção.
 */

const PROD_DOMAINS = ['lfimovida.pt', 'portugalatrabalhar.pt'];
const PROD_IPS = ['5.75.188.23', '100.107.20.86'];
const WRITE_HOST = /^lf-staging-[a-z0-9-]+\.outsmartis\.dev$/;
export const DEV_HOST = 'lf.outsmartis.dev';

/** Hostname normalizado, ou null se o URL não for válido. */
export function hostOf(url: string): string | null {
  try {
    return new URL(url).hostname.toLowerCase().replace(/\.$/, '');
  } catch {
    return null;
  }
}

/** Origem normalizada (esquema + host + porta), ou '' se vazio/inválido. */
export function normalizeOrigin(url: string | undefined): string {
  if (!url || !url.trim()) return '';
  try {
    return new URL(url.trim()).origin;
  } catch {
    return '';
  }
}

export function isProductionHost(host: string): boolean {
  return PROD_DOMAINS.some((d) => host === d || host.endsWith(`.${d}`)) || PROD_IPS.includes(host);
}

export interface Targets {
  publicUrl: string;
  backofficeUrl: string;
  writeUrl: string;
}

/** Lista de razões de recusa (vazia = alvos seguros). URLs vazios não são verificados. */
export function checkTargets(t: Targets): string[] {
  const errors: string[] = [];
  const entries: [string, string][] = [
    ['E2E_PUBLIC_URL', t.publicUrl],
    ['E2E_BACKOFFICE_URL', t.backofficeUrl],
    ['E2E_WRITE_URL', t.writeUrl],
  ];
  for (const [name, url] of entries) {
    if (!url) continue;
    const host = hostOf(url);
    if (host === null) {
      errors.push(`${name} não é um URL válido (${url})`);
      continue;
    }
    if (isProductionHost(host)) errors.push(`${name} aponta para produção (${host})`);
  }
  if (t.backofficeUrl) {
    const host = hostOf(t.backofficeUrl);
    if (host !== null && host !== DEV_HOST && !WRITE_HOST.test(host)) {
      errors.push(`E2E_BACKOFFICE_URL tem de ser o DEV ou uma staging lf-staging-*.outsmartis.dev (é ${host})`);
    }
  }
  if (t.writeUrl) {
    const host = hostOf(t.writeUrl);
    if (host !== null && !WRITE_HOST.test(host)) {
      errors.push(`E2E_WRITE_URL tem de ser uma staging lf-staging-*.outsmartis.dev (é ${host})`);
    }
  }
  return errors;
}
