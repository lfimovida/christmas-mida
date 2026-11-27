// LF-1737 (André 27/11): «Mida, ativa o Quizz de Natal» switches the stage mode, like its button.
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { modeFromSpeech, modeHint } from "../../resources/js/Components/Mida/Event/eventChecklist.js";

const read = (p) => readFileSync(new URL(`../../${p}`, import.meta.url), "utf8");
const buttons = JSON.parse(read("resources/mida/event-games.json")).games.map((g) => ({ key: g.key, label: g.button || g.title }));
const key = (t) => modeFromSpeech(t, buttons)?.key ?? null;

test("every mode by voice, loose wording", () => {
    for (const t of ["Mida, ativa o quiz de natal", "Mida, ativa o Quizz de Natal", "Mida, vamos jogar o quiz", "Mida, começa o quizz", "Mida, quiz de Natal!"]) assert.equal(key(t), "quiz", t);
    for (const t of ["Mida, ativa o adivinha quem", "Mida, vamos jogar adivinha quem"]) assert.ok(key(t)?.startsWith("adivinha"), t);
    for (const t of ["Mida, ativa a história de Natal", "Mida, começa a historia"]) assert.ok(key(t)?.startsWith("hist"), t);
    for (const t of ["Mida, ativa o vendam-me isto", "Mida, vamos jogar vendam me isto!", "Mida, começa o Vendam-me isto"]) assert.equal(key(t), "vendam-me-isto", t);
    for (const t of ["Mida, ativa o momento dos presentes", "Mida, é o momento dos presentes"]) assert.equal(key(t), "presentes", t);
});

test("never without her name, never from an ordinary sentence", () => {
    assert.equal(key("ativa o quiz de natal"), null);
    assert.equal(key("vamos jogar o quiz"), null);
    assert.equal(key("Mida, quem ganhou o quiz no ano passado na festa da empresa?"), null);
    assert.equal(key("Mida, eu sou a Ana e trabalho no crédito"), null);
    assert.equal(key("Mida, adivinha quem sou eu hoje"), null);
});

test("the stage hint lists the modes", () => {
    const h = modeHint(buttons);
    assert.match(h.say, /^Diga: «Mida, ativa o Quizz de Natal» — ou toque num botão$/);
    assert.ok(h.modes.includes("Vendam-me isto!") && h.modes.includes("Momento dos presentes"));
    assert.equal(modeHint([]), null);
});

test("the page: voice and button start a mode the same way, before routing; hint on stage", () => {
    const page = read("resources/js/Pages/Mida/Evento.jsx");
    assert.match(page, /const mode = modeFromSpeech\(text, buttonsRef\.current\);\s*if \(switchModeRef\.current\?\.\(mode\)\) return;\s*const routed = routeTranscript/);
    assert.match(page, /if \(!mode \|\| \(playingRef\.current && playingGameRef\.current\?\.key === mode\.key\)\) return false;\s*startGame\(mode\);/);
    // t70: typed text goes through the same switch
    assert.match(page, /if \(!switchMode\(modeFromTyped\(typed, buttons\)\)\) send\(typed\);/);
    assert.match(page, /onClick=\{\(\) => startGame\(game\)\}/);
    assert.match(page, /data-testid="event-mode-hint"/);
});

test("André 27/11: people are tags, actions are buttons; during a game guests collapse, only team lines, countdown first", async () => {
    const { teamLines } = await import("../../resources/js/Components/Mida/Event/eventChecklist.js");
    assert.deepEqual(teamLines("Vamos lá! Equipa 1: Ana e Rui — perfume Dior com aroma a bacalhau. Equipa 2: Eva — vela. Têm 3 minutos!"), [
        "Equipa 1: Ana e Rui — perfume Dior com aroma a bacalhau",
        "Equipa 2: Eva — vela",
    ]);
    const page = read("resources/js/Pages/Mida/Evento.jsx");
    // guest tags: square, outlined, not clickable-looking; collapsed while playing
    assert.match(page, /guests\.length > 0 && !playing[\s\S]{0,400}rounded-md border border-line-on-band/);
    assert.match(page, /guests\.length > 0 && playing[\s\S]{0,120}data-testid="event-guests-collapsed"/);
    assert.doesNotMatch(page, /rounded-full bg-surface-on-band px-4 py-1\.5/);
    // action buttons: filled accent with an icon
    assert.match(page, /variant="primary"\s*size="lg"\s*disabled=\{loading\}\s*onClick=\{\(\) => startGame\(game\)\}/);
    assert.match(page, /<FaPlay className="h-3\.5 w-3\.5" aria-hidden="true" \/>\s*\{game\.label\}/);
    // the countdown renders before the guests/teams/ranking
    assert.ok(page.indexOf('data-testid="event-timer"') < page.indexOf('data-testid="event-guests-collapsed"'));
    assert.ok(page.indexOf('data-testid="event-timer"') < page.indexOf('data-testid="event-scoreboard"'));
    assert.match(page, /teamLines\(teams\)\.map/);
});

test("t70 Chrome 1920: Azure's «Kiss de Natal» still switches to the quiz; the phrase list biases towards the modes", async () => {
    for (const t of ["Mida, ativa o Kiss de Natal", "Mida, ativa o kiss", "Mida, começa o cuiz"]) assert.equal(key(t), "quiz", t);
    assert.equal(key("Mida, eu quis dizer outra coisa"), null);
    // t75: «quis» is everyday pt-PT, never the quiz
    assert.equal(key("Mida, quis saber se vamos jantar"), null);
    assert.equal(key("Mida, agora quis"), null);
    const { STAGE_PHRASES, teamLines } = await import("../../resources/js/Components/Mida/Event/eventChecklist.js");
    assert.ok(STAGE_PHRASES.includes("Quizz de Natal") && STAGE_PHRASES.includes("Mida"));
    // t75 LOWs
    assert.deepEqual(teamLines("Equipa 1: Ana e Rui. Equipa 2: Eva. Equipa 1 vende o perfume!"), ["Equipa 1: Ana e Rui", "Equipa 2: Eva"]);
    assert.deepEqual(teamLines("A Equipa um tem a Ana e o Rui, a Equipa dois tem a Eva"), ["Equipa um tem a Ana e o Rui", "Equipa dois tem a Eva"]);
    assert.deepEqual(teamLines("Equipa 1: Ana, Rita, e, Equipa 2: Eva"), ["Equipa 1: Ana, Rita", "Equipa 2: Eva"]);
});

test("t70: typed «ativa o Quizz» (with or without «Mida,») switches like the voice", async () => {
    const { modeFromTyped } = await import("../../resources/js/Components/Mida/Event/eventChecklist.js");
    assert.equal(modeFromTyped("ativa o Quizz", buttons)?.key, "quiz");
    assert.equal(modeFromTyped("Mida, ativa o Quizz de Natal", buttons)?.key, "quiz");
    assert.equal(modeFromTyped("vamos jogar vendam-me isto", buttons)?.key, "vendam-me-isto");
    assert.equal(modeFromTyped("quem ganhou o quiz no ano passado na festa?", buttons), null);
    assert.equal(modeFromTyped("", buttons), null);
});

test("t70 1440: a game switched on screen tells her the previous one is over (she must not refuse)", async () => {
    const { switchMessage } = await import("../../resources/js/Components/Mida/Event/eventChecklist.js");
    const m = switchMessage({ label: "Vendam-me isto!", message: "Vamos jogar «Vendam-me isto!»! Apresenta o jogo, explica as regras e começa." });
    assert.match(m, /mudou o jogo no ecrã para «Vendam-me isto!»: o jogo anterior acabou agora\. Comece já este, sem pedir para acabar o anterior/);
    assert.match(m, /Vamos jogar «Vendam-me isto!»!/);
    const page = read("resources/js/Pages/Mida/Evento.jsx");
    // button, typed and voice all go through startGame → switchMessage
    assert.match(page, /setTeams\(""\);\s*send\(switchMessage\(game\)\);/);
    assert.match(page, /onClick=\{\(\) => startGame\(game\)\}/);
});
