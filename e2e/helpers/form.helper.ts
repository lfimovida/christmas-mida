import { Locator, Page } from '@playwright/test';

/**
 * Campo pelo título que o utilizador lê. Os componentes TextInput /
 * SelectInput / TextAreaInput desenham o título num elemento solto, não num
 * `<label>` (C1 em KNOWN-BUGS.md), por isso `getByLabel` não os encontra:
 * procura-se o título e sobe-se ao primeiro `div` que contém o controlo.
 *
 * Quando C1 for corrigido, trocar por `scope.getByLabel(title)`.
 */
export function fieldByTitle(scope: Locator | Page, title: string | RegExp): Locator {
  // Campos obrigatórios levam um «*» colado ao título («Nome*»).
  const matcher =
    typeof title === 'string' ? new RegExp(`^\\s*${title.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\s*\\*?\\s*$`) : title;
  return scope
    .getByText(matcher)
    .locator('xpath=ancestor::div[.//input or .//select or .//textarea][1]')
    .locator('input, select, textarea')
    .first();
}

/** O diálogo visível com o título dado (Modal partilhado = Headless UI Dialog). */
export function dialogWithTitle(page: Page, title: string | RegExp): Locator {
  return page.getByRole('dialog').filter({ has: page.getByRole('heading', { name: title }) });
}
