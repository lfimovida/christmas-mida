import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';

// LF-100977 — o seletor de datas dos painéis (Components/Dashboard/DateRangePicker,
// react-date-range) abria em inglês («Sun Mon …», «November», «Nov 1, 2026») e
// com a semana a começar ao domingo, porque o DateRange não recebia `locale`.
// Só leitura: abre o seletor e lê-o, sem escolher datas.

const ENGLISH_WEEKDAY = /^(Sun|Mon|Tue|Wed|Thu|Fri|Sat)/;

test.describe('CEO — painel da equipa, seletor de datas', () => {
  test.use({ role: 'ceo' });

  test('o calendário fala português: semana a começar à segunda, meses e datas em pt-PT', async ({ page, pageErrors }) => {
    await gotoReady(page, '/painel/equipa');
    // O botão do seletor mostra o intervalo «dd/MM/yyyy - dd/MM/yyyy».
    const trigger = page
      .getByRole('button', { name: /^\d{2}\/\d{2}\/\d{4} - \d{2}\/\d{2}\/\d{4}$/ })
      .locator('visible=true')
      .first();
    await expect(trigger).toBeVisible();
    await trigger.click();
    await expect(trigger).toHaveAttribute('aria-expanded', 'true');

    const picker = page.locator('.rdrDateRangeWrapper').locator('visible=true').first();
    await expect(picker).toBeVisible();

    // Cabeçalho dos dias: 7, o primeiro é segunda-feira, nenhum em inglês.
    const weekDays = picker.locator('.rdrWeekDay');
    await expect(weekDays).toHaveCount(7);
    const days = (await weekDays.allInnerTexts()).map((d) => d.trim());
    expect(days[0], `dias: ${days.join(' ')}`).toMatch(/^seg/i);
    expect(days.filter((d) => ENGLISH_WEEKDAY.test(d)), `dias: ${days.join(' ')}`).toEqual([]);

    // Nomes dos meses (seletor de mês): em português.
    const months = (await picker.locator('.rdrMonthPicker option').allInnerTexts()).map((m) => m.trim());
    expect(months, `meses: ${months.join(', ')}`).toContain(expect.stringMatching(/^novembro$/i));
    expect(months.some((m) => /^November$/i.test(m)), `meses: ${months.join(', ')}`).toBe(false);

    // As datas no topo do calendário: dd/MM/yyyy, como no botão (não «Nov 1, 2026»).
    const inputs = picker.locator('.rdrDateDisplayItem input');
    await expect(inputs.first()).toHaveValue(/^\d{2}\/\d{2}\/\d{4}$/);
    await expect(inputs.nth(1)).toHaveValue(/^\d{2}\/\d{2}\/\d{4}$/);

    // Fecha sem escolher nada (o próprio botão alterna o seletor).
    await trigger.click();
    await expect(trigger).toHaveAttribute('aria-expanded', 'false');
    expectNoPageErrors(pageErrors);
  });
});
