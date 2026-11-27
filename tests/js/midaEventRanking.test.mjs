// LF-1737 (André 27/11): live ranking always on screen during a game; «Quem respondeu?» before any point.
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { rankingView, nextScoreboard } from "../../resources/js/Components/Mida/Event/eventChecklist.js";

const read = (p) => readFileSync(new URL(`../../${p}`, import.meta.url), "utf8");

test("during a game the ranking shows from the start, empty = «Ainda sem pontos»", () => {
    assert.equal(rankingView({ scoreboard: null, playing: false }), null);
    assert.deepEqual(rankingView({ playing: true, gameLabel: "Quizz de Natal" }), { title: "Ranking · Quizz de Natal", rows: [], more: 0, empty: true });
});

test("each score updates it, top first", () => {
    let board = nextScoreboard(null, { game: "Quizz de Natal", scores: [{ name: "Rui", points: 1 }] });
    board = nextScoreboard(board, { game: "Quizz de Natal", scores: [{ name: "Ana", points: 2 }] });
    const v = rankingView({ scoreboard: board, playing: true, gameLabel: "Quizz de Natal" });
    assert.deepEqual(v.rows.map((r) => r.name), ["Ana", "Rui"]);
    assert.equal(v.empty, false);
    // outside a game, a board with points still shows (as before)
    assert.ok(rankingView({ scoreboard: board, playing: false }));
});

test("the page renders the ranking through rankingView, the button sets the game", () => {
    const page = read("resources/js/Pages/Mida/Evento.jsx");
    assert.match(page, /rankingView\(\{ scoreboard, playing: playing && playingGame\?\.scored !== false, gameLabel: playingGame\?\.label \|\| "" \}\)/);
    assert.match(page, /setPlaying\(true\);\s*setPlayingGame\(game\);/);
    assert.match(page, /data-testid="event-ranking-empty"/);
});

test("the prompt: no point and no next question until she knows who answered", () => {
    const games = read("app/Support/MidaEventGames.php");
    assert.match(games, /SEM dizer o nome \(ou a equipa\): ainda NÃO diga se acertou, NÃO dê pontos e NÃO passe à pergunta seguinte — pergunte só «Quem respondeu\?» e espere pelo nome; nunca dê pontos a ninguém sem nome/);
});
