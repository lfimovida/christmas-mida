// Review of #347 (MEDIUM 4 + MEDIUM 5) — the seam between the server's decision
// and the browser.
//
// `midaNavigation.test.mjs` proves the pure URL rule, and the PHP side proves the
// action is computed and shipped on both transports. Nothing proved the WIDGET
// reads it: deleting `navigation` from the JSON body and from the SSE `done`
// left 121 PHP tests green, and deleting the `navigate(...)` calls here would
// leave every JS test green too. There is no DOM harness in this repo, so this
// test reads the component source and asserts the wiring the pure tests cannot
// see:
//
//   1. the JSON path navigates with what the reply carried (`assistant.navigation`);
//   2. the SSE path captures `data.navigation` on `done` and navigates after the
//      stream drains — not mid-stream, when the answer may still be replaced;
//   3. navigation only ever goes through `navigationUrl()` + `router.visit()`;
//   4. Tier 2 speech: when the server replaced the answer (a refused navigation,
//      above all), the queue is dropped and the SERVER's text is spoken. Before
//      this fix `done` only spoke the un-spoken tail of the MODEL's text, so the
//      user heard «Vou abrir os processos de crédito para si» and only READ the
//      refusal. A rewritten bubble is recoverable; speech is not.
//
//   node --test tests/js/midaWidgetNavigationWiring.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const src = readFileSync(join(root, 'resources/js/Components/Mida/MidaWidget.jsx'), 'utf8');

test('navigation is resolved by navigationUrl() and performed by router.visit()', () => {
    assert.match(src, /import\s*\{\s*navigationUrl\s*\}\s*from\s*["']\.\/navigation\.js["']/);
    assert.match(src, /const url = navigationUrl\(action, window\.location\.origin\);/);
    assert.match(src, /if \(!url\) return;/);
    assert.match(src, /router\.visit\(url,/);
    // The only visit in the file is the guarded one.
    assert.equal((src.match(/router\.visit\(url/g) || []).length, 1);
    assert.equal((src.match(/^\s*router\.visit\(/gm) || []).length, 1);
});

test('the JSON path navigates with the action the reply carried', () => {
    assert.match(src, /navigate\(assistant\?\.navigation\)/);
});

test('the SSE path reads data.navigation on done and navigates after the stream drains', () => {
    assert.match(src, /navigation = data\.navigation \?\? null;/);

    // The visit happens after the read loop, not inside handle() — while the
    // answer may still be replaced. Asserted by POSITION rather than by the
    // exact neighbouring line, so that a guard added between the two (the
    // LF-100276 generation check) does not read as a regression.
    const stream = src.slice(src.indexOf('const sendStreaming = useCallback'), src.indexOf('const onTranscript = '));
    const handle = stream.slice(stream.indexOf('const handle = (evt, dataText) => {'), stream.indexOf('// eslint-disable-next-line no-constant-condition'));
    assert.ok(handle.length > 0, 'handle() não foi encontrado');
    assert.doesNotMatch(handle, /navigate\(/, 'handle() must not navigate mid-stream');

    const drainEnd = stream.indexOf('lastInputVoiceRef.current = false;');
    const visit = stream.indexOf('navigate(navigation);');
    assert.ok(drainEnd !== -1 && visit > drainEnd, 'navigate(navigation) must follow the drain loop');
});

test('Tier 2 speaks the server correction instead of the queued tail', () => {
    // The streamed text has to be kept before `full` is overwritten, or there is
    // nothing to compare the server's content against.
    assert.match(src, /const streamed = full;\s*\n\s*if \(data\.content\) full = data\.content;/);
    assert.match(src, /if \(full !== streamed\) voiceRef\.current\?\.speak\?\.\(full\);/);
    assert.match(src, /else if \(pending\.trim\(\)\) voiceRef\.current\?\.speakNext\?\.\(pending\);/);
    // The old, unconditional "speak only the tail" is gone.
    assert.doesNotMatch(src, /if \(wantSpoken && speech && pending\.trim\(\)\) voiceRef/);
});

test('Tier 1 still speaks the final, corrected answer in one go', () => {
    assert.match(src, /if \(wantSpoken && !speech\) voiceRef\.current\?\.speak\?\.\(full\);/);
});
