// LF-100125 — depois de o detalhe deixar de rebentar com 500 num processo de
// crédito sem linha em funding_proposals, a página abria "normal" e escondia
// o problema de dados (titular «N/A», «Editar» inerte, «Adicionar 2.º Titular»
// a recusar com uma mensagem enganadora). O banner de integridade tem de ser
// ruidoso nesses dois casos e ausente quando há titulares.
//
//   node --test tests/js/processHolderIntegrity.test.mjs

import test from 'node:test';
import assert from 'node:assert/strict';

import {
    holdersIntegrityBanner,
    INTEGRITY_NO_DETAILS,
    INTEGRITY_NO_HOLDERS,
} from '../../resources/js/lib/processHolderIntegrity.js';

const holder = (id, first) => ({ id, name: `T${id}`, first_holder: first });

test('sem linha em funding_proposals (id null, titulares vazios) → banner "sem ficha de financiamento"', () => {
    const banner = holdersIntegrityBanner({ fundingProposal: { id: null, accountHolders: [] } });
    assert.ok(banner, 'tem de haver banner');
    assert.equal(banner.kind, INTEGRITY_NO_DETAILS);
    assert.equal(banner.tone, 'orange');
    assert.match(banner.title, /sem ficha de financiamento/i);
    assert.match(banner.message, /equipa técnica/);
});

test('fundingProposal ausente de todo (undefined) conta como sem ficha', () => {
    const banner = holdersIntegrityBanner({ fundingProposal: undefined });
    assert.equal(banner?.kind, INTEGRITY_NO_DETAILS);
    assert.equal(holdersIntegrityBanner({})?.kind, INTEGRITY_NO_DETAILS);
});

test('linha existe (id preenchido) mas zero titulares → banner "sem titulares"', () => {
    const banner = holdersIntegrityBanner({ fundingProposal: { id: 42, requested_capital: 100000, accountHolders: [] } });
    assert.ok(banner);
    assert.equal(banner.kind, INTEGRITY_NO_HOLDERS);
    assert.equal(banner.tone, 'orange');
    assert.match(banner.title, /sem titulares/i);
});

test('accountHolders em falta (não é array) com id preenchido → "sem titulares", não rebenta', () => {
    assert.equal(holdersIntegrityBanner({ fundingProposal: { id: 7 } })?.kind, INTEGRITY_NO_HOLDERS);
    assert.equal(holdersIntegrityBanner({ fundingProposal: { id: 7, accountHolders: null } })?.kind, INTEGRITY_NO_HOLDERS);
});

test('com pelo menos um titular → sem banner de integridade (o banner de RGPD/documentos manda)', () => {
    assert.equal(holdersIntegrityBanner({ fundingProposal: { id: 1, accountHolders: [holder(10, true)] } }), null);
    assert.equal(holdersIntegrityBanner({ fundingProposal: { id: 1, accountHolders: [holder(10, true), holder(11, false)] } }), null);
});

test('id 0 é um id válido, não "sem ficha"', () => {
    assert.equal(holdersIntegrityBanner({ fundingProposal: { id: 0, accountHolders: [] } })?.kind, INTEGRITY_NO_HOLDERS);
});
