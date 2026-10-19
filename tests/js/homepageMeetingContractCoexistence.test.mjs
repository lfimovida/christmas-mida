import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const read = (file) => readFileSync(new URL('../../' + file, import.meta.url), 'utf8');
const keys = (text) => [...text.matchAll(/^\s*'([^']+)'\s*=>/gm)].map((match) => match[1]);

test('homepage route keys keep the same order in middleware, route tests and role fixtures', () => {
    const middleware = read('app/Http/Middleware/HandleInertiaRequests.php').split("'routeAccess' =>")[1].split(']),')[0];
    const routeMap = read('tests/Feature/HomepageCardRouteCoherenceTest.php').split('private const ROUTE_FOR = [')[1].split('];')[0];
    const expected = keys(middleware);
    assert.deepEqual(keys(routeMap), expected);
    for (const role of Object.values(JSON.parse(read('tests/fixtures/homepage_role_cards.json')).roles)) {
        assert.deepEqual(Object.keys(role.routeAccess), expected);
    }
    assert.ok(expected.includes('midaMeetings'));
    assert.ok(expected.includes('midaMeetingFinance'));
    // #588 (meetings + their finance surface) and #604 (my contract) each keep
    // their own guard, in this order, at the end of routeAccess.
    assert.deepEqual(expected.slice(-3), ['midaMeetings', 'midaMeetingFinance', 'myContract']);
});
