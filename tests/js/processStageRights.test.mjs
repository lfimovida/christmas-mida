// LF-100462 — as etapas do banco (Simulação banco, Simulação de Bancos
// Enviada, Crédito Aprovado, Escrituras Agendada) só se oferecem a quem o
// servidor as aceita: CEO, Super Gestor(a) e Gestor(a) de Crédito
// (`canSetBankStages`). A rede comercial vê-as, mas não as escolhe.
//
//   node --test tests/js/processStageRights.test.mjs

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

import {
    BANK_STAGES,
    FINAL_STAGES,
    canSelectStage,
    isBankStageLocked,
} from '../../resources/js/lib/processStageRights.js';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');

test('a gestão de crédito escolhe as quatro etapas do banco', () => {
    for (const stage of BANK_STAGES) {
        assert.equal(canSelectStage(stage, { canEdit: true, canSetFinalStage: true, canSetBankStages: true }), true, stage);
    }
});

test('a rede (canEdit sem canSetBankStages) não escolhe nenhuma etapa do banco', () => {
    for (const stage of BANK_STAGES) {
        assert.equal(isBankStageLocked(stage, { canSetBankStages: false }), true, stage);
        assert.equal(canSelectStage(stage, { canEdit: true, canSetBankStages: false }), false, stage);
    }
});

test('a rede continua a escolher as etapas que não são do banco nem finais', () => {
    // Âncora positiva: sem ela, as recusas acima passariam com uma função que
    // devolvesse sempre false.
    for (const stage of ['Novo', 'RGPD enviado', 'Banco Selecionado']) {
        assert.equal(canSelectStage(stage, { canEdit: true, canSetBankStages: false }), true, stage);
    }
});

test('as finais continuam presas a canSetFinalStage e as automáticas a isAutoManaged', () => {
    for (const stage of FINAL_STAGES) {
        assert.equal(canSelectStage(stage, { canEdit: true, canSetBankStages: true, canSetFinalStage: false }), false, stage);
        assert.equal(canSelectStage(stage, { canEdit: true, canSetBankStages: true, canSetFinalStage: true }), true, stage);
    }
    assert.equal(canSelectStage('Crédito Aprovado', { canEdit: true, canSetBankStages: true, isAutoManaged: true }), false);
    assert.equal(canSelectStage('Crédito Aprovado', { canEdit: false, canSetBankStages: true }), false);
});

test('sem a prop (página antiga, permissão em falta) fica fechado', () => {
    assert.equal(canSelectStage('Crédito Aprovado', { canEdit: true }), false);
});

test('a lista é a mesma do servidor (ProcessManagementController::BANK_STAGES)', () => {
    const php = readFileSync(join(root, 'app/Http/Controllers/ProcessManagementController.php'), 'utf8');
    const block = php.match(/private const BANK_STAGES = \[([\s\S]*?)\];/);
    assert.ok(block, 'BANK_STAGES não encontrado no controlador');
    const serverStages = [...block[1].matchAll(/'([^']+)'/g)].map((m) => m[1]);
    assert.deepEqual(serverStages, BANK_STAGES);
});

test('o cartão de etapa da página de detalhe recebe e usa canSetBankStages', () => {
    const jsx = readFileSync(join(root, 'resources/js/Pages/ProcessManagement/Detail.jsx'), 'utf8');
    assert.match(jsx, /canSetBankStages=\{effectivePermissions\.canSetBankStages\}/);
    assert.match(jsx, /canSelectStage\(stage, \{[^}]*canSetBankStages[^}]*\}\)/);
});
