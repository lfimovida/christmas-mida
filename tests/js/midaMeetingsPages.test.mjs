// LF-100512 — as duas páginas «Reuniões da Mida» e o menu.
//
// Leitura da fonte: as páginas têm de oferecer os comandos que o card pede
// (Silenciar/Ativar som, Sugestões, Tirar da reunião, Dizer, Simular), o
// polling de 3 s ao /estado, os downloads e o formulário de envio; o menu só
// mostra a entrada a quem o servidor dá routeAccess.midaMeetings. E os
// utilitários puros (lib/midaMeetings.js) correm a sério.
//
// Correr: `node tests/js/midaMeetingsPages.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (p) => readFileSync(resolve(root, p), 'utf8');

const show = read('resources/js/Pages/Mida/Reunioes/Show.jsx');
const index = read('resources/js/Pages/Mida/Reunioes/Index.jsx');
const layout = read('resources/js/Layouts/AuthenticatedLayout.jsx');

test('Show: os comandos do painel estão todos lá e vão à rota das ações', () => {
    for (const label of ['Silenciar', 'Ativar som', 'Sugestões: ligadas', 'Sugestões: desligadas', 'Tirar da reunião', 'Dizer', 'Simular']) {
        assert.ok(show.includes(`>${label}<`) || show.includes(`"${label}"`) || show.includes(`${label}\n`), `falta o botão «${label}»`);
    }
    for (const action of ['"mute"', '"unmute"', '"suggestions_off"', '"suggestions_on"', '"leave"', '"say"', '"simulate"']) {
        assert.ok(show.includes(action), `falta a ação ${action}`);
    }
    assert.ok(show.includes('route("mida-meetings.action"'));
});

test('Show: polling ao /estado enquanto a reunião não terminou, e os artefactos', () => {
    assert.ok(show.includes('route("mida-meetings.state"'));
    assert.ok(show.includes('setInterval(tick, interval)'));
    assert.ok(show.includes('pollInterval(meeting)'));
    assert.ok(show.includes('route("mida-meetings.artifact", [meeting.uuid, kind])'));
    for (const kind of ['minutes', 'transcript', 'recording']) {
        assert.ok(show.includes(`["${kind}", "Descarregar`), `falta o download de ${kind}`);
    }
    assert.ok(show.includes('meeting.artifacts?.[kind] ?'), 'o link só aparece quando o ficheiro existe');
    assert.ok(show.includes('Mostrar mais') && show.includes('hasMore && meeting.is_finished'));
    assert.ok(show.includes('maxLength={sayMax}'));
    assert.ok(show.includes('Decisões e intervenções relevantes') && show.includes('Diagnóstico técnico'));
    assert.ok(show.includes('estimado') && show.includes('medido localmente'), 'o consumo distingue estimativas de medições locais');
});

test('Index: formulário de envio e as três listas', () => {
    for (const field of ['title', 'platform', 'join_url', 'variant', 'suggestions_enabled']) {
        assert.ok(index.includes(`"${field}"`), `falta o campo ${field}`);
    }
    assert.ok(index.includes('route("mida-meetings.store")'));
    assert.ok(index.includes('Enviar a Mida'));
    assert.ok(index.includes('Worker não configurado'));
    for (const list of ['A decorrer', 'Agendadas', 'Terminadas']) {
        assert.ok(index.includes(`title="${list}"`), `falta a lista «${list}»`);
    }
});

test('Área Mida: «Reuniões da Mida» só com routeAccess.midaMeetings, fora do dropdown', () => {
    assert.ok(layout.includes('const showMidaMeetings = !!routeAccess?.midaMeetings;'));
    assert.strictEqual(layout.split('{showMidaMeetings && (').length - 1, 1);
    assert.ok(layout.includes('aria-label="Área Mida"'));
    assert.strictEqual(layout.split('Reuniões da Mida').length - 1, 2);
});

test('financial navigation has an independent permission in the Área Mida strip', () => {
    assert.ok(layout.includes('const showMidaMeetingFinance = !!routeAccess?.midaMeetingFinance;'));
    assert.strictEqual(layout.split('{showMidaMeetingFinance && (').length - 1, 1);
    assert.strictEqual(layout.split('href={route("mida-meetings.finance")}').length - 1, 1);
});

test('lib: eventos sem repetidos e por ordem; polling só antes do fim; consumo rotulado', async () => {
    const lib = await import(pathToFileURL(resolve(root, 'resources/js/lib/midaMeetings.js')).href);
    const merged = lib.mergeEvents([{ id: 1 }, { id: 3 }], [{ id: 3 }, { id: 2 }, { id: 4 }]);
    assert.deepStrictEqual(merged.map((e) => e.id), [1, 2, 3, 4]);
    const same = [{ id: 1 }];
    assert.strictEqual(lib.mergeEvents(same, [{ id: 1 }]), same);

    assert.strictEqual(lib.pollInterval({ is_finished: false }), 3000);
    assert.strictEqual(lib.pollInterval({ is_finished: true, status: 'ended', has_minutes: false }), 30000);
    assert.strictEqual(lib.pollInterval({ is_finished: true, status: 'ended', has_minutes: true }), null);
    assert.strictEqual(lib.pollInterval({ is_finished: true, status: 'failed', has_minutes: false }), null);
    assert.strictEqual(lib.pollInterval({ is_finished: true, status: 'failed', has_minutes: false, minutes_retry_pending: true }), 30000);
    assert.strictEqual(lib.shouldPoll(null), false);

    const rows = lib.usageRows({ recall_seconds: 3725, stt_seconds: 61, tts_chars: 1234, llm_tokens: 98765, estimated: ['recall_seconds'] });
    assert.deepStrictEqual(rows.map((r) => [r.key, r.estimated]), [
        ['recall_seconds', true], ['stt_seconds', false], ['tts_chars', false], ['llm_tokens', false],
    ]);
    assert.strictEqual(rows[0].value, '1 h 02 min');
    assert.strictEqual(rows[1].value, '1 min 01 s');
    // Sem a lista do worker, a Recall continua a ser estimada.
    assert.strictEqual(lib.usageRows({ recall_seconds: 10 })[0].estimated, true);
    const incomplete = lib.usageRows({ stt_seconds: 10, incomplete: true });
    assert.strictEqual(incomplete[0].incomplete, true);
    assert.strictEqual(lib.usageRows({ unknown: ['stt_seconds'], incomplete: true })[0].value, 'Desconhecido');
    assert.deepStrictEqual(lib.usageRows(null), []);
});
