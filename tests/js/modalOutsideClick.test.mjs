// LF-100369 M1 — num modal NÃO fechável, o clique fora não faz nada e só o Esc
// corre `onEscape`. Antes o Headless UI mandava os dois para o mesmo `onClose`,
// e no ContactPreferenceModal (passo 1) um toque no fundo escuro gravava
// `wants_contact:false`: a lead perdia-se.
//
// Correr: `node tests/js/modalOutsideClick.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { build } from 'esbuild';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');
const out = join(bundleDir('modal-outside-click'), 'modal.mjs');
const res = await build({
    entryPoints: [join(root, 'resources/js/Components/Modal.jsx')],
    bundle: true, format: 'esm', platform: 'node', write: false, jsx: 'automatic',
    alias: { '@': join(root, 'resources/js') },
    external: ['react', 'react-dom', '@headlessui/react'],
    logLevel: 'silent',
});
writeFileSync(out, res.outputFiles[0].text);
const { modalCloseHandlers } = await import(pathToFileURL(out).href);

const spies = () => {
    const calls = { close: 0, escape: 0 };
    return { calls, onClose: () => { calls.close++; }, onEscape: () => { calls.escape++; } };
};
const key = (k) => ({ key: k, preventDefault() {} });

test('não fechável: o clique fora (onClose do Headless UI) não responde por ninguém', () => {
    const s = spies();
    const h = modalCloseHandlers({ closeable: false, onClose: s.onClose, onEscape: s.onEscape });
    h.onDialogClose();
    assert.deepStrictEqual(s.calls, { close: 0, escape: 0 });
});

test('não fechável: o Esc corre onEscape, uma vez', () => {
    const s = spies();
    const h = modalCloseHandlers({ closeable: false, onClose: s.onClose, onEscape: s.onEscape });
    h.onKeyDown(key('Escape'));
    h.onKeyDown(key('Enter'));
    assert.deepStrictEqual(s.calls, { close: 0, escape: 1 });
});

test('fechável: Esc e clique fora fecham pelo onClose, como antes', () => {
    const s = spies();
    const h = modalCloseHandlers({ closeable: true, onClose: s.onClose, onEscape: s.onEscape });
    h.onDialogClose();
    h.onKeyDown(key('Escape'));
    assert.deepStrictEqual(s.calls, { close: 1, escape: 0 });
});
