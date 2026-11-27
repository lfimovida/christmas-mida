// LF-1737 (André 27/11, «if we refresh we lose the team»): reload mid-game keeps the stage.
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { RESUME_LINE, restoredStage, resumeContext, teamsLine } from "../../resources/js/Components/Mida/Event/eventChecklist.js";

const read = (p) => readFileSync(new URL(`../../${p}`, import.meta.url), "utf8");
const buttons = [{ key: "quiz", label: "Quizz de Natal" }, { key: "vendam-me-isto", label: "Vendam-me isto!", timer: 180 }];
const teams = "Equipa 1: Ana, Rui — perfume Dior com aroma a bacalhau. Equipa 2: Eva, Luís — vela de sardinhas. Equipa 3: Zé, Inês — neve em spray.";

test("reload mid-game: the server's copy brings back conversation, game, countdown, names, teams and scores", () => {
    const now = 1_000_000;
    const saved = { conversation_id: 42, game: "vendam-me-isto", timer_end: now + 90_000, guests: [{ name: "Ana", area: "Crédito" }], teams, board: { game: "Vendam-me isto!", scores: [{ name: "Equipa 2", points: 3 }] } };
    const r = restoredStage({ saved, local: null, buttons, now });
    assert.equal(r.conversationId, 42);
    assert.equal(r.playingGame.key, "vendam-me-isto");
    assert.equal(r.timerEnd, now + 90_000);
    assert.deepEqual(r.guests, [{ name: "Ana", area: "Crédito" }]);
    assert.equal(r.teams, teams);
    assert.deepEqual(r.scoreboard.scores, [{ name: "Equipa 2", points: 3 }]);
});

test("the browser's copy is the fallback; an expired countdown or an unknown game is dropped; nothing = fresh", () => {
    const r = restoredStage({ saved: null, local: { conversation_id: 7, game: "nope", timer_end: 5 }, buttons, now: 10 });
    assert.equal(r.conversationId, 7);
    assert.equal(r.playingGame, null);
    assert.equal(r.timerEnd, null);
    assert.equal(restoredStage({ saved: { conversation_id: 9 }, local: { conversation_id: 7 }, buttons }).conversationId, 9);
    assert.deepEqual(restoredStage({ buttons }), { conversationId: null, guests: [], scoreboard: null, playingGame: null, timerEnd: null, teams: "", savedAt: null });
});

test("her teams line is recognised; other lines are not", () => {
    assert.equal(teamsLine(teams), teams);
    assert.equal(teamsLine("Equipa 2, mais 3 pontos!"), "");
    assert.equal(teamsLine("Muito bem, Ana!"), "");
});

test("the page wiring: restore first, save on change, resume line without «Mida», teams box", () => {
    const page = read("resources/js/Pages/Mida/Evento.jsx");
    assert.match(page, /restoredStage\(\{ local, buttons, build: STAGE_BUILD \}\)/);
    assert.match(page, /const conversationRef = useRef\(restored\.conversationId\);/);
    // André 27/11: browser only, no server copy.
    assert.doesNotMatch(page, /stageUrl|savedStage|mida\/evento\/palco/);
    assert.match(page, /localStorage\.setItem\(STAGE_STORAGE_KEY/);
    assert.match(page, /const line = resuming \? RESUME_LINE : OPENING_LINE;/);
    assert.match(page, /data-testid="event-teams"/);
    assert.doesNotMatch(RESUME_LINE, /mida/i);
});

test("t34: the browser's copy from another build never carries over; same build does", () => {
    assert.equal(restoredStage({ local: { conversation_id: 7, build: "old" }, buttons, build: "new" }).conversationId, null);
    assert.equal(restoredStage({ local: { conversation_id: 7, build: "new", saved_at: 123 }, buttons, build: "new" }).savedAt, 123);
});

test("t73/t75/t34: «Recomeçar do zero» forgets server + browser + conversation, with a confirm", () => {
    const page = read("resources/js/Pages/Mida/Evento.jsx");
    assert.match(page, /window\.confirm\("Recomeçar do zero\?/);
    assert.match(page, /localStorage\.removeItem\(STAGE_STORAGE_KEY\)/);
    assert.match(page, /conversationRef\.current = null;\s*setGuests\(\[\]\);\s*setScoreboard\(null\);\s*setPlaying\(false\);/);
    assert.match(page, /data-testid="event-reset" onClick=\{resetStage\}/);
    assert.match(page, /data-testid="event-resume"/);
});

test("a saved conversation that no longer opens: a new one starts with the teams + scores as context, once", () => {
    const ctx = resumeContext({ teams: "Equipa 1: Ana. Equipa 2: Rui.", scoreboard: { scores: [{ name: "Equipa 2", points: 3 }] }, game: "Vendam-me isto!" });
    assert.match(ctx, /«Vendam-me isto!»/);
    assert.match(ctx, /Equipa 1: Ana\. Equipa 2: Rui\./);
    assert.match(ctx, /Equipa 2 3/);
    assert.equal(resumeContext({}), "");
    const page = read("resources/js/Pages/Mida/Evento.jsx");
    assert.match(page, /response\.status === 403 \|\| response\.status === 404\) throw new Error\("gone"\)/);
    assert.match(page, /e\?\.message === "gone" && conversationRef\.current && !retried/);
    assert.match(page, /return sendRef\.current\?\.\(text, true\);/);
});
