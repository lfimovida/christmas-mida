import assert from "node:assert/strict";
import { splitSpeakableBuffer, stripMarkdownForSpeech } from "../../resources/js/Components/Mida/speechText.js";
import {
    expandPortugueseNumbersForSpeech,
    integerToPortugueseWords,
    speechTextToSsml,
} from "../../resources/js/Components/Mida/speechSsml.js";

const cases = [
    ["150.000 €", "cento e cinquenta mil euros", "a whole euro amount"],
    ["1.250,50 €", "mil duzentos e cinquenta euros e cinquenta cêntimos", "euros with cents"],
    ["1.250,50 €.", "mil duzentos e cinquenta euros e cinquenta cêntimos.", "euros with cents before punctuation"],
    ["1250,50 euros", "mil duzentos e cinquenta euros e cinquenta cêntimos", "an ungrouped euro amount"],
    ["1 €", "um euro", "a singular euro amount"],
    ["0,01 €", "um cêntimo", "a singular cent amount"],
    ["2.500.000 pessoas", "dois milhões e quinhentos mil pessoas", "multiple thousands groups"],
    ["15.09.2026", "15.09.2026", "a date"],
    ["versão 1.250.0", "versão 1.250.0", "a version number"],
    ["3.14", "3.14", "a decimal point"],
    ["A&B <teste>", "A&amp;B &lt;teste&gt;", "XML-sensitive text"],
];

const cardinalCases = [
    [100, "cem"],
    [101, "cento e um"],
    [1000, "mil"],
    [1001, "mil e um"],
    [1250, "mil duzentos e cinquenta"],
    [150000, "cento e cinquenta mil"],
    [1000000, "um milhão"],
];

for (const [input, expected] of cardinalCases) {
    assert.equal(integerToPortugueseWords(input), expected);
    console.log(`ok: writes ${input} as European Portuguese words`);
}

for (const [input, expected, description] of cases) {
    const actual = description === "XML-sensitive text"
        ? speechTextToSsml(input)
        : expandPortugueseNumbersForSpeech(input);
    assert.equal(actual, expected);
    console.log(`ok: preserves the meaning of ${description}`);
}

assert.deepEqual(splitSpeakableBuffer("O capital é 150."), [null, "O capital é 150."]);
assert.deepEqual(splitSpeakableBuffer("O capital é 150.000 €. "), ["O capital é 150.000 €.", " "]);
assert.deepEqual(splitSpeakableBuffer("Primeira frase. Segunda"), ["Primeira frase.", " Segunda"]);
assert.deepEqual(splitSpeakableBuffer("Pergunta? Seguinte"), ["Pergunta?", " Seguinte"]);
console.log("ok: streaming never splits a Portuguese thousands group");

assert.equal(
    stripMarkdownForSpeech("O capital é **150.000 €** e o prémio é `1.250,50 €`."),
    "O capital é cento e cinquenta mil euros e o prémio é mil duzentos e cinquenta euros e cinquenta cêntimos."
);
console.log("ok: both voice tiers receive fully expanded euro amounts");

console.log("\nAll Mida speech-text assertions passed.");
