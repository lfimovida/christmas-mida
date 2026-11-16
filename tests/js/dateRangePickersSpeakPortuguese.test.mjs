import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { dirname, join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * LF-100977 — auditoria Equipa (t42 16/11): o seletor de datas do painel
 * («01/11/2026 - 30/11/2026» em /painel/equipa e nos outros painéis) e o calendário
 * de /calendario usam o react-date-range sem `locale`; a biblioteca cai no enUS e
 * mostra «Sun Mon Tue…» e «November 2026» a toda a gente, seja qual for o browser.
 * O DateRangePicker mostra as datas editáveis como o botão (dd/MM/yyyy), para se poder
 * escrever 16/11/2026 (sem formato, a biblioteca mostrava «nov 1, 2026»).
 * Guarda: todo o ficheiro que DESENHA um <DateRange>/<Calendar>/<DateRangePicker>
 * do react-date-range passa `locale={pt}` (pt de date-fns/locale).
 */
const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const walk = (d) => readdirSync(d).flatMap((f) => { const p = join(d, f); return statSync(p).isDirectory() ? walk(p) : [p]; });
const files = walk(join(root, 'resources/js')).filter((p) => /\.(jsx|js|tsx)$/.test(p));

test('os calendários do react-date-range falam português', () => {
    let rendered = 0;
    for (const p of files) {
        const src = readFileSync(p, 'utf8');
        const m = src.match(/import\s*\{([^}]*)\}\s*from\s*["']react-date-range["']/);
        if (!m) continue;
        const names = m[1].split(',').map((s) => s.trim().split(/\s+as\s+/).pop()).filter(Boolean);
        for (const name of names) {
            const tags = [...src.matchAll(new RegExp(`<${name}\\b((?:=>|[^>])*)`, 'g'))];
            for (const t of tags) {
                rendered++;
                assert.match(t[1], /\blocale=\{pt\}/, `${relative(root, p)}: <${name}> sem locale={pt}`);
            }
            if (tags.length) assert.match(src, /import\s*\{[^}]*\bpt\b[^}]*\}\s*from\s*["']date-fns\/locale["']/, `${relative(root, p)}: falta import { pt } from "date-fns/locale"`);
        }
    }
    const drp = readFileSync(join(root, 'resources/js/Components/Dashboard/DateRangePicker.jsx'), 'utf8');
    assert.match(drp, /dateDisplayFormat="dd\/MM\/yyyy"/, 'o seletor dos painéis mostra dd/MM/yyyy');
    assert.ok(rendered >= 2, `esperava pelo menos 2 calendários desenhados, encontrei ${rendered}`);
});
