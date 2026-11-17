import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from '../test-support/harness.mjs';

const report = () => ({ titulo: 'Teste', resumo: 'Resumo', participantes: [], decisoes: [], tarefas: [], questoes_em_aberto: [], blocks: [], source: 'live', generatedAt: new Date().toISOString(), lines: 0 });

test('minutes retry request id is durable and idempotent', async () => {
    const uuid = h.uuidFor(990), sid = h.lib.app.sidForUuid(uuid), generation = h.generationForUuid(uuid);
    const m = new h.lib.meeting.Meeting({ sid, uuid, generation, status: 'done', finalReport: true, reportStatus: 'erro: synthetic' }, h.fakeDeps({
        generateReport: async () => ({ titulo: 'Teste', resumo: 'Resumo', participantes: [], decisoes: [], tarefas: [], questoes_em_aberto: [], blocks: [], source: 'live', generatedAt: new Date().toISOString(), lines: 0 })
    }));
    const first = await m.retryMinutes('request-1');
    const second = await m.retryMinutes('request-1');
    assert.deepEqual(second, first);
    assert.equal(m.meta.manualReportRetries, 1);
    m.close();
});

test('minutes retry enforces three attempts and concurrent duplicate is idempotent', async () => {
    const uuid = h.uuidFor(991), sid = h.lib.app.sidForUuid(uuid), generation = h.generationForUuid(uuid);
    const m = new h.lib.meeting.Meeting({ sid, uuid, generation, status: 'done', finalReport: false, reportStatus: 'erro: inicial' }, h.fakeDeps({
        generateReport: async () => ({ titulo: 'retry', resumo: '', participantes: [], decisoes: [], tarefas: [], questoes_em_aberto: [], blocks: [], source: 'live', generatedAt: new Date().toISOString(), lines: 0 })
    }));
    const first = await m.retryMinutes('same');
    assert.deepEqual(await m.retryMinutes('same'), first);
    for (const id of ['two', 'three']) { m.meta.reportStatus = 'erro: previous'; m.meta.finalReport = false; await m.retryMinutes(id); }
    m.meta.reportStatus = 'erro: previous'; m.meta.finalReport = false;
    await assert.rejects(() => m.retryMinutes('four'), /retry limit/);
    m.close();
});

test('concurrent duplicate uses its receipt while a different request cannot generate another report', async () => {
    const uuid = h.uuidFor(992); let release; let calls = 0;
    const gate = new Promise((resolve) => { release = resolve; });
    const m = new h.lib.meeting.Meeting({ sid: h.lib.app.sidForUuid(uuid), uuid, generation: h.generationForUuid(uuid), status: 'done', finalReport: true, reportStatus: 'erro: synthetic' }, h.fakeDeps({ generateReport: async () => { calls++; await gate; return report(); } }));
    try {
        const first = m.retryMinutes('same');
        assert.equal((await m.retryMinutes('same')).status, 'running');
        await assert.rejects(() => m.retryMinutes('different'), /already processing/);
        release();
        assert.equal((await first).status, 'pronta');
        assert.equal(calls, 1);
    } finally { release(); m.close(); }
});

test('restart marks an interrupted receipt failed and allows a fresh bounded retry', async () => {
    const uuid = h.uuidFor(993), generation = h.generationForUuid(uuid);
    const m = new h.lib.meeting.Meeting({ sid: h.lib.app.sidForUuid(uuid), uuid, generation, status: 'done', finalReport: true, reportStatus: 'a gerar', manualReportRetries: 1,
        manualReportRequests: { interrupted: { generation, status: 'running', attempt: 1 } } }, h.fakeDeps({ generateReport: async () => report() }));
    try {
        assert.equal((await m.retryMinutes('interrupted')).reason, 'interrupted_by_restart');
        assert.equal((await m.retryMinutes('new')).status, 'pronta');
        assert.equal(m.meta.manualReportRetries, 2);
    } finally { m.close(); }
});

test('an old generation finishing a pending report cannot write current minutes', async () => {
    const uuid = h.uuidFor(994); let release;
    const gate = new Promise((resolve) => { release = resolve; });
    const m = new h.lib.meeting.Meeting({ sid: h.lib.app.sidForUuid(uuid), uuid, generation: h.generationForUuid(uuid), status: 'done', finalReport: true, reportStatus: 'erro: synthetic' }, h.fakeDeps({ generateReport: async () => { await gate; return report(); } }));
    const pending = m.retryMinutes('old');
    m.close();
    const current = { ...m.meta, generation: h.generationForUuid(h.uuidFor(995)), reportStatus: 'erro: current' };
    h.lib.store.saveMeta(current);
    release();
    await assert.rejects(() => pending, /generation retired/);
    assert.equal(h.lib.store.readJson(m.sid, 'report.json'), null);
    assert.equal(h.lib.store.readJson(m.sid, 'meta.json').generation, current.generation);
});
