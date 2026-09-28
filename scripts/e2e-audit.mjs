#!/usr/bin/env node
/**
 * Auditoria da suite E2E (LF-100370) — chumba construções que enfraquecem
 * testes ou que escrevem onde não devem. Corre ANTES da suite
 * (npm run e2e:audit; workflow nocturno).
 *
 * Âmbito: e2e/regression, e2e/smoke, e2e/helpers, e2e/fixtures e
 * e2e/auth.setup.ts (revisão A do #425, M3: um helper de escrita chamado de um
 * teste só-leitura também tem de ser visto).
 *
 * Regras de SEGURANÇA — todos os ficheiros:
 *   soft           `.soft(` (expect.soft ou aliases) e `= expect;` (alias)
 *   or-true        `|| true`
 *   only           test.only / describe.only
 *   conta          conta de teste escrita no código (dev+N@ / e2e+x@)
 *   escrita        método de escrita ('post'/'PUT'/…, `.post(`, `method: 'delete'`,
 *                  setInputFiles) fora das zonas de escrita
 *   side           `side:` em test.use — o lado é do projecto
 *   import-escrita import de helpers/write/ fora de regression/write/
 *   contexto       browser.newContext( fora de regression/write/, helpers/write/
 *                  e session.helper.ts — um contexto novo herda a sessão do
 *                  papel e escapa à guarda só-leitura (revisão C, M1)
 * Regras dos TESTES — ficheiros *.spec.ts:
 *   return         return no corpo do teste (também `if (…)` + `return` na
 *                  linha seguinte ou dentro de um bloco if/else/for)
 *   skip           test.skip sem condição E razão (`test.skip(cond, 'razão')`)
 *   literal        expect(<literal>) — true, 1, 'x', null…
 *   catch          expect(…) com .catch( — afirmação engolida
 *   heading        locator('h1…').first() / getByRole('heading').first() sem visible=true
 *   timeout        page.waitForTimeout(…)
 *   fixme          test.fixme — não corre, por isso nunca avisa que um defeito
 *                  foi corrigido; um defeito conhecido é `test.fail` (revisão B, F1)
 *
 * Zonas de escrita: e2e/regression/write/, e2e/helpers/write/,
 * e2e/regression/public/ (simular no DEV foi autorizado) e a própria guarda
 * (e2e/helpers/read-guard.ts).
 *
 * Excepção pontual: `// @audit-allowed: <razão>` na linha ou na anterior
 * (não vale para only, conta, escrita, side, import-escrita).
 */
import { readFileSync, readdirSync, statSync, existsSync } from 'node:fs';
import { join, relative } from 'node:path';

const ROOTS = ['e2e/regression', 'e2e/smoke', 'e2e/helpers', 'e2e/fixtures', 'e2e/auth.setup.ts'];
const WRITE_ZONES = [
  /e2e\/regression\/write\//,
  /e2e\/helpers\/write\//,
  /e2e\/regression\/public\//,
  /e2e\/helpers\/read-guard\.ts$/,
];

function walk(p) {
  if (!existsSync(p)) return [];
  if (statSync(p).isFile()) return p.endsWith('.ts') ? [p] : [];
  return readdirSync(p).flatMap((e) => walk(join(p, e)));
}

const SAFETY = [
  { id: 'soft', re: /\.soft\(|=\s*expect\s*;/, allowTag: /@audit-soft-allowed|@audit-allowed/ },
  { id: 'or-true', re: /\|\|\s*true\b/, allowTag: /@audit-allowed/ },
  { id: 'only', re: /\b(test|describe)\.only\(|test\.describe\.only\(/ },
  // env.ts guarda o email-alvo do teste de arquivo como PIN de identidade
  // (não é credencial): é o único sítio onde um e2e+… pode estar no código.
  { id: 'conta', re: /\b(dev|e2e)\+\w+@/, skipIn: [/e2e\/helpers\/env\.ts$/] },
  {
    id: 'contexto',
    re: /\bnewContext\(/,
    skipIn: [/e2e\/regression\/write\//, /e2e\/helpers\/write\//, /e2e\/helpers\/session\.helper\.ts$/],
  },
  {
    id: 'escrita',
    re: /['"`](post|put|patch|delete)['"`]|method\s*:\s*['"`](post|put|patch|delete)|\brequest\.(post|put|patch|delete|fetch)\(|\.(post|put|patch)\(\s*['"`/]|setInputFiles\(/i,
    skipIn: WRITE_ZONES,
  },
  { id: 'side', re: /\bside\s*:\s*['"`]/, skipIn: [/playwright\.config\.ts$/] },
  {
    id: 'import-escrita',
    re: /from\s+['"][^'"]*helpers\/write\//,
    skipIn: [/e2e\/regression\/write\//, /e2e\/helpers\/write\//],
  },
];

const SPEC = [
  { id: 'skip', re: /test\.skip\((?!\s*[^,()]+(\([^)]*\))?[^,]*,\s*['"`])/, allowTag: /@audit-allowed/, joinNext: 3 },
  {
    id: 'literal',
    re: /expect\s*\(\s*(true|false|null|undefined|-?\d+(\.\d+)?|'[^']*'|"[^"]*"|`[^`]*`)\s*[,)]/,
    allowTag: /@audit-allowed/,
  },
  { id: 'catch', re: /expect\(.*\.catch\(/, allowTag: /@audit-allowed/ },
  {
    id: 'heading',
    re: /(locator\(\s*['"]h[1-6](\s*,\s*h[1-6])*['"]\s*\)|getByRole\(\s*['"]heading['"][^)]*\))\s*\.first\(\)/,
    unless: /visible=true/,
    allowTag: /@audit-allowed/,
  },
  { id: 'timeout', re: /\.waitForTimeout\(/, allowTag: /@audit-allowed/ },
  { id: 'fixme', re: /\btest\.fixme\(/, allowTag: /@audit-allowed/ },
];

/** Linhas com `return` no corpo de um teste (fora de funções aninhadas). */
function earlyReturns(lines) {
  const hits = [];
  // pilha de frames: { kind: 'test' | 'fn' | 'block' }
  const stack = [];
  // test(…) cujo corpo ainda não abriu (argumentos partidos em várias linhas).
  let pendingTest = false;
  lines.forEach((raw, i) => {
    const line = raw.replace(/\/\/.*$/, '').replace(/(['"`])(?:\\.|(?!\1).)*\1/g, '""');
    const inTest = () => {
      for (let k = stack.length - 1; k >= 0; k--) {
        if (stack[k].kind === 'fn') return false;
        if (stack[k].kind === 'test') return true;
      }
      return false;
    };
    const isTestStart = pendingTest || /\b(test|setup)(\.(fixme|skip|only|serial))?\s*\(\s*""/.test(line);
    let testOpened = false;
    let flagged = false;
    // Percorre chavetas e `return` pela ordem em que aparecem na linha.
    const tokens = /[{}]|\breturn\b/g;
    for (let m = tokens.exec(line); m; m = tokens.exec(line)) {
      if (m[0] === 'return') {
        if (!flagged && inTest()) {
          hits.push(i + 1);
          flagged = true;
        }
      } else if (m[0] === '{') {
        const before = line.slice(0, m.index);
        let kind = 'block';
        // O corpo do teste é a 1.ª chaveta depois de `=>` na linha do test(…).
        if (isTestStart && !testOpened && /=>\s*$/.test(before)) {
          kind = 'test';
          testOpened = true;
        } else if (
          /=>\s*$|function\b[^{]*$|\)\s*$/.test(before) &&
          !/^\s*(if|else|for|while|switch|try|catch)\b|\b(if|for|while|switch|catch)\s*\([^{]*\)\s*$/.test(before)
        ) {
          kind = 'fn';
        }
        if (/\b(else|try|finally)\s*$/.test(before)) kind = 'block';
        stack.push({ kind });
      } else {
        stack.pop();
      }
    }
    pendingTest = isTestStart && !testOpened;
  });
  return hits;
}

let total = 0;
const byRule = {};
const report = (file, line, rule, code) => {
  (report.files[file] ??= []).push(`  L${line}  [${rule}]  ${code.slice(0, 110)}`);
  byRule[rule] = (byRule[rule] ?? 0) + 1;
  total++;
};
report.files = {};

for (const file of ROOTS.flatMap(walk)) {
  const lines = readFileSync(file, 'utf-8').split('\n');
  const isSpec = file.endsWith('.spec.ts');
  lines.forEach((line, i) => {
    const trimmed = line.trim();
    if (trimmed.startsWith('//') || trimmed.startsWith('*')) return;
    const context = `${lines[i - 1] ?? ''}\n${line}`;
    for (const rule of isSpec ? [...SAFETY, ...SPEC] : SAFETY) {
      if (rule.skipIn && rule.skipIn.some((re) => re.test(file))) continue;
      // Chamadas partidas em várias linhas (prettier): junta as seguintes.
      const text = rule.joinNext
        ? lines
            .slice(i, i + 1 + rule.joinNext)
            .map((l) => l.trim())
            .join(' ')
        : line;
      if (!rule.re.test(text) || (rule.joinNext && !rule.re.test(line) && !/test\.skip\(\s*$/.test(line))) continue;
      if (rule.unless && rule.unless.test(line)) continue;
      if (rule.allowTag && rule.allowTag.test(context)) continue;
      report(file, i + 1, rule.id, trimmed);
    }
  });
  if (isSpec) {
    for (const n of earlyReturns(lines)) {
      if (/@audit-allowed/.test(`${lines[n - 2] ?? ''}\n${lines[n - 1]}`)) continue;
      report(file, n, 'return', lines[n - 1].trim());
    }
  }
}

for (const [file, issues] of Object.entries(report.files)) {
  console.log(`\n${relative(process.cwd(), file)}:`);
  for (const it of issues) console.log(it);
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
