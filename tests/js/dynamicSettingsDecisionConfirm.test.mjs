// #578 / #691 F7 — Admin → Variáveis dinâmicas: Aprovar / Rejeitar / Concluir
// revisão pedem confirmação (variável, valor em vigor, proposto) ANTES de
// publicar; e os valores/datas saem em pt-PT, Lisboa, dd/mm/aaaa hh:mm.
import test from 'node:test';
import assert from 'node:assert/strict';
import { writeFileSync } from 'node:fs';
import { join } from 'node:path';
import React from 'react';
import { loadModule } from './renderPage.mjs';
import { bundleDir } from './bundleDir.mjs';
import { render, act } from './reactHarness.mjs';
import { formatDateTimePt, formatDayPt, formatSettingValue } from '../../resources/js/lib/dynamicSettingsFormat.js';

const dir = bundleDir('dynamic-settings-confirm-');
// The real dialog mounts in a Radix portal; the double records what would be asked.
const askStub = join(dir, 'ask.js');
writeFileSync(askStub, `
export function useAskDialog() {
    return [(options) => { globalThis.dsAsked.push(options); return Promise.resolve(globalThis.dsAnswer); }, null];
}
`);
const layout = join(dir, 'layout.js');
writeFileSync(layout, 'export default function Layout({ children }) { return children; }');
const inertiaStub = `
import React from 'react';
export const Head = () => null;
export const Link = ({ children, ...props }) => React.createElement('a', props, children);
export const router = { post: (...args) => globalThis.dsPosted.push(args) };
export const usePage = () => ({ props: { flash: {} } });
export const useForm = (data) => ({ data, errors: {}, clearErrors() {}, setError() {}, setData() {} });
`;
const { default: DynamicSettings, decisionConfirmation } = await loadModule('Pages/Admin/DynamicSettings.jsx', {
    inertiaStub, aliases: { '@/Components/AskDialog': askStub, '@/Layouts/AuthenticatedLayout': layout },
});
globalThis.route = (name) => `/test/${name}`;

const textOf = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(textOf).join(''));
const all = (node, type) => (node.children ?? []).flatMap((child) => [...(child.type === type ? [child] : []), ...all(child, type)]);

const euribor = {
    id: 3, status: 'pending', current_value: 2.1, current_effective_value: 2.104, proposed_value: 2.5678,
    created_at: '2026-10-01T08:05:00.000000Z', applied_value: null,
    observation: { provider: 'bpstat', variable_key: 'rates.euribor_12m', value: 2.5678, unit: 'percent',
        reference_date: '2026-09-30', publication_date: '2026-10-01', fetched_at: '2026-10-01T23:30:00.000000Z', metadata: {} },
};
const selo = {
    id: 4, status: 'pending', current_value: { aquisicao_pct: 0.8 }, current_effective_value: { aquisicao_pct: 0.8, credito_pct_ate_5_anos: 0.5 },
    proposed_value: null, created_at: '2026-10-02T10:00:00Z', applied_value: null,
    observation: { provider: 'dre', variable_key: 'selo', value: null, unit: 'review_required', reference_date: '2026-09-28', metadata: {} },
};
const mount = (proposal) => render(React.createElement(DynamicSettings, {
    auth: { user: { id: 1 } }, proposals: { data: [proposal], links: [] }, canDecide: true,
    euriborFrequency: 'monthly_average', selectedProposal: null,
}));
const button = (root, label) => all(root, 'button').find((b) => textOf(b).startsWith(label));

for (const [proposal, label, action] of [[euribor, 'Aprovar', 'approve'], [euribor, 'Rejeitar', 'reject'], [selo, 'Concluir revisão', 'review']]) {
    test(`${label}: asks first, posts nothing on «Cancelar», posts ${action} on confirm`, async () => {
        globalThis.dsAsked = [];
        globalThis.dsPosted = [];
        const root = mount(proposal);

        globalThis.dsAnswer = false;
        await act(async () => { await button(root, label).props.onClick(); });
        assert.equal(globalThis.dsAsked.length, 1, 'a confirmation was asked');
        assert.equal(globalThis.dsPosted.length, 0, 'cancelled: nothing is posted');
        const asked = globalThis.dsAsked[0];
        assert.match(asked.message, /Variável: /);
        assert.match(asked.message, /Valor em vigor: /);
        assert.match(asked.message, /Proposto: /);

        globalThis.dsAnswer = true;
        await act(async () => { await button(root, label).props.onClick(); });
        assert.equal(globalThis.dsPosted.length, 1);
        assert.equal(globalThis.dsPosted[0][1].action, action);
    });
}

test('the confirmation states the variable, the value in force and the proposed value in pt-PT', () => {
    const show = (v) => formatSettingValue(v, { percent: true });
    const { message, confirmLabel } = decisionConfirmation('approve', euribor, show);
    assert.equal(confirmLabel, 'Aprovar');
    assert.match(message, /Variável: Euribor 12 meses/);
    assert.match(message, /Valor em vigor: 2,104 %/);
    assert.match(message, /Proposto: 2,5678 %/);
    const review = decisionConfirmation('review', selo, (v) => formatSettingValue(v));
    assert.match(review.message, /Proposto: Revisão necessária/);
    assert.match(review.message, /aquisicao pct: 0,8 %/);
    assert.equal(decisionConfirmation('bogus', euribor, show), null);
});

test('the card shows pt-PT numbers and Lisbon timestamps, not raw ISO or JSON', () => {
    const text = textOf(mount(euribor));
    assert.match(text, /Valor em vigor: 2,104 %/);
    assert.match(text, /Obtido: 02\/10\/2026 00:30/, 'fetched_at 23:30Z on 01/10 is 00:30 on 02/10 in Lisbon (WEST)');
    assert.match(text, /Criado: 01\/10\/2026 09:05/);
    assert.match(text, /Referência: 30\/09\/2026/);
    assert.doesNotMatch(text, /T23:30:00/);
    const seloText = textOf(mount(selo));
    assert.doesNotMatch(seloText, /[{}"]/, 'a flat structured value is not shown as JSON');
});

test('formatters: 4- and 6-digit grouping, winter time, plain dates and fallbacks', () => {
    assert.equal(formatSettingValue(5229.5), '5.229,5', 'pt-PT Intl would not group 4 digits');
    assert.equal(formatSettingValue(250000), '250.000');
    assert.equal(formatSettingValue(1.23456789, { percent: true }), '1,234568 %');
    assert.equal(formatSettingValue(null), '—');
    assert.equal(formatSettingValue({ a: { b: 1 } }), JSON.stringify({ a: { b: 1 } }, null, 2), 'nested values keep a readable JSON fallback');
    assert.equal(formatDateTimePt('2026-12-01T15:00:00Z'), '01/12/2026 15:00', 'WET in winter');
    assert.equal(formatDateTimePt('2026-10-07 16:00:00'), '07/10/2026 16:00', 'zone-less = Lisbon wall-clock');
    assert.equal(formatDayPt('2026-03-29'), '29/03/2026');
    assert.equal(formatDateTimePt(null), '—');
    assert.equal(formatDateTimePt('not a date'), 'not a date');
});
