// LF-1482 — a secção «Documentos» do processo de imobiliário: o checklist
// («CC carregado» / «Ficha BCFT carregada») diz o que falta sem bloquear, o
// modelo do IMPIC descarrega-se, e só quem edita o processo vê «Carregar
// documento» e o botão de remover.
//
//   node --test tests/js/realEstateClientDocuments.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadComponent } from './renderPage.mjs';

const Card = await loadComponent('Components/RealEstateProcesses/ClientDocumentsCard.jsx');

const process = (over = {}) => ({
    id: 11,
    stage: 'Novo',
    client_documents: {
        items: [{ id: 5, kind: 'bcft', kind_label: 'Ficha BCFT / Identificação de Interveniente (IMPIC)', party: 'comprador', party_label: 'Comprador', name: 'ficha.pdf', url: '/documentos/5/ver', uploaded_by: 'Ana', uploaded_at_formatted: '31-10-2026 10:00' }],
        checklist: [{ key: 'identity', label: 'CC carregado', done: false }, { key: 'bcft', label: 'Ficha BCFT carregada', done: true }],
        kinds: [{ value: 'identity', label: 'Documento de identificação', needs_party: true }, { value: 'bcft', label: 'Ficha BCFT', needs_party: true }, { value: 'other', label: 'Outro', needs_party: false }],
        parties: [{ value: 'comprador', label: 'Comprador' }, { value: 'vendedor', label: 'Vendedor' }, { value: 'proprietario', label: 'Proprietário' }],
        template_url: '/modelos/impic/ficha.pdf',
    },
    ...over,
});
const render = (props) => renderToStaticMarkup(React.createElement(Card, props));

test('o checklist marca o que está e o que falta, e diz que não bloqueia na etapa Novo', () => {
    const html = render({ process: process(), canManage: true });
    assert.match(html, /data-done="0"[^>]*>.*?CC carregado/s);
    assert.match(html, /data-done="1"[^>]*>.*?Ficha BCFT carregada/s);
    assert.match(html, /Não bloqueia o avanço/);
    assert.match(html, /href="\/modelos\/impic\/ficha\.pdf"/);
});

test('quem edita vê carregar e remover; quem só vê, só abre', () => {
    const editor = render({ process: process(), canManage: true });
    assert.match(editor, /Carregar documento/);
    assert.match(editor, /title="Remover documento"/);
    assert.match(editor, /href="\/documentos\/5\/ver"/);

    const viewer = render({ process: process(), canManage: false });
    assert.match(viewer, /href="\/documentos\/5\/ver"/, 'âncora: o documento está lá');
    assert.doesNotMatch(viewer, /Carregar documento/);
    assert.doesNotMatch(viewer, /Remover documento/);
});

test('fora da etapa Novo, o aviso da etapa cala-se; sem documentos, diz que não há', () => {
    const html = render({ process: process({ stage: 'Marketing do Imóvel', client_documents: { ...process().client_documents, items: [] } }), canManage: false });
    assert.doesNotMatch(html, /Não bloqueia o avanço/);
    assert.match(html, /Ainda não há documentos dos intervenientes/);
});
