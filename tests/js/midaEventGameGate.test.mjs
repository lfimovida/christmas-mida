// LF-1737 prod 27/11: «she starts answering without being called after a while» = a game button left
// her answering every phrase until «Parar»; plus Aleksandra's two items (data) and the countdown.
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { GAME_ANSWER_WINDOW_MS, formatCountdown, gameAwaitsAnswer, gameButtons, gameEnded, routeTranscript } from "../../resources/js/Components/Mida/Event/eventChecklist.js";

const read = (p) => readFileSync(new URL(`../../${p}`, import.meta.url), "utf8");
const asked = "Muito bem, Ana, mais 1 ponto! Próxima: que peixe é o prato da consoada?";

test("during a game, a phrase without «Mida» counts only while she waits for an answer", () => {
    assert.equal(gameAwaitsAnswer({ playing: true, speaking: false, answer: asked, sinceEndMs: 3000 }), true);
    // the room chatting long after her question, while she speaks, after a line with no question, or outside a game
    assert.equal(gameAwaitsAnswer({ playing: true, speaking: false, answer: asked, sinceEndMs: GAME_ANSWER_WINDOW_MS + 1 }), false);
    assert.equal(gameAwaitsAnswer({ playing: true, speaking: true, answer: asked, sinceEndMs: 0 }), false);
    assert.equal(gameAwaitsAnswer({ playing: true, speaking: false, answer: "Obrigada a todos! Feliz Natal!", sinceEndMs: 1000 }), false);
    assert.equal(gameAwaitsAnswer({ playing: false, speaking: false, answer: asked, sinceEndMs: 1000 }), false);
    // the options read after the question still count as a question
    assert.equal(gameAwaitsAnswer({ playing: true, answer: "Em que país nasceu a árvore? Opções: Alemanha, Itália ou Portugal.", sinceEndMs: 500 }), true);
    // so the routing: chatter after the window needs her name again
    assert.equal(routeTranscript("e depois fomos ao Porto", { playing: false }).action, "ignore");
});

test("the page routes and barges in through gameOpen(), not the bare playing flag", () => {
    const page = read("resources/js/Pages/Mida/Evento.jsx");
    assert.match(page, /routeTranscript\(text, \{ playing: gameOpen\(\), \.\.\.micRule\(\) \}\)/);
    assert.match(page, /mayBargeIn\(partial, \{ playing: gameOpen\(\), \.\.\.micRule\(\) \}\)/);
    assert.doesNotMatch(page, /routeTranscript\(text, \{ playing: playingRef\.current \}\)/);
    assert.match(page, /gameEnded\(answer, playingGame\.closing\)\) setPlaying\(false\)/);
});

test("the game ends on its closing line", () => {
    assert.equal(gameEnded("Parabéns à Ana! Obrigada a todos! Feliz Natal da parte da Mida!", "Obrigada a todos! Feliz Natal da parte da Mida!"), true);
    assert.equal(gameEnded("Próxima pergunta!", "Obrigada a todos! Feliz Natal da parte da Mida!"), false);
    assert.equal(gameEnded("qualquer coisa", ""), false);
});

test("buttons carry timer, scored and closing; countdown format", () => {
    const [b] = gameButtons([{ key: "v", label: "Vendam-me isto!", message: "m", timer: 180, scored: true, closing: "c" }]);
    assert.deepEqual(b, { key: "v", label: "Vendam-me isto!", message: "m", timer: 180, scored: true, closing: "c", bareAnswers: true });
    assert.equal(gameButtons([{ key: "v", label: "V", message: "m", bare_answers: false }])[0].bareAnswers, false);
    assert.equal(gameButtons([{ key: "p", label: "P", message: "m", scored: false }])[0].scored, false);
    assert.equal(formatCountdown(180000), "03:00");
    assert.equal(formatCountdown(59001), "01:00");
    assert.equal(formatCountdown(-5), "00:00");
});

test("Aleksandra's items are data: «Vendam-me isto!» (3 min, the 7 products) and «Momento dos presentes»", () => {
    const games = JSON.parse(read("resources/mida/event-games.json")).games;
    assert.deepEqual(games.map((g) => g.key).slice(0, 1), ["quiz"]);
    const sell = games.find((g) => g.key === "vendam-me-isto");
    assert.equal(sell.timer, 180);
    for (const p of ["Dior com aroma a bacalhau", "mensalidade e contrato de fidelização", "meia inteligente", "neve em spray", "inventa desculpas", "Serra de Monchique", "sardinhas assadas"]) {
        assert.ok(sell.rules.includes(p), p);
    }
    assert.match(sell.rules, /3 equipas/);
    const gifts = games.find((g) => g.key === "presentes");
    assert.equal(gifts.points, 0);
    assert.match(gifts.message, /Pai Natal secreto/);
    assert.match(gifts.message, /presente mais criativo/);
});

test("t73/t75: the gate is closed while the prep countdown runs and in a game without bare answers", () => {
    const open = { playing: true, speaking: false, answer: "Estão prontos?", sinceEndMs: 10000 };
    assert.equal(gameAwaitsAnswer(open), true);
    assert.equal(gameAwaitsAnswer({ ...open, timerRunning: true }), false);
    assert.equal(gameAwaitsAnswer({ ...open, bareAnswers: false }), false);
    const page = read("resources/js/Pages/Mida/Evento.jsx");
    assert.match(page, /timerRunning: timerEndRef\.current !== null, bareAnswers: playingGameRef\.current\?\.bareAnswers !== false/);
    assert.match(page, /if \(!pausedRef\.current\) sendRef\.current\?\.\(`Acabou o tempo/);
    const sell = JSON.parse(read("resources/mida/event-games.json")).games.find((g) => g.key === "vendam-me-isto");
    assert.equal(sell.bare_answers, false);
});
