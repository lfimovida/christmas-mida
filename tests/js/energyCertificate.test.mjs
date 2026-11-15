// LF-1502 — o Certificado Energético nos formulários da Gestão de Imóveis:
// o índice do documento marcado acompanha a remoção de documentos novos, e a
// exceção registada diz quem e quando.
//
// Correr: `node --test tests/js/energyCertificate.test.mjs`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { shiftCertificateIndex, overrideSummary } from '../../resources/js/lib/energyCertificate.js';

test('remover o próprio certificado desmarca-o', () => {
    assert.equal(shiftCertificateIndex(2, 2), null);
});

test('remover um documento anterior puxa o certificado uma posição', () => {
    assert.equal(shiftCertificateIndex(2, 0), 1);
});

test('remover um documento posterior não mexe no certificado', () => {
    assert.equal(shiftCertificateIndex(1, 3), 1);
});

test('sem certificado marcado continua sem', () => {
    assert.equal(shiftCertificateIndex(null, 0), null);
    assert.equal(shiftCertificateIndex(undefined, 0), null);
});

test('a exceção registada nomeia quem e quando (hora de Lisboa)', () => {
    const text = overrideSummary({ by: 'Ana Matos', at: '2026-10-21T23:30:00Z' });
    assert.match(text, /por Ana Matos/);
    assert.match(text, /a 22\/10\/2026/);
});

test('sem exceção não há texto', () => {
    assert.equal(overrideSummary(null), null);
});
