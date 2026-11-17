// LF-1506 (revisão) — o Coordenador Nacional muda o cargo pelo campo da ficha
// (canEditRole), mas o histórico de cargos fica só de leitura
// (canManageRoleHistory, a mesma regra das rotas staff.role-history.*:
// StaffController::roleHistoryRefusal). O lado do servidor está em
// tests/Feature/NationalCoordinatorRoleChangeTest.php.
//
// Run: `node tests/js/staffRoleHistoryLock.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const src = readFileSync(resolve(root, 'resources/js/Pages/Staff/Edit.jsx'), 'utf8');

test('a página recebe canManageRoleHistory e passa-o ao bloco do cargo', () => {
    assert.match(src, /export default function Edit\(\{[^}]*canManageRoleHistory = true[^}]*\}\)/);
    assert.match(src, /canManageRoleHistory=\{canManageRoleHistory\}/);
});

test('o histórico fica só de leitura quando o servidor o recusa, mesmo com o campo do cargo aberto', () => {
    assert.match(src, /<RoleHistorySection [^>]*readOnly=\{roleLocked \|\| !canManageRoleHistory\}/);
});
