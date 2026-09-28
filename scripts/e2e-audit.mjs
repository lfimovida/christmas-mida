#!/usr/bin/env node
/**
 * Auditoria da suite E2E (LF-100370) — chumba construções que enfraquecem
 * testes. Corre ANTES da suite (npm run e2e:audit; workflow nocturno).
 *
 * Proibido em e2e/regression/** e e2e/smoke/** (ficheiros .ts):
 *   1. expect.soft(...)            — só com `// @audit-soft-allowed: <razão>` na linha ou na anterior
 *   2. `|| true`                   — OR que passa sempre
 *   3. expect(true)                — afirmação de um literal
 *   4. return antecipado            — `return;` solto ou `if (…) return` (salta as afirmações)
 *   5. heading .first() sem filtro — `locator('h1, h2').first()` / `getByRole('heading').first()`
 *      sem `visible=true` na mesma linha
 *   6. test.only / describe.only
 *   7. page.waitForTimeout(...)    — esperas cegas; esperar por um estado
 *   8. conta de teste escrita no código (dev+N@…) — credenciais só por ambiente
 *   9. escrita fora de e2e/regression/write/ — 'POST'/'PUT'/'PATCH'/'DELETE' ou
 *      setInputFiles num teste do lado só-leitura (DEV). Excepção: o site
 *      público (e2e/regression/public/), onde simular no DEV foi autorizado.
 *      A fixture também bloqueia estes pedidos em runtime; esta regra apanha-os
 *      antes de correr.
 *
 * Excepção: `// @audit-allowed: <razão>` na linha ou na anterior (qualquer
 * regra excepto 6 e 8).
 */
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';

const DIRS = ['e2e/regression', 'e2e/smoke'];

function walk(dir) {
  const out = [];
  for (const entry of readdirSync(dir)) {
    const full = join(dir, entry);
    if (statSync(full).isDirectory()) out.push(...walk(full));
    else if (entry.endsWith('.ts')) out.push(full);
  }
  return out;
}

const RULES = [
  { id: 'expect.soft', re: /expect\.soft\(/, allow: /@audit-soft-allowed/ },
  { id: '|| true', re: /\|\|\s*true\b/ },
  { id: 'expect(true)', re: /expect\s*\(\s*true\s*\)/ },
  { id: 'return antecipado', re: /^\s*return\s*;|\bif\s*\(.*\)\s*(\{\s*)?return\b/ },
  {
    id: 'heading .first() sem visible=true',
    re: /(locator\(\s*['"]h[1-6](\s*,\s*h[1-6])*['"]\s*\)|getByRole\(\s*['"]heading['"][^)]*\))\s*\.first\(\)/,
    unless: /visible=true/,
  },
  { id: '.only', re: /\b(test|describe)\.only\(|test\.describe\.only\(/, strict: true },
  { id: 'waitForTimeout', re: /\.waitForTimeout\(/ },
  { id: 'conta de teste no código', re: /(dev|e2e)\+\w+@/, strict: true },
  {
    id: 'escrita fora de regression/write',
    re: /['"](POST|PUT|PATCH|DELETE)['"]|setInputFiles\(/,
    strict: true,
    onlyOutside: [/e2e\/regression\/write\//, /e2e\/regression\/public\//],
  },
];

let total = 0;
const byRule = {};
for (const dir of DIRS) {
  for (const file of walk(dir)) {
    const lines = readFileSync(file, 'utf-8').split('\n');
    const issues = [];
    lines.forEach((line, i) => {
      const trimmed = line.trim();
      if (trimmed.startsWith('//') || trimmed.startsWith('*')) return;
      const context = `${lines[i - 1] ?? ''}\n${line}`;
      for (const rule of RULES) {
        if (rule.onlyOutside && rule.onlyOutside.some((re) => re.test(file))) continue;
        if (!rule.re.test(line)) continue;
        if (rule.unless && rule.unless.test(line)) continue;
        if (!rule.strict && /@audit-allowed/.test(context)) continue;
        if (rule.allow && rule.allow.test(context)) continue;
        issues.push({ line: i + 1, rule: rule.id, code: trimmed });
      }
    });
    if (issues.length) {
      console.log(`\n${relative(process.cwd(), file)}:`);
      for (const it of issues) {
        console.log(`  L${it.line}  [${it.rule}]  ${it.code.slice(0, 110)}`);
        byRule[it.rule] = (byRule[it.rule] ?? 0) + 1;
        total++;
      }
    }
  }
}

console.log('\n--- Auditoria E2E ---');
for (const [rule, n] of Object.entries(byRule)) console.log(`  ${String(n).padStart(4)}  ${rule}`);
console.log(`  ${String(total).padStart(4)}  TOTAL`);
if (total > 0) {
  console.log(
    `\n✗ ${total} construção(ões) proibida(s). Corrige, ou anota com // @audit-allowed: <razão> (ver e2e/README.md).`,
  );
  process.exit(1);
}
console.log('\n✓ Auditoria limpa.');
