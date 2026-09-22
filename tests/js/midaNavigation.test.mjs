import assert from 'node:assert/strict';
import { navigationUrl } from '../../resources/js/Components/Mida/navigation.js';

const origin = 'https://lf.example';
assert.equal(navigationUrl({ url: '/comissoes?month=9&year=2026' }, origin), '/comissoes?month=9&year=2026');
for (const url of ['https://evil.example', '//evil.example', '/\\evil.example', 'javascript:alert(1)', '/\nevil.example']) {
    assert.equal(navigationUrl({ url }, origin), null);
}
assert.equal(navigationUrl(null, origin), null);
console.log('Mida navigation: local destinations accepted, unsafe URLs rejected.');
