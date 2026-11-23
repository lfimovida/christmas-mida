import type { Page } from '@playwright/test';
import { test, expect } from '../../fixtures/test';
import { gotoReady } from '../../helpers/wait.helper';
import { credentials } from '../../helpers/env';
import { expectNoPageErrors } from '../../helpers/page-errors.helper';

// LF-101050 (guards LF-100890, #1226): the «Marketing» column of the leads CSV
// export follows the SAME rule as the «Marketing» column of the list
// (LeadConsentController::marketingStates). Before #1226 the CSV read the whole
// register by email for every export role, so a Gestora de Crédito could see
// «Sim (confirmado)» from someone else's form (a recruitment row with the same
// email) on a lead the screen showed as having no consent of its own.
//
// Read side only: two GETs per role, nothing written, no lead data printed.
// Compared by lead id: every lead present in both shows the same label.

type ListLead = { id: number; marketing_state_label: string | null };

async function listLabels(page: Page): Promise<Map<number, string>> {
  // «simulador» is an export-only origin (LF-100481): the list shows «todas»,
  // a superset in the same scope, so every CSV lead must be in it.
  await gotoReady(page, '/leads?origin=todas&view=list');
  const leads = await page.evaluate(() => {
    const state = window.history.state as { page?: { props?: { leads?: unknown } } } | null;
    const fromHistory = state?.page?.props?.leads;
    if (Array.isArray(fromHistory)) return fromHistory;
    const raw = document.getElementById('app')?.getAttribute('data-page');
    return raw ? (JSON.parse(raw).props?.leads ?? null) : null;
  });
  expect(Array.isArray(leads), 'the list page has a «leads» prop').toBe(true);
  return new Map((leads as ListLead[]).map((l) => [Number(l.id), String(l.marketing_state_label ?? '')]));
}

/** RFC 4180-ish parser for the export (`;` separator, `"` quoting, BOM). */
function parseCsv(text: string): string[][] {
  const rows: string[][] = [];
  let row: string[] = [];
  let field = '';
  let quoted = false;
  const src = text.replace(/^﻿/, '');
  for (let i = 0; i < src.length; i++) {
    const ch = src[i];
    if (quoted) {
      if (ch === '"' && src[i + 1] === '"') {
        field += '"';
        i++;
      } else if (ch === '"') {
        quoted = false;
      } else {
        field += ch;
      }
    } else if (ch === '"') {
      quoted = true;
    } else if (ch === ';') {
      row.push(field);
      field = '';
    } else if (ch === '\n' || ch === '\r') {
      if (ch === '\r' && src[i + 1] === '\n') i++;
      row.push(field);
      if (row.some((f) => f !== '')) rows.push(row);
      row = [];
      field = '';
    } else {
      field += ch;
    }
  }
  if (field !== '' || row.length > 0) {
    row.push(field);
    if (row.some((f) => f !== '')) rows.push(row);
  }
  return rows;
}

async function csvLabels(page: Page): Promise<Map<number, string>> {
  const res = await page.request.get('/leads/exportar?origin=simulador');
  expect(res.status(), 'the export role can download the CSV').toBe(200);
  const rows = parseCsv(await res.text());
  expect(rows.length, 'the CSV has a header').toBeGreaterThan(0);
  const header = rows[0];
  const idCol = header.indexOf('ID');
  const marketingCol = header.indexOf('Marketing');
  expect(idCol, 'CSV column «ID»').toBeGreaterThanOrEqual(0);
  expect(marketingCol, 'CSV column «Marketing» (origem simulador)').toBeGreaterThanOrEqual(0);
  return new Map(rows.slice(1).map((r) => [Number(r[idCol]), r[marketingCol] ?? '']));
}

for (const role of ['creditManager', 'ceo'] as const) {
  test.describe(`Leads — CSV «Marketing» = a lista (${role})`, () => {
    test.use({ role });

    test(`LF-100890 — cada lead do CSV mostra o mesmo estado de marketing que a lista (${role})`, async ({ page, pageErrors }) => {
      test.skip(!credentials(role), `Sem credenciais de ${role} no lado só-leitura`);
      const list = await listLabels(page);
      const csv = await csvLabels(page);

      const shared = [...csv.keys()].filter((id) => list.has(id));
      test.skip(shared.length === 0, 'Nenhuma lead do simulador visível a este papel: nada a comparar');

      const mismatches = shared.filter((id) => csv.get(id) !== list.get(id));
      // Ids only (no names or emails) in the failure message.
      expect(
        mismatches.slice(0, 10).map((id) => `lead ${id}: CSV «${csv.get(id)}» vs lista «${list.get(id)}»`),
        `${mismatches.length} of ${shared.length} leads differ`,
      ).toEqual([]);
      // Same scope: the export never carries a simulator lead the list hides.
      expect([...csv.keys()].filter((id) => !list.has(id)).slice(0, 10), 'CSV leads the list does not show').toEqual([]);
      expectNoPageErrors(pageErrors);
    });
  });
}
