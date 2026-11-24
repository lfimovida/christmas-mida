import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { dirname, join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * LF-100983 — auditoria Admin (t42 16/11): o CheckboxInput mostra `labelName ?? name` ao
 * lado da caixa. Em Admin › Definições gerais os 5 checkboxes passavam a CHAVE do campo
 * (`cc_upload_mandatory_funding`, `life_quote_itp60`, …) como `name` sem `labelName`: o
 * ecrã mostrava o identificador cru ao lado do título verdadeiro e, a 390 px, empurrava
 * o título para fora do ecrã (até x=467).
 * Guarda: nenhum <CheckboxInput> passa um `name` com cara de chave (snake_case/ponto ou
 * uma variável `{key}`) sem `labelName`.
 */
const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const walk = (d) => readdirSync(d).flatMap((f) => { const p = join(d, f); return statSync(p).isDirectory() ? walk(p) : [p]; });
const files = walk(join(root, 'resources/js')).filter((p) => /\.(jsx|js)$/.test(p));

test('nenhum CheckboxInput mostra a chave crua do campo', () => {
    const bad = []; let seen = 0;
    for (const p of files) {
        const src = readFileSync(p, 'utf8');
        for (const m of src.matchAll(/<CheckboxInput\b((?:=>|[^>])*)/g)) {
            seen++;
            const props = m[1];
            if (/\blabelName=/.test(props)) continue;
            const s = props.match(/\bname="([^"]*)"/);
            const v = props.match(/\bname=\{\s*([A-Za-z_$][\w$]*)\s*\}/);
            if ((s && /^[a-z0-9]+(?:[_.][a-z0-9]+)+$/.test(s[1])) || (v && /^(key|field|name|k)$/.test(v[1]))) {
                bad.push(`${relative(root, p)}: name=${s ? `"${s[1]}"` : `{${v[1]}}`}`);
            }
        }
    }
    assert.ok(seen > 20, `esperava muitos CheckboxInput, encontrei ${seen}`);
    assert.deepEqual(bad, [], `CheckboxInput sem labelName mostraria a chave:\n${bad.join('\n')}`);
});
