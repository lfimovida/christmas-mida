// Área do Formando — navegação de regresso (LF-100255), verificação de fonte:
//
//   node tests/js/academyTraineeBackLink.test.mjs
//
// Dentro de um módulo ou vídeo o formando não tinha como voltar ao seu início.
// Cada página da área do formando tem de ter um <Link> para route('homepage').
// A exceção é a página de responder a um teste (QuizAttempt): sair a meio perde
// as respostas, por isso fica sem atalho de saída de propósito.
// A lista de páginas é LIDA da pasta: uma página nova sem regresso fica vermelha.
import assert from "node:assert/strict";
import { readdirSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const dir = join(here, "../../resources/js/Pages/Academy/Trainee");
const EXEMPT = new Set(["QuizAttempt.jsx"]);

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log("  ok -", name);
}

const pages = readdirSync(dir).filter((f) => f.endsWith(".jsx"));

test("the trainee area has the pages this test is about", () => {
    for (const expected of ["Formacao.jsx", "Progress.jsx", "Quizzes.jsx", "Documents.jsx", "Schedule.jsx"]) {
        assert.ok(pages.includes(expected), `${expected} em falta`);
    }
});

for (const page of pages.filter((p) => !EXEMPT.has(p))) {
    test(`${page} links back to the trainee home`, () => {
        const src = readFileSync(join(dir, page), "utf8");
        // Um <Link ... href={route('homepage')} ...> (atributos em qualquer ordem).
        assert.match(
            src,
            /<Link\b[^>]*href=\{route\((['"])homepage\1\)\}[^>]*>/s,
            `${page} não tem <Link href={route('homepage')}>`,
        );
    });
}

console.log(`academyTraineeBackLink: ${passed} passed`);
