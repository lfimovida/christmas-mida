/**
 * Dados de teste: TUDO o que a suite cria leva o prefixo «E2E », um carimbo
 * de tempo e um sufixo aleatório — reconhecível numa lista e único entre
 * corridas paralelas. Emails sempre em `@invalid.example` (RFC 2606: nunca
 * entrega), telefone fixo de teste.
 *
 * Limpeza: `TestData.onCleanup` regista acções (de preferência pela UI) que
 * correm no fim, pela ordem inversa. Onde a UI não deixa apagar (ex.: o
 * Consultor não apaga leads), os dados ficam na staging — identificáveis pelo
 * prefixo — e o README diz como os varrer.
 */

export const E2E_PREFIX = 'E2E';
/** Telefone fixo de teste, para formulários que não criam leads. */
export const E2E_PHONE = '910000000';
export const E2E_EMAIL_DOMAIN = 'invalid.example';

function stamp(d = new Date()): string {
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}${p(d.getMonth() + 1)}${p(d.getDate())}-${p(d.getHours())}${p(d.getMinutes())}${p(d.getSeconds())}`;
}

function rand(): string {
  return Math.random().toString(36).slice(2, 6);
}

/** «E2E <etiqueta> 20260927-213000-ab12» */
export function e2eName(label: string): string {
  return `${E2E_PREFIX} ${label} ${stamp()}-${rand()}`;
}

/** e2e.<etiqueta>.20260927-213000-ab12@invalid.example */
export function e2eEmail(label: string): string {
  const safe = label
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-|-$/g, '');
  return `e2e.${safe}.${stamp()}-${rand()}@${E2E_EMAIL_DOMAIN}`;
}

/**
 * Telefone de teste ÚNICO (9100xxxxx). Obrigatório quando o formulário cria
 * uma lead: o LeadCaptureService junta leads do mesmo dono pelo telefone, e
 * com um número fixo duas corridas (ou dois testes em paralelo) caíam na mesma
 * lead — e a limpeza de um apagava a do outro.
 */
export function e2ePhone(): string {
  return `9100${String(Math.floor(Math.random() * 100000)).padStart(5, '0')}`;
}

/** Data ISO (YYYY-MM-DD) de alguém com `years` anos feitos hoje, menos uns dias. */
export function birthDateForAge(years: number): string {
  const d = new Date();
  d.setFullYear(d.getFullYear() - years);
  d.setDate(d.getDate() - 10);
  return d.toISOString().slice(0, 10);
}

/** Data ISO daqui a `days` dias. */
export function isoInDays(days: number): string {
  const d = new Date();
  d.setDate(d.getDate() + days);
  return d.toISOString().slice(0, 10);
}

type Cleanup = { label: string; fn: () => Promise<void> };

export class TestData {
  private cleanups: Cleanup[] = [];

  name(label: string): string {
    return e2eName(label);
  }

  email(label: string): string {
    return e2eEmail(label);
  }

  onCleanup(label: string, fn: () => Promise<void>): void {
    this.cleanups.push({ label, fn });
  }

  /** Corre as limpezas (inversa). Não esconde falhas: devolve-as para o teste as afirmar. */
  async cleanup(): Promise<string[]> {
    const failures: string[] = [];
    for (const c of this.cleanups.reverse()) {
      try {
        await c.fn();
      } catch (err) {
        failures.push(`${c.label}: ${(err as Error).message}`);
      }
    }
    this.cleanups = [];
    return failures;
  }
}
