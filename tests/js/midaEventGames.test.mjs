// LF-1737 — os jogos no palco do evento: os botões vêm da lista do servidor
// (MidaEventGames) e o quadro de pontuação é o último que update_score mandou.
//
//   node --test tests/js/midaEventGames.test.mjs
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadModule } from './renderPage.mjs';

const { gameButtons, nextScoreboard, GAMES } = await loadModule('Components/Mida/Event/eventChecklist.js');

test('the buttons are the server list, or the old ones when it is missing or empty', () => {
    const list = [{ key: 'quiz', label: 'Quiz do Francisco', message: 'Vamos jogar «Quiz do Francisco»!' }];
    assert.deepEqual(gameButtons(list), [{ ...list[0], timer: 0, scored: true, closing: '', bareAnswers: true }]);
    assert.deepEqual(gameButtons(null), GAMES);
    assert.deepEqual(gameButtons([]), GAMES);
    assert.deepEqual(gameButtons([{ key: 'x', label: '  ', message: 'm' }]), GAMES);
});

test('a scoreboard replaces the previous one, sorted by points', () => {
    const first = nextScoreboard(null, { game: 'Quiz', scores: [{ name: 'Ana', points: 1 }] });
    assert.deepEqual(first, { game: 'Quiz', scores: [{ name: 'Ana', points: 1 }] });
    const second = nextScoreboard(first, { game: 'Quiz', scores: [{ name: 'Ana', points: 1 }, { name: ' Rui ', points: 3 }] });
    assert.deepEqual(second, { game: 'Quiz', scores: [{ name: 'Rui', points: 3 }, { name: 'Ana', points: 1 }] });
});

test('a partial update in the same game keeps the others; a new game starts a new board', () => {
    const board = { game: 'Quiz', scores: [{ name: 'Ana', points: 1 }, { name: 'Rui', points: 1 }] };
    assert.deepEqual(nextScoreboard(board, { game: 'quiz', scores: [{ name: 'rui', points: 2 }] }),
        { game: 'quiz', scores: [{ name: 'rui', points: 2 }, { name: 'Ana', points: 1 }] });
    assert.deepEqual(nextScoreboard(board, { game: 'Adivinha quem', scores: [{ name: 'Eva', points: 1 }] }),
        { game: 'Adivinha quem', scores: [{ name: 'Eva', points: 1 }] });
});

test('an invalid scoreboard keeps the previous one', () => {
    const board = { game: 'Quiz', scores: [{ name: 'Ana', points: 1 }] };
    assert.equal(nextScoreboard(board, null), board);
    assert.equal(nextScoreboard(board, { scores: 'x' }), board);
    assert.equal(nextScoreboard(board, { scores: [{ name: '', points: 2 }, { name: 'Zé', points: 'muitos' }] }), board);
});

const { controlForKey, GAME_CONTROLS } = await loadModule('Components/Mida/Event/eventChecklist.js');

test('the presenter keys drive the game, never while typing', () => {
    assert.equal(controlForKey({ key: 'ArrowRight', target: { tagName: 'BODY' } })?.key, 'next');
    assert.equal(controlForKey({ key: 'B', target: { tagName: 'DIV' } })?.key, 'stop');
    assert.equal(controlForKey({ key: 'p', target: {} })?.key, 'score');
    assert.equal(controlForKey({ key: 'b', target: { tagName: 'INPUT' } }), null);
    assert.equal(controlForKey({ key: 'ArrowRight', ctrlKey: true, target: {} }), null);
    assert.equal(controlForKey({ key: 'x', target: {} }), null);
    assert.deepEqual(GAME_CONTROLS.map((c) => c.key), ['next', 'score', 'stop']);
});

const { visibleScores, SCOREBOARD_ROWS } = await loadModule('Components/Mida/Event/eventChecklist.js');

test('the stage shows at most 8 rows and says how many are left out', () => {
    const rows = Array.from({ length: 13 }, (_, i) => ({ name: `P${i}`, points: 13 - i }));
    assert.equal(SCOREBOARD_ROWS, 8);
    const { shown, more } = visibleScores(rows);
    assert.equal(shown.length, 8);
    assert.equal(shown[0].name, 'P0');
    assert.equal(more, 5);
    assert.deepEqual(visibleScores(rows.slice(0, 3)), { shown: rows.slice(0, 3), more: 0 });
    assert.deepEqual(visibleScores(null), { shown: [], more: 0 });
});
