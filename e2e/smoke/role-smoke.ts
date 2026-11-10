import { test, expect } from '../fixtures/test';
import { RoleDef, ROLES, roleDef, RoleKey } from '../helpers/env';
import { expectPageLoads, expectRefused, homepageTargets } from '../helpers/smoke.helper';
import { dismissHomepagePopups } from '../helpers/homepage.helper';
import { gotoReady } from '../helpers/wait.helper';
import {
  ACCESS,
  HOMEPAGE_EXTRA,
  IGNORED_HOME_LINKS,
  KNOWN_WRONG_HOME_LINKS,
  REFUSAL_SHAPE,
  SETTINGS_OPEN,
  SETTINGS_PAGES,
} from './access';

/**
 * Gera o smoke de um grupo de papéis (um ficheiro `<grupo>.smoke.spec.ts`
 * por projecto). Por papel:
 *   1. cada caminho `allowed` abre sem erros (smoke);
 *   2. cada caminho `refused` é recusado (guarda de papel);
 *   3. coerência: todos os links da página inicial estão na matriz — um
 *      cartão novo obriga a actualizar access.ts e COVERAGE.md.
 */
// LF-100700 — o que entra no smoke pré-deploy (`npm run e2e:predeploy`): a
// página inicial e a coerência dos cartões destes papéis, e duas páginas do
// Consultor (simulador interno e extracto de comissões).
const PREDEPLOY_HOME_ROLES: RoleKey[] = [
  'ceo',
  'consultant',
  'creditManager',
  'financialDirector',
  'adminCoordinator',
  'teamDirector',
  'trainee',
  'academyDirector',
  'realEstateAgent',
];
const PREDEPLOY_PAGES: Partial<Record<RoleKey, string[]>> = { consultant: ['/simular', '/comissoes'] };
const predeploy = (yes: boolean) => (yes ? { tag: '@predeploy' } : {});

export function roleSmoke(group: NonNullable<RoleDef['group']>): void {
  const roles: RoleKey[] = ROLES.filter((r) => r.group === group).map((r) => r.key);

  for (const role of roles) {
    const base = ACCESS[role];
    const access = { ...base, allowed: [...new Set([...base.allowed, ...(HOMEPAGE_EXTRA[role] ?? [])])] };
    const knownWrong = KNOWN_WRONG_HOME_LINKS[role] ?? [];
    test.describe(`${roleDef(role).label}${access.measured ? '' : ' (matriz não medida)'}`, () => {
      test.use({ role });

      for (const path of access.allowed) {
        const tagged =
          (path === '/pagina-inicial' && PREDEPLOY_HOME_ROLES.includes(role)) ||
          (PREDEPLOY_PAGES[role] ?? []).includes(path);
        test(`abre ${path}`, predeploy(tagged), async ({ page, pageErrors }) => {
          await expectPageLoads(page, pageErrors, path);
        });
      }

      for (const [from, to] of Object.entries(access.redirects ?? {})) {
        test(`${from} leva a ${to}`, async ({ page, pageErrors }) => {
          await expectPageLoads(page, pageErrors, from, to);
        });
      }

      for (const path of access.refused) {
        test(`recusa ${path}`, async ({ page }) => {
          await expectRefused(page, path, REFUSAL_SHAPE[path]);
        });
      }

      if (role !== 'inactive') {
        for (const path of SETTINGS_PAGES) {
          const opens = SETTINGS_OPEN[role].includes(path);
          test(`definições: ${opens ? 'abre' : 'recusa'} ${path}`, async ({ page, pageErrors }) => {
            if (opens) {
              await expectPageLoads(page, pageErrors, path);
            } else {
              await expectRefused(page, path, REFUSAL_SHAPE[path]);
            }
          });
        }
      }

      const homeTag = predeploy(PREDEPLOY_HOME_ROLES.includes(role));
      test('todos os cartões e links da página inicial estão na matriz', homeTag, async ({ page }) => {
        await gotoReady(page, '/pagina-inicial');
        await dismissHomepagePopups(page);
        // Secções abertas uma a uma; cartões-link e cartões-div (visita
        // capturada e cancelada) — ver homepageTargets.
        const links = await homepageTargets(page);
        // Âncora: além da barra de topo (início, manual, notificações), a
        // página ofereceu pelo menos um cartão.
        expect(
          links.filter((l) => !['/pagina-inicial', '/manual', '/notificacoes'].includes(l)).length,
        ).toBeGreaterThan(0);
        const outside = links.filter(
          (l) =>
            !access.allowed.includes(l) &&
            !(l in (access.redirects ?? {})) &&
            !knownWrong.some((k) => k.path === l) &&
            !IGNORED_HOME_LINKS.some((i) => i.pattern.test(l)),
        );
        expect(outside, 'link da página inicial fora da matriz (acrescenta a access.ts)').toEqual([]);
      });

      // Defeito conhecido (e2e/KNOWN-BUGS.md): a página inicial oferece hoje
      // este link e não devia. Teste normal que afirma o defeito (não test.fail:
      // esse aceitaria QUALQUER erro como a falha esperada — revisão do #969).
      // Fica vermelho quando o defeito for corrigido: apaga a entrada.
      for (const { path, id } of knownWrong) {
        test(`${id} — defeito conhecido: a página inicial ainda oferece ${path}`, async ({ page }) => {
          await gotoReady(page, '/pagina-inicial');
          await dismissHomepagePopups(page);
          const links = await homepageTargets(page);
          expect(links, `${id} corrigido? apaga a entrada de KNOWN_WRONG_HOME_LINKS e de e2e/KNOWN-BUGS.md`).toContain(path);
        });
      }
    });
  }
}
