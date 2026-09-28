import fs from 'node:fs';
import path from 'node:path';
import { checkTargets, normalizeOrigin } from './targets';

/**
 * Configuração da suite vinda SÓ do ambiente (ficheiro `.env.e2e`, ignorado
 * pelo git, carregado em playwright.config.ts; em CI vem dos segredos do
 * repositório). Nada de URLs de staging nem credenciais no código.
 */

export type RoleKey =
  | 'ceo'
  | 'superAdmin'
  | 'operationsDirector'
  | 'nationalCoordinator'
  | 'coordinator'
  | 'northCoordinator'
  | 'southCoordinator'
  | 'marketingDirector'
  | 'financialDirector'
  | 'adminCoordinator'
  | 'creditManager'
  | 'creditTeamManager'
  | 'teamDirector'
  | 'districtDirector'
  | 'consultant'
  | 'trainee'
  | 'academyDirector'
  | 'trainer'
  | 'realEstateAgent'
  | 'realEstateManager'
  | 'inactive'
  | 'deactivationTarget';

export interface RoleDef {
  key: RoleKey;
  /** Nome do papel na app (tabela `roles`). */
  role: string;
  /** Sufixo das variáveis: E2E_<ENV>_EMAIL / E2E_<ENV>_PASSWORD. */
  env: string;
  /** Nome do cargo como a app o mostra (pt-PT), só para mensagens. */
  label: string;
  /** Grupo = projecto Playwright (`<grupo>-tests`). `null`: sem sessão guardada. */
  group: 'direcao' | 'escritorio' | 'rede' | 'academia' | 'imobiliario' | null;
}

/**
 * Os 21 papéis da tabela `roles`. Um papel sem credenciais no ambiente é
 * saltado (não falha). `inactive` não inicia sessão: é o teste de que a conta
 * inactiva é recusada (regression/auth).
 */
export const ROLES: readonly RoleDef[] = [
  { key: 'ceo', role: 'CEO', env: 'CEO', label: 'CEO', group: 'direcao' },
  { key: 'superAdmin', role: 'SuperAdmin', env: 'SUPERADMIN', label: 'SuperAdmin', group: 'direcao' },
  {
    key: 'operationsDirector',
    role: 'OperationsDirector',
    env: 'OPERATIONS_DIRECTOR',
    label: 'Diretor(a) de Operações',
    group: 'direcao',
  },
  {
    key: 'nationalCoordinator',
    role: 'NationalCoordinator',
    env: 'NATIONAL_COORDINATOR',
    label: 'Coordenador(a) Nacional',
    group: 'direcao',
  },
  { key: 'coordinator', role: 'Coordinator', env: 'COORDINATOR', label: 'Coordenador(a)', group: 'direcao' },
  {
    key: 'northCoordinator',
    role: 'NorthCoordinator',
    env: 'NORTH_COORDINATOR',
    label: 'Coordenador(a) Norte',
    group: 'direcao',
  },
  {
    key: 'southCoordinator',
    role: 'SouthCoordinator',
    env: 'SOUTH_COORDINATOR',
    label: 'Coordenador(a) Sul',
    group: 'direcao',
  },
  {
    key: 'marketingDirector',
    role: 'MarketingDirector',
    env: 'MARKETING_DIRECTOR',
    label: 'Diretor(a) de Marketing',
    group: 'direcao',
  },
  {
    key: 'financialDirector',
    role: 'FinancialDirector',
    env: 'FINANCIAL_DIRECTOR',
    label: 'Diretora Financeira',
    group: 'escritorio',
  },
  {
    key: 'adminCoordinator',
    role: 'AdministrativeCoordinator',
    env: 'ADMIN_COORDINATOR',
    label: 'Coordenadora Administrativa',
    group: 'escritorio',
  },
  // Também é quem apaga (RGPD) as leads que a suite cria: vê a empresa toda
  // e pode apagar (Lead::COMPANY_WIDE_ROLES + LeadController::LEAD_ADMIN_ROLES).
  // O SuperAdmin pode apagar mas não vê as leads da rede, por isso não serve.
  {
    key: 'creditManager',
    role: 'CreditManager',
    env: 'CREDIT_MANAGER',
    label: 'Gestor(a) de Crédito',
    group: 'escritorio',
  },
  {
    key: 'creditTeamManager',
    role: 'CreditTeamManager',
    env: 'CREDIT_TEAM_MANAGER',
    label: 'Gestor(a) de Equipa de Crédito',
    group: 'escritorio',
  },
  { key: 'teamDirector', role: 'TeamDirector', env: 'TEAM_DIRECTOR', label: 'Diretor de Equipa (DE)', group: 'rede' },
  {
    key: 'districtDirector',
    role: 'JuniorDistrictDirector',
    env: 'DISTRICT_DIRECTOR',
    label: 'Diretor Distrital Júnior (DDJ)',
    group: 'rede',
  },
  { key: 'consultant', role: 'Consultant', env: 'CONSULTANT', label: 'Consultor', group: 'rede' },
  { key: 'trainee', role: 'Trainee', env: 'TRAINEE', label: 'Formando(a)', group: 'rede' },
  {
    key: 'academyDirector',
    role: 'AcademyDirector',
    env: 'ACADEMY_DIRECTOR',
    label: 'Diretor(a) da Academia',
    group: 'academia',
  },
  { key: 'trainer', role: 'Trainer', env: 'TRAINER', label: 'Formador(a)', group: 'academia' },
  {
    key: 'realEstateAgent',
    role: 'RealEstateAgent',
    env: 'REAL_ESTATE_AGENT',
    label: 'Agente Imobiliário',
    group: 'imobiliario',
  },
  {
    key: 'realEstateManager',
    role: 'RealEstateManager',
    env: 'REAL_ESTATE_MANAGER',
    label: 'Gestor(a) Imobiliário',
    group: 'imobiliario',
  },
  { key: 'inactive', role: 'Inactive', env: 'INACTIVE', label: 'Conta inactiva', group: null },
  // Não é um papel: um Consultor (e2e+desactivar@, criado por e2e/seed) que o
  // teste write/auth/deactivation.spec.ts arquiva a meio da sessão e repõe.
  {
    key: 'deactivationTarget',
    role: 'Consultant',
    env: 'DEACTIVATION_TARGET',
    label: 'Conta a arquivar (teste)',
    group: null,
  },
] as const;

export function rolesInGroup(group: NonNullable<RoleDef['group']>): RoleKey[] {
  return ROLES.filter((r) => r.group === group).map((r) => r.key);
}

export const AUTH_DIR = path.resolve(process.cwd(), 'e2e/.auth');

export function roleDef(key: RoleKey): RoleDef {
  const def = ROLES.find((r) => r.key === key);
  if (!def) throw new Error(`Papel desconhecido: ${key}`);
  return def;
}

/**
 * Dois lados, dois conjuntos de contas (decisão do André, 28/09):
 *   - `read`  → E2E_BACKOFFICE_URL (DEV): só leitura — páginas de cada papel,
 *     matriz de acesso, guardas. Contas E2E_<PAPEL>_EMAIL/_PASSWORD
 *     (utilizadores e2e+<papel>@invalid.example do DEV).
 *   - `write` → E2E_WRITE_URL (staging sanitizada): tudo o que grava (leads,
 *     processos, uploads, mudanças de etapa, pedidos de contacto, logout,
 *     recuperação de password). Contas E2E_WRITE_<PAPEL>_EMAIL/_PASSWORD.
 */
export type Side = 'read' | 'write';

/**
 * Papéis OBRIGATÓRIOS (revisão B do #425, F3): `E2E_REQUIRED_ROLES` = `all`
 * ou chaves separadas por vírgulas. Um papel obrigatório sem credenciais faz
 * FALHAR o teste/setup que as pede, em vez de o saltar — sem isto, uma corrida
 * nocturna sem segredos ficava verde sem testar o backoffice. Com a lista
 * definida, as URLs do backoffice e o slug do microsite também são exigidos.
 */
export function requiredRoles(): Set<string> {
  const raw = (process.env.E2E_REQUIRED_ROLES ?? '').trim();
  if (!raw) return new Set();
  if (raw === 'all') return new Set(ROLES.map((r) => r.key));
  const keys = raw
    .split(',')
    .map((x) => x.trim())
    .filter(Boolean);
  // Chave desconhecida (ex.: o nome do papel, «Consultant», em vez da chave
  // «consultant») não pode passar em silêncio a exigir nada (revisão C, L5).
  const unknown = keys.filter((k) => !ROLES.some((r) => r.key === k));
  if (unknown.length > 0) {
    throw new Error(
      `E2E_REQUIRED_ROLES com chaves desconhecidas: ${unknown.join(', ')} (ver ROLES em e2e/helpers/env.ts)`,
    );
  }
  return new Set(keys);
}

/**
 * PIN de identidade do teste de arquivo (write/auth/deactivation.spec.ts): a
 * conta que ele arquiva TEM de ser esta — criada pelo seed, sem mais nada
 * associado. Não é credencial (a password vem do ambiente). Revisão C, M3.
 */
export const DEACTIVATION_TARGET_EMAIL = 'e2e+desactivar@invalid.example';

export function credentials(key: RoleKey, side: Side = 'read'): { email: string; password: string } | null {
  const def = roleDef(key);
  const prefix = side === 'write' ? 'E2E_WRITE_' : 'E2E_';
  const email = process.env[`${prefix}${def.env}_EMAIL`]?.trim();
  const password = process.env[`${prefix}${def.env}_PASSWORD`];
  if (email && password) return { email, password };
  if (requiredRoles().has(key)) {
    throw new Error(`E2E_REQUIRED_ROLES: o papel «${key}» é obrigatório e falta ${prefix}${def.env}_EMAIL/_PASSWORD`);
  }
  return null;
}

export function authFile(key: RoleKey, side: Side = 'read'): string {
  return path.join(AUTH_DIR, `${side === 'write' ? 'write-' : ''}${key}.json`);
}

export function hasAuthState(key: RoleKey, side: Side = 'read'): boolean {
  return fs.existsSync(authFile(key, side));
}

/** Site público (páginas e simuladores). Por omissão, DEV. */
export const PUBLIC_URL = normalizeOrigin(process.env.E2E_PUBLIC_URL || 'https://lf.outsmartis.dev');

/** Backoffice, lado só-leitura (DEV, com as contas e2e+). */
export const BACKOFFICE_URL = normalizeOrigin(process.env.E2E_BACKOFFICE_URL);

/** Backoffice, lado que grava: SEMPRE uma staging sanitizada. */
export const WRITE_URL = normalizeOrigin(process.env.E2E_WRITE_URL);

export function baseFor(side: Side): string {
  return side === 'write' ? WRITE_URL : BACKOFFICE_URL;
}

/** Slug do microsite do consultor de teste (na staging de escrita). */
export const MICROSITE_SLUG = process.env.E2E_MICROSITE_SLUG?.trim() || '';

export function publicUrl(p = '/'): string {
  return PUBLIC_URL + (p.startsWith('/') ? p : `/${p}`);
}

export function backofficeUrl(p = '/'): string {
  if (!BACKOFFICE_URL) throw new Error('E2E_BACKOFFICE_URL não definido');
  return BACKOFFICE_URL + (p.startsWith('/') ? p : `/${p}`);
}

/**
 * Guardas dos alvos (ver helpers/targets.ts): produção nunca; o lado que grava
 * só numa staging lf-staging-*.outsmartis.dev. O lado só-leitura pode ser o
 * DEV — e aí a fixture bloqueia qualquer pedido que não seja GET.
 */
export function assertSafeTargets(): void {
  const errors = checkTargets({ publicUrl: PUBLIC_URL, backofficeUrl: BACKOFFICE_URL, writeUrl: WRITE_URL });
  // Também valida as chaves de E2E_REQUIRED_ROLES logo à partida.
  if (requiredRoles().size > 0) {
    if (!BACKOFFICE_URL) errors.push('E2E_REQUIRED_ROLES definido mas falta E2E_BACKOFFICE_URL');
    if (!WRITE_URL) errors.push('E2E_REQUIRED_ROLES definido mas falta E2E_WRITE_URL');
    if (!MICROSITE_SLUG) errors.push('E2E_REQUIRED_ROLES definido mas falta E2E_MICROSITE_SLUG');
  }
  if (errors.length > 0) throw new Error(`Alvos recusados: ${errors.join('; ')}`);
}
