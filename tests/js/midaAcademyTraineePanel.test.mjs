// LF-1511: o formando fala com a Mida no separador «Mida» da Área do Formando,
// mesmo sem o Trainee em «Quem vê a Mida». O servidor decide
// (MidaAccess::academyForUser → prop `midaAcademy` da página); o painel só tem
// de abrir com essa prop OU com `midaEnabled`, e com nenhuma das duas fechar.
//
//   node --test tests/js/midaAcademyTraineePanel.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const inline = readFileSync(join(root, 'resources/js/Components/Mida/MidaInlinePanel.jsx'), 'utf8');
const formacao = readFileSync(join(root, 'resources/js/Pages/Academy/Trainee/Formacao.jsx'), 'utf8');

test('the training page passes the academy door to the inline panel', () => {
    assert.match(formacao, /midaAcademy = false \}\) \{/);
    assert.match(formacao, /<MidaInlinePanel context=\{midaContext\} academyOpen=\{midaAcademy\} \/>/);
});

test('the inline panel opens on midaEnabled OR the academy door, closed by default', () => {
    assert.match(inline, /export default function MidaInlinePanel\(\{ context = null, academyOpen = false \}\)/);
    assert.match(inline, /if \(!midaEnabled && !academyOpen\) \{/);
    // The avatar stays a capability on top of visibility: the door never grants the 3D.
    assert.match(inline, /static=\{!midaAvatar\}/);
});
