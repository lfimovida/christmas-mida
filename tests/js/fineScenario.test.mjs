// LF-100181 — rótulos e opções do cenário de uma FINE submetida.
import { test } from "node:test";
import assert from "node:assert/strict";
import {
    SIM_FINE_SCENARIO_NONE_LABEL,
    SIM_SCENARIO_TYPES,
    simFineScenarioLabel,
    simFineScenarioOptions,
} from "../../resources/js/lib/simulationMap.js";

test("um tipo conhecido usa o rótulo dos cinco cenários", () => {
    assert.equal(simFineScenarioLabel("mista"), "Taxa mista");
    assert.equal(simFineScenarioLabel("variavel_6m"), "Taxa variável 6 meses");
});

test("sem tipo é «não identificado», nunca «serve todos»", () => {
    // A leitura "serve todos os cenários" foi explicitamente rejeitada: cada PDF
    // de FINE traz um só cenário.
    assert.equal(simFineScenarioLabel(null), SIM_FINE_SCENARIO_NONE_LABEL);
    assert.equal(simFineScenarioLabel(""), SIM_FINE_SCENARIO_NONE_LABEL);
    assert.equal(simFineScenarioLabel(undefined), SIM_FINE_SCENARIO_NONE_LABEL);
    assert.match(SIM_FINE_SCENARIO_NONE_LABEL, /não identificado/);
});

test("um tipo desconhecido não inventa rótulo", () => {
    assert.equal(simFineScenarioLabel("taxa_lunar"), SIM_FINE_SCENARIO_NONE_LABEL);
});

test("as opções são os cinco tipos + «não identificado» em último", () => {
    const options = simFineScenarioOptions();
    assert.equal(options.length, SIM_SCENARIO_TYPES.length + 1);
    assert.deepEqual(
        options.slice(0, SIM_SCENARIO_TYPES.length).map(o => o.value),
        SIM_SCENARIO_TYPES.map(t => t.key),
    );
    // "" é o valor que o backend guarda como NULL.
    assert.equal(options.at(-1).value, "");
    assert.equal(options.at(-1).label, SIM_FINE_SCENARIO_NONE_LABEL);
});

test("cada opção tem valor único — um <select> não pode ter chaves repetidas", () => {
    const values = simFineScenarioOptions().map(o => o.value);
    assert.equal(new Set(values).size, values.length);
});
