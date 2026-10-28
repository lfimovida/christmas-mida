// Review r3 of #763 (LOW-3, LOW-5): the server binds a bare «sim» to the
// answer this tab showed and never executes a write from speech. That only
// holds if the widget reports both on every send, on both transports, and
// offers a tap that confirms by reference.
//
//   node --test tests/js/midaConfirmationWiring.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { actionReferences, lastShownAnswerId } from '../../resources/js/Components/Mida/confirmation.js';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const widget = readFileSync(join(root, 'resources/js/Components/Mida/MidaWidget.jsx'), 'utf8');
const inline = readFileSync(join(root, 'resources/js/Components/Mida/MidaInlinePanel.jsx'), 'utf8');

test('action references come from the server-rendered block only', () => {
    const block = 'Quer que adicione?\n\n**Ação por confirmar (M-AB12): Adicionar nota ao processo**\n- Nota: x\nNada foi alterado. Para executar, responda «sim» ou «confirmo M-AB12».';
    assert.deepEqual(actionReferences(block), ['M-AB12']);
    assert.deepEqual(actionReferences('responda «confirmo M-ZZ99»'), []);
    assert.deepEqual(actionReferences(null), []);
});

test('the last shown answer is the newest assistant bubble with a server id', () => {
    assert.equal(lastShownAnswerId([{ id: 4, role: 'assistant' }, { id: 'u-1', role: 'user' }]), 4);
    assert.equal(lastShownAnswerId([{ id: 4, role: 'assistant' }, { id: 'e-1', role: 'assistant' }]), null);
    assert.equal(lastShownAnswerId([]), null);
});

test('both transports send the shown answer and the voice flag', () => {
    assert.match(widget, /const client = \{ shown_message_id: lastShownAnswerId\(messagesRef\.current\), voice: lastInputVoiceRef\.current \};/);
    assert.match(widget, /body: JSON\.stringify\(\{ message: text, \.\.\.client \}\)/);
    assert.match(widget, /\{ message: text, \.\.\.client \}/);
    assert.match(widget, /sendStreaming\(id, text, gen, client\)/);
    assert.match(inline, /shown_message_id: lastShownAnswerId\(messages\)/);
});

test('every early return of send() clears the voice flag', () => {
    // Review r4: a dictated turn refused by historyBusy left the flag on, so the
    // next typed message (or a tap on «Confirmar») was refused as voice.
    const send = widget.slice(widget.indexOf('const send = useCallback'), widget.indexOf('const sendStreaming = useCallback'));
    const guard = send.match(/if \(!text \|\| loading \|\| historyBusy\) \{([\s\S]*?)\}/);
    assert.ok(guard, 'the early-return guard must be a block');
    assert.match(guard[1], /lastInputVoiceRef\.current = false;\s*return;/);
});

test('a tap confirms by reference, as a typed message', () => {
    assert.match(widget, /onClick=\{\(\) => send\(`confirmo \$\{ref\}`\)\}/);
});
