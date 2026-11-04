// LF-1590 — aprovar uma casa sem Certificado Energético: o servidor recusa com
// flash `error` (HouseController::approve) e a página de edição não pode
// mostrar «aprovada com sucesso». O lado do servidor está em
// tests/Feature/HouseEnergyCertificateTest.php.
//
// Run: `node tests/js/houseApproveToast.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const { approveToast } = await import(pathToFileURL(resolve(root, 'resources/js/Utils/houseApproveToast.js')).href);

test('approveToast: flash de recusa dá um erro com a mensagem do servidor, sem sucesso', () => {
    const t = approveToast({ error: 'Falta o Certificado Energético.' });
    assert.strictEqual(t.type, 'error');
    assert.strictEqual(t.message, 'Falta o Certificado Energético.');
    assert.strictEqual(t.description, undefined);
});

test('approveToast: sem erro mantém o sucesso', () => {
    for (const flash of [undefined, {}, { success: 'ok' }]) {
        const t = approveToast(flash);
        assert.strictEqual(t.type, 'success');
        assert.match(t.message, /aprovada com sucesso/);
    }
});

test('Edit.jsx: handleApprove lê o flash em vez do toast fixo', () => {
    const src = readFileSync(resolve(root, 'resources/js/Pages/Admin/Houses/Edit.jsx'), 'utf8');
    const i = src.indexOf('const handleApprove');
    const body = src.slice(i, src.indexOf('const handleReject', i));
    assert.match(body, /approveToast\(page\?\.props\?\.flash\)/);
    assert.ok(!body.includes('Casa aprovada com sucesso'));
});
