// LF-100372 — lógica pura do separador de email do processo.
//
//   node tests/js/processEmail.test.mjs
import assert from "node:assert/strict";
import {
    splitQuoted,
    parseRecipients,
    invalidRecipients,
    replyRecipients,
    replySubjectPreview,
    groupByDay,
    dayLabel,
} from "../../resources/js/lib/processEmail.js";

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log("  ok -", name);
}

test("a resposta mostra o texto dela e recolhe a mensagem citada", () => {
    const body = "Segue a FINE em anexo.\nCumprimentos\n\nEm 28/09/2026, Ana escreveu:\n> Pedimos a simulação";
    const { own, quoted } = splitQuoted(body);
    assert.equal(own, "Segue a FINE em anexo.\nCumprimentos");
    assert.ok(quoted.startsWith("Em 28/09/2026, Ana escreveu:"));
});

test("sem citação, o texto fica inteiro e nada recolhido", () => {
    const { own, quoted } = splitQuoted("Bom dia,\nobrigado.");
    assert.equal(own, "Bom dia,\nobrigado.");
    assert.equal(quoted, "");
});

test("um email que é só citação não fica vazio", () => {
    const body = "> linha 1\n> linha 2";
    const { own, quoted } = splitQuoted(body);
    assert.equal(own, body);
    assert.equal(quoted, "");
});

test("«-----Original Message-----» também separa", () => {
    const { own } = splitQuoted("Ok.\n-----Original Message-----\nFrom: x");
    assert.equal(own, "Ok.");
});

test("destinatários: vírgulas, ponto e vírgula, espaços; minúsculas e sem repetidos", () => {
    assert.deepEqual(parseRecipients("Gestor@Banco.pt; outro@banco.pt,  gestor@banco.pt"), ["gestor@banco.pt", "outro@banco.pt"]);
    assert.deepEqual(parseRecipients(""), []);
});

test("um endereço sem domínio é apontado antes de ir ao servidor", () => {
    assert.deepEqual(invalidRecipients(["ok@banco.pt", "semdominio@", "a@b"]), ["semdominio@", "a@b"]);
});

test("responder a um email recebido vai para quem o escreveu", () => {
    const email = { direction: "in", from_email: "Gestor@Banco.pt", to: ["gc@lfimovida.pt"] };
    assert.deepEqual(replyRecipients(email, "gc@lfimovida.pt"), ["gestor@banco.pt"]);
});

test("responder a um email que ela enviou vai para os destinatários dele, sem ela", () => {
    const email = { direction: "out", from_email: "gc@lfimovida.pt", to: ["gc@lfimovida.pt", "gestor@banco.pt"] };
    assert.deepEqual(replyRecipients(email, "GC@lfimovida.pt"), ["gestor@banco.pt"]);
});

test("o assunto da resposta leva o token do processo e um só «Re:»", () => {
    assert.equal(replySubjectPreview("RE: Re: [LF-5001] Pedido de simulação", "[LF-5001]"), "Re: [LF-5001] Pedido de simulação");
    // O token de OUTRO processo sai: a resposta casaria com o processo errado.
    assert.equal(replySubjectPreview("Re: [LF-4999] Pedido", "[LF-5001]"), "Re: [LF-5001] Pedido");
    assert.equal(replySubjectPreview("", "[LF-5001]"), "Re: [LF-5001]");
});

test("o fio agrupa por dia sem mudar a ordem", () => {
    const groups = groupByDay([
        { id: 1, day: "2026-09-28" },
        { id: 2, day: "2026-09-28" },
        { id: 3, day: "2026-09-29" },
    ]);
    assert.deepEqual(groups.map((g) => [g.day, g.items.map((i) => i.id)]), [
        ["2026-09-28", [1, 2]],
        ["2026-09-29", [3]],
    ]);
});

test("dia em pt-PT", () => {
    assert.equal(dayLabel("2026-09-05"), "05-09-2026");
});

console.log(`\n${passed} testes passaram`);
