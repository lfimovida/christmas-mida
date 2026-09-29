import { Page, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

/**
 * Corre o axe-core na página e exige zero violações das etiquetas WCAG dadas
 * (por omissão WCAG 2.1 AA, o alvo da EAA).
 *
 * `disabledRules` só para problemas JÁ registados em KNOWN-BUGS.md, sempre
 * com o id ao lado — ex.: `{ 'color-contrast': 'A1/A2' }`. Quando o problema
 * for corrigido, tira a regra daqui e o teste passa a vigiá-lo.
 */
export async function expectNoA11yViolations(
  page: Page,
  opts: {
    include?: string[];
    exclude?: string[];
    tags?: string[];
    disabledRules?: Record<string, string>;
  } = {},
): Promise<void> {
  const tags = opts.tags ?? ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];
  let builder = new AxeBuilder({ page }).withTags(tags);
  for (const sel of opts.include ?? []) builder = builder.include(sel);
  for (const sel of opts.exclude ?? []) builder = builder.exclude(sel);
  const disabled = Object.keys(opts.disabledRules ?? {});
  if (disabled.length > 0) builder = builder.disableRules(disabled);

  const results = await builder.analyze();
  const summary = results.violations.map(
    (v) =>
      `[${v.impact}] ${v.id}: ${v.help} (${v.nodes.length} nó${v.nodes.length === 1 ? '' : 's'}) — ${v.nodes[0]?.target.join(' ')}`,
  );
  expect(summary, `Violações de acessibilidade em ${page.url()}`).toEqual([]);
}
