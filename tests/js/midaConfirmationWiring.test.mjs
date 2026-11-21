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
import { actionReferences, confirmableReferences, lastShownAnswerId } from '../../resources/js/Components/Mida/confirmation.js';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const widget = readFileSync(join(root, 'resources/js/Components/Mida/MidaWidget.jsx'), 'utf8');
const inline = readFileSync(join(root, 'resources/js/Components/Mida/MidaInlinePanel.jsx'), 'utf8');

test('action references come from the server-rendered block only', () => {
    const block = 'Quer que adicione?\n\n**Ação por confirmar (M-AB12): Adicionar nota ao processo**\n- Nota: x\nNada foi alterado. Para executar, toque em «Confirmar» ou escreva «confirmo M-AB12».';
    assert.deepEqual(actionReferences(block), ['M-AB12']);
    assert.deepEqual(actionReferences('responda «confirmo M-ZZ99»'), []);
    assert.deepEqual(actionReferences(null), []);
});

test('LF-100947: buttons only for an answer the server persisted', () => {
    const block = '**Ação por confirmar (M-AB12): Adicionar nota ao processo**';
    assert.deepEqual(confirmableReferences({ id: 7, role: 'assistant', content: block }), ['M-AB12']);
    // The browser task's result bubble: text from external sites, built by the widget.
    assert.deepEqual(confirmableReferences({ id: 'b-1700000000000', role: 'assistant', content: block }), []);
    assert.deepEqual(confirmableReferences({ id: 'e-1', role: 'assistant', content: block }), []);
    assert.deepEqual(confirmableReferences({ id: 7, role: 'user', content: block }), []);
    assert.deepEqual(confirmableReferences(null), []);
    assert.match(widget, /i === messages\.length - 1 && !loading && confirmableReferences\(m\)\.map\(\(ref\) =>/);
    assert.doesNotMatch(widget, /actionReferences\(/);
});

test('the last shown answer is the newest assistant bubble with a server id', () => {
    assert.equal(lastShownAnswerId([{ id: 4, role: 'assistant' }, { id: 'u-1', role: 'user' }]), 4);
    assert.equal(lastShownAnswerId([{ id: 4, role: 'assistant' }, { id: 'e-1', role: 'assistant' }]), null);
    assert.equal(lastShownAnswerId([]), null);
});

test('both transports send the shown answer and the voice flag', () => {
    assert.match(widget, /const client = \{ shown_message_id: lastShownAnswerId\(messagesRef\.current\), voice: turnVoice \};/);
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

test('the voice flag belongs to its turn', () => {
    // Review r5 LOW-4: a dictation dropped while a turn loads cleared the flag
    // of the turn in flight. The turn reads and clears it once, up front.
    const send = widget.slice(widget.indexOf('const send = useCallback'), widget.indexOf('const sendStreaming = useCallback'));
    assert.match(send, /const turnVoice = lastInputVoiceRef\.current;\s*lastInputVoiceRef\.current = false;/);
    const afterRead = send.slice(send.indexOf('const turnVoice'));
    assert.equal((afterRead.match(/lastInputVoiceRef\.current/g) || []).length, 2, 'only the read and the clear');
    const streaming = widget.slice(widget.indexOf('const sendStreaming = useCallback'));
    assert.match(streaming, /conversationRef\.current \|\| Boolean\(client\?\.voice\)/);
});

test('a tap confirms by reference, as a typed message', () => {
    assert.match(widget, /onClick=\{\(\) => send\(`confirmo \$\{ref\}`\)\}/);
});
