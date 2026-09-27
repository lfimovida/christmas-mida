import fs from 'node:fs';
import path from 'node:path';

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
  | 'inactive';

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
  { key: 'operationsDirector', role: 'OperationsDirector', env: 'OPERATIONS_DIRECTOR', label: 'Diretor(a) de Operações', group: 'direcao' },
  { key: 'nationalCoordinator', role: 'NationalCoordinator', env: 'NATIONAL_COORDINATOR', label: 'Coordenador(a) Nacional', group: 'direcao' },
  { key: 'coordinator', role: 'Coordinator', env: 'COORDINATOR', label: 'Coordenador(a)', group: 'direcao' },
  { key: 'northCoordinator', role: 'NorthCoordinator', env: 'NORTH_COORDINATOR', label: 'Coordenador(a) Norte', group: 'direcao' },
  { key: 'southCoordinator', role: 'SouthCoordinator', env: 'SOUTH_COORDINATOR', label: 'Coordenador(a) Sul', group: 'direcao' },
  { key: 'marketingDirector', role: 'MarketingDirector', env: 'MARKETING_DIRECTOR', label: 'Diretor(a) de Marketing', group: 'direcao' },
  { key: 'financialDirector', role: 'FinancialDirector', env: 'FINANCIAL_DIRECTOR', label: 'Diretora Financeira', group: 'escritorio' },
  { key: 'adminCoordinator', role: 'AdministrativeCoordinator', env: 'ADMIN_COORDINATOR', label: 'Coordenadora Administrativa', group: 'escritorio' },
  // Também é quem apaga (RGPD) as leads que a suite cria: vê a empresa toda
  // e pode apagar (Lead::COMPANY_WIDE_ROLES + LeadController::LEAD_ADMIN_ROLES).
  // O SuperAdmin pode apagar mas não vê as leads da rede, por isso não serve.
  { key: 'creditManager', role: 'CreditManager', env: 'CREDIT_MANAGER', label: 'Gestor(a) de Crédito', group: 'escritorio' },
  { key: 'creditTeamManager', role: 'CreditTeamManager', env: 'CREDIT_TEAM_MANAGER', label: 'Gestor(a) de Equipa de Crédito', group: 'escritorio' },
  { key: 'teamDirector', role: 'TeamDirector', env: 'TEAM_DIRECTOR', label: 'Diretor de Equipa (DE)', group: 'rede' },
  { key: 'districtDirector', role: 'JuniorDistrictDirector', env: 'DISTRICT_DIRECTOR', label: 'Diretor Distrital Júnior (DDJ)', group: 'rede' },
  { key: 'consultant', role: 'Consultant', env: 'CONSULTANT', label: 'Consultor', group: 'rede' },
  { key: 'trainee', role: 'Trainee', env: 'TRAINEE', label: 'Formando(a)', group: 'rede' },
  { key: 'academyDirector', role: 'AcademyDirector', env: 'ACADEMY_DIRECTOR', label: 'Diretor(a) da Academia', group: 'academia' },
  { key: 'trainer', role: 'Trainer', env: 'TRAINER', label: 'Formador(a)', group: 'academia' },
  { key: 'realEstateAgent', role: 'RealEstateAgent', env: 'REAL_ESTATE_AGENT', label: 'Agente Imobiliário', group: 'imobiliario' },
  { key: 'realEstateManager', role: 'RealEstateManager', env: 'REAL_ESTATE_MANAGER', label: 'Gestor(a) Imobiliário', group: 'imobiliario' },
  { key: 'inactive', role: 'Inactive', env: 'INACTIVE', label: 'Conta inactiva', group: null },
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

export function credentials(key: RoleKey): { email: string; password: string } | null {
  const def = roleDef(key);
  const email = process.env[`E2E_${def.env}_EMAIL`]?.trim();
  const password = process.env[`E2E_${def.env}_PASSWORD`];
  return email && password ? { email, password } : null;
}

export function authFile(key: RoleKey): string {
  return path.join(AUTH_DIR, `${key}.json`);
}

export function hasAuthState(key: RoleKey): boolean {
  return fs.existsSync(authFile(key));
}

function trimSlash(url: string): string {
  return url.replace(/\/+$/, '');
}

/** Site público (páginas e simuladores). Por omissão, DEV. */
export const PUBLIC_URL = trimSlash(process.env.E2E_PUBLIC_URL || 'https://lf.outsmartis.dev');

/**
 * Backoffice (login, papéis). Sem valor por omissão: tem de ser uma staging
 * sanitizada — DEV é um dump de produção e não tem contas de teste.
 */
export const BACKOFFICE_URL = process.env.E2E_BACKOFFICE_URL ? trimSlash(process.env.E2E_BACKOFFICE_URL) : '';

/** Slug do microsite do consultor de teste (na staging do backoffice). */
export const MICROSITE_SLUG = process.env.E2E_MICROSITE_SLUG?.trim() || '';

export function publicUrl(p = '/'): string {
  return PUBLIC_URL + (p.startsWith('/') ? p : `/${p}`);
}

export function backofficeUrl(p = '/'): string {
  if (!BACKOFFICE_URL) throw new Error('E2E_BACKOFFICE_URL não definido');
  return BACKOFFICE_URL + (p.startsWith('/') ? p : `/${p}`);
}

/** Guarda-chuva: o DEV é um dump de produção — nunca iniciar sessão lá. */
export function assertNotDevBackoffice(): void {
  if (/\/\/lf\.outsmartis\.dev\b/.test(BACKOFFICE_URL)) {
    throw new Error(
      'E2E_BACKOFFICE_URL aponta para o DEV (dump de produção, sem contas de teste). Usa uma staging sanitizada.',
    );
  }
}
