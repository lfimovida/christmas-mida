// LF-1737 (André 27/11 13Z): every invitation says «Mida, eu sou…», the stage opens listening,
// and her own voice through the room speaker neither wakes her nor cuts her off.
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { OPENING_LINE, isOwnEcho, ECHO_WINDOW_MS, routeTranscript } from "../../resources/js/Components/Mida/Event/eventChecklist.js";

const read = (p) => readFileSync(new URL(`../../${p}`, import.meta.url), "utf8");

test("the opening line and the prompt tell guests to start with «Mida»", () => {
    assert.match(OPENING_LINE, /«Mida, eu sou… e trabalho em…»/);
    assert.doesNotMatch(OPENING_LINE, /«Eu sou…/);
    const prompt = read("app/Support/MidaEventMode.php");
    assert.match(prompt, /apresentar-se com «Mida, eu sou… e trabalho em…»/);
    assert.match(prompt, /sempre que convidar a pessoa seguinte, ou pedir uma resposta à sala, peça para começarem pelo seu nome, SEM o dizer em voz alta/);
    assert.doesNotMatch(prompt, /com «Eu sou…/);
});

test("quizz: the button and what she says read «Quizz»", () => {
    const games = JSON.parse(read("resources/mida/event-games.json"));
    const quiz = games.games ? games.games.find((g) => g.key === "quiz") : games.find((g) => g.key === "quiz");
    assert.equal(quiz.title, "Quizz de Natal");
    assert.equal(quiz.button, "Quizz de Natal");
});

test("her own invitation, heard back while she speaks or just after, is an echo", () => {
    const spoken = "Muito prazer, Ana! Agora tu! Diz: Mida, eu sou… e trabalho em…";
    assert.equal(isOwnEcho("Mida, eu sou e trabalho em", spoken, { speaking: true }), true);
    assert.equal(isOwnEcho("Agora tu. Diz Mida eu sou e trabalho em.", spoken, { sinceEndMs: 1000 }), true);
    // the guard would otherwise let it through as addressed
    assert.equal(routeTranscript("Mida, eu sou e trabalho em").action, "send");
});

test("a guest's real introduction is never taken for her echo", () => {
    const spoken = "Agora tu! Diz: Mida, eu sou… e trabalho em…";
    assert.equal(isOwnEcho("Mida, eu sou o Rui e trabalho em vendas", spoken, { speaking: true }), false);
    assert.equal(isOwnEcho("Mida, eu sou a Ana", spoken, { speaking: true }), false);
    assert.equal(isOwnEcho("Mida, eu sou a Ana e trabalho em seguros", spoken, { speaking: true }), false);
    // outside the window nothing is an echo
    assert.equal(isOwnEcho("Mida, eu sou e trabalho em", spoken, { sinceEndMs: ECHO_WINDOW_MS + 1 }), false);
    assert.equal(isOwnEcho("", spoken, { speaking: true }), false);
    // t75 LOW: a one- or two-word answer she just listed is a guest answering, never her echo
    const options = "Em que país nasceu a árvore de Natal? Opções: Alemanha, Itália ou Portugal.";
    assert.equal(isOwnEcho("Alemanha", options, { speaking: true, minWords: 3 }), false);
    assert.equal(isOwnEcho("Sou a Ana, Alemanha", options, { sinceEndMs: 500, minWords: 3 }), false);
    // t73/t75: barge-in sees partials (1-2 words first): with the default floor her own partials are echo
    assert.equal(isOwnEcho("Alemanha", options, { speaking: true }), true);
    assert.equal(isOwnEcho("Em que país", options, { speaking: true }), true);
    assert.equal(isOwnEcho("Eu sou a Mida", "Olá! Eu sou a Mida, a assistente da L&F.", { speaking: true }), true);
});

test("the stage wires the echo guard into both the transcript and the barge-in", () => {
    const page = read("resources/js/Pages/Mida/Evento.jsx");
    assert.match(page, /shouldBargeIn: \(partial\) => mayBargeIn\(partial, \{ playing: gameOpen\(\), \.\.\.micRule\(\) \}\) && !echo\(partial\)/);
    assert.match(page, /if \(echo\(text, gameOpen\(\) \? 3 : 1\)\) return;/);
    assert.match(page, /onSpeechEnd: \(\) => \{\s*speechEndAtRef\.current = Date\.now\(\);/);
    assert.match(page, /answerRef\.current = answer;/);
});

test("t73/t75: the 3-word floor is only for final phrases while a game waits; barge-in keeps the default", () => {
    const page = read("resources/js/Pages/Mida/Evento.jsx");
    assert.match(page, /&& !echo\(partial\),/);
    assert.match(page, /if \(echo\(text, gameOpen\(\) \? 3 : 1\)\) return;/);
});
