import { test, expect } from '../fixtures/test';
import { RoleDef, ROLES, roleDef, RoleKey } from '../helpers/env';
import { expectPageLoads, expectRefused, internalLinks } from '../helpers/smoke.helper';
import { gotoReady } from '../helpers/wait.helper';
import { ACCESS, IGNORED_HOME_LINKS, SETTINGS_OPEN, SETTINGS_PAGES } from './access';

/**
 * Gera o smoke de um grupo de papéis (um ficheiro `<grupo>.smoke.spec.ts`
 * por projecto). Por papel:
 *   1. cada caminho `allowed` abre sem erros (smoke);
 *   2. cada caminho `refused` é recusado (guarda de papel);
 *   3. coerência: todos os links da página inicial estão na matriz — um
 *      cartão novo obriga a actualizar access.ts e COVERAGE.md.
 */
export function roleSmoke(group: NonNullable<RoleDef['group']>): void {
  const roles: RoleKey[] = ROLES.filter((r) => r.group === group).map((r) => r.key);

  for (const role of roles) {
    const access = ACCESS[role];
    test.describe(`${roleDef(role).label}${access.measured ? '' : ' (matriz não medida)'}`, () => {
      test.use({ role });

      for (const path of access.allowed) {
        test(`abre ${path}`, async ({ page, pageErrors }) => {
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
          await expectRefused(page, path);
        });
      }

      if (role !== 'inactive') {
        for (const path of SETTINGS_PAGES) {
          const opens = SETTINGS_OPEN[role].includes(path);
          test(`definições: ${opens ? 'abre' : 'recusa'} ${path}`, async ({ page, pageErrors }) => {
            if (opens) {
              await expectPageLoads(page, pageErrors, path);
            } else {
              await expectRefused(page, path);
            }
          });
        }
      }

      test('todos os links da página inicial estão na matriz', async ({ page }) => {
        await gotoReady(page, '/pagina-inicial');
        // Âncora: a página inicial desenhou pelo menos o link para ela própria.
        const links = await internalLinks(page);
        expect(links).toContain('/pagina-inicial');
        const outside = links.filter(
          (l) =>
            !access.allowed.includes(l) &&
            !(l in (access.redirects ?? {})) &&
            !IGNORED_HOME_LINKS.some((i) => i.pattern.test(l)),
        );
        expect(outside, 'link da página inicial fora da matriz (acrescenta a access.ts)').toEqual([]);
      });
    });
  }
}
