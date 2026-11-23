// LF-100787 (follow-ups of LF-1759): after a refused submit, /equipa/criar
// scrolls to and focuses the first field in error (on a phone the «Cargo» error
// sits far above «Submeter»); Staff/Edit cards get 24 px padding below `sm`.
//
// Run: `node tests/js/staffFormPhoneFollowups.test.mjs`.
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { ERROR_SELECTOR, firstErrorTarget, scrollToErrorIfFirstIn, scrollToFirstError } from '../../resources/js/lib/scrollToFirstError.js';

const js = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..', 'resources/js');
let passed = 0, failed = 0;
async function test(name, fn) {
    try { await fn(); passed++; console.log('  ok -', name); }
    catch (e) { failed++; console.log('  FAIL -', name, '\n        ', e.message.split('\n')[0]); }
}

// Minimal stub DOM: elements know their tag, attributes and children; selectors
// are matched by small predicates (enough for ERROR_SELECTOR / focusable).
function el(tag, attrs = {}, children = []) {
    const node = { tag, attrs, children, parentElement: null, calls: [], id: attrs.id };
    children.forEach((c) => { c.parentElement = node; });
    node.matches = (sel) => matchSel(node, sel);
    node.querySelector = (sel) => walk(node).find((n) => n !== node && matchSel(n, sel)) ?? null;
    node.scrollIntoView = (o) => node.calls.push(['scroll', o]);
    node.focus = (o) => node.calls.push(['focus', o]);
    return node;
}
function walk(n) { return [n, ...n.children.flatMap(walk)]; }
function matchSel(n, sel) {
    const desc = sel.match(/^\[aria-describedby~="(.+)"\]$/);
    if (desc) return (n.attrs['aria-describedby'] ?? '').split(/\s+/).includes(desc[1]);
    if (sel === ERROR_SELECTOR) return n.attrs['aria-invalid'] === 'true' || (n.tag === 'p' && n.attrs['aria-live'] === 'polite');
    // FOCUSABLE
    if (n.attrs.disabled) return false;
    if (n.tag === 'input') return n.attrs.type !== 'hidden';
    return ['select', 'textarea', 'button'].includes(n.tag);
}
function scenario() {
    const roleBox = el('input', { type: 'checkbox' });
    const roleErr = el('p', { 'aria-live': 'polite' });
    const roleField = el('div', {}, [el('span'), el('div', {}, [roleBox]), roleErr]);
    const name = el('input', { type: 'text' });
    const email = el('input', { type: 'email', 'aria-invalid': 'true' });
    const form = el('form', {}, [el('div', {}, [roleField]), el('div', {}, [name, email]), el('button')]);
    return { form, roleField, roleErr, roleBox, email };
}

await test('first error in page order wins: the role message above the email field', () => {
    const { form, roleErr, roleBox } = scenario();
    const t = firstErrorTarget(form);
    assert.strictEqual(t.show, roleErr);
});
await test('a message focuses the first control of its own field', () => {
    const { form, roleField, roleErr } = scenario();
    const t = firstErrorTarget(form);
    // roleErr.parentElement is roleField; its first focusable is the checkbox
    assert.strictEqual(t.focus, roleField.querySelector('input'));
    assert.notStrictEqual(t.focus, null);
});
await test('TextInput shape: message in the label row, input outside its block, linked by aria-describedby', () => {
    // <div><div><label/></div><p id="name-error"/></div><input aria-describedby="name-error"/>
    const msg = el('p', { 'aria-live': 'polite', id: 'name-error' });
    const input = el('input', { type: 'text', 'aria-describedby': 'name-error' });
    const other = el('input', { type: 'text' });
    const form = el('form', {}, [el('div', {}, [el('div', {}, [el('div', {}, [el('label')]), msg]), input]), other]);
    msg.id = 'name-error';
    const t = firstErrorTarget(form);
    assert.strictEqual(t.show, msg); assert.strictEqual(t.focus, input);
});
await test('an aria-invalid input is shown and focused itself', () => {
    const email = el('input', { type: 'email', 'aria-invalid': 'true' });
    const form = el('form', {}, [el('input', { type: 'text' }), email]);
    const t = firstErrorTarget(form);
    assert.strictEqual(t.show, email); assert.strictEqual(t.focus, email);
});
await test('no error: nothing to do', () => {
    assert.strictEqual(firstErrorTarget(el('form', {}, [el('input', { type: 'text' })])), null);
    assert.strictEqual(firstErrorTarget(null), null);
});
function frames() {
    const q = [];
    return { win: { requestAnimationFrame: (f) => q.push(f), matchMedia: () => ({ matches: false }) }, step: () => { const f = q.shift(); f && f(); return !!f; }, pending: () => q.length };
}
await test('scrollToFirstError: never acts on the first frame (errors not rendered yet), then centres + focuses', () => {
    const { form, roleErr, roleBox } = scenario();
    const fr = frames();
    scrollToFirstError(form, fr.win);
    fr.step();
    assert.deepStrictEqual(roleErr.calls, [], 'acted on the first frame');
    fr.step();
    assert.deepStrictEqual(roleErr.calls, [['scroll', { block: 'center', behavior: 'smooth' }]]);
    assert.deepStrictEqual(roleBox.calls, [['focus', { preventScroll: true }]]);
    assert.strictEqual(fr.pending(), 0);
});
await test('errors that render a few frames late are still found; gives up after maxFrames', () => {
    const msg = el('p', { 'aria-live': 'polite' }); const box = el('input', { type: 'checkbox' });
    const field = el('div', {}, [box]);
    const form = el('form', {}, [field]);
    const fr = frames();
    scrollToFirstError(form, fr.win, 10);
    for (let i = 0; i < 4; i++) fr.step();           // React commits on frame 4
    field.children.push(msg); msg.parentElement = field;
    fr.step();
    assert.deepStrictEqual(box.calls, [['focus', { preventScroll: true }]]);
    const empty = frames(); scrollToFirstError(el('form'), empty.win, 3);
    let n = 0; while (empty.step()) n++;
    assert.strictEqual(n, 5, `frames used: ${n}`); // 2 to start + 3 retries
});
await test('scrollToErrorIfFirstIn: acts only when the first error is inside the container (LF-1773)', () => {
    // The WhatsApp question: a radio group marked aria-invalid, its buttons inside.
    const sim = el('button'); const group = el('div', { 'aria-invalid': 'true' }, [sim, el('button')]);
    const section = el('section', {}, [el('div', {}, [el('div'), group])]);
    const name = el('input', { type: 'text' });
    const form = el('form', {}, [el('div', {}, [name]), section]);
    let fr = frames();
    scrollToErrorIfFirstIn(form, section, fr.win); fr.step(); fr.step();
    assert.deepStrictEqual(group.calls, [['scroll', { block: 'center', behavior: 'smooth' }]]);
    assert.deepStrictEqual(sim.calls, [['focus', { preventScroll: true }]]);
    // A field above also in error: nothing changes (today's behaviour).
    const nameErr = el('input', { type: 'text', 'aria-invalid': 'true' });
    const sim2 = el('button'); const group2 = el('div', { 'aria-invalid': 'true' }, [sim2]);
    const section2 = el('section', {}, [el('div', {}, [group2])]);
    const form2 = el('form', {}, [el('div', {}, [nameErr]), section2]);
    fr = frames();
    scrollToErrorIfFirstIn(form2, section2, fr.win); fr.step(); fr.step();
    assert.deepStrictEqual(nameErr.calls, []);
    assert.deepStrictEqual(group2.calls, []);
    assert.deepStrictEqual(sim2.calls, []);
});
await test('reduced motion: no smooth scroll', () => {
    const { form, roleErr } = scenario();
    const fr = frames(); fr.win.matchMedia = () => ({ matches: true });
    scrollToFirstError(form, fr.win); fr.step(); fr.step();
    assert.strictEqual(roleErr.calls[0][1].behavior, 'auto');
});
await test('Staff/Create wires it into the store submit', () => {
    const src = readFileSync(resolve(js, 'Pages/Staff/Create.jsx'), 'utf8');
    assert.match(src, /import \{ scrollToFirstError \} from "@\/lib\/scrollToFirstError";/);
    const submit = src.slice(src.indexOf('const submit'), src.indexOf('const submit') + 400);
    assert.match(submit, /post\(route\("staff\.store"\)[\s\S]*onError: \(\) => scrollToFirstError\(form\)/);
});
await test('Staff/Edit cards: 24 px below sm, 40 px from sm (no bare p-10)', () => {
    const src = readFileSync(resolve(js, 'Pages/Staff/Edit.jsx'), 'utf8');
    const cards = [...src.matchAll(/className="([^"]*rounded-2xl[^"]*)"/g)].map((m) => m[1].split(/\s+/)).filter((l) => l.includes('bg-white') && l.some((c) => /^(sm:)?p-10$/.test(c)));
    assert.ok(cards.length >= 7, `cards: ${cards.length}`);
    for (const c of cards) assert.ok(c.includes('p-6') && c.includes('sm:p-10') && !c.includes('p-10'), c.join(' '));
});

console.log(`\n${passed} passed, ${failed} failed`);
if (failed > 0) process.exit(1);
