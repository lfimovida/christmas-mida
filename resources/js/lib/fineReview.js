// LF-100211 — a revisão de uma FINE no Mapa de Simulações, sem React.
import { simScenarioIsFilled } from "./simulationMap.js";

/**
 * Revisão O-1 — o separador de destino de cada bloco (cenário) de uma FINE,
 * resolvido UMA vez e usado pela pré-visualização e pela aplicação. A
 * pré-visualização comparava o 2.º bloco de um tipo com o 1.º separador desse
 * tipo, e a aplicação mandava-o para um separador novo: «(atual: …)» e checks
 * de outro separador, sem «novo cenário», e a 2.ª oferta ficava por aplicar.
 *
 * Por ordem, cada bloco vai para:
 *  - sem tipo: o separador ativo;
 *  - o n-ésimo bloco de um tipo: o n-ésimo separador desse tipo;
 *  - senão, um separador sem tipo e ainda vazio (o ativo primeiro), adotado;
 *  - senão, um separador novo (idx -1).
 *
 * @returns {Array<{kind: "existing"|"adopt"|"new", idx: number}>}
 */
export function fineGroupTargets(scenarios = [], groups = [], activeIdx = 0) {
    const types = scenarios.map(s => s?.type || null);
    const used = new Set();
    const canAdopt = (i) => i >= 0 && i < scenarios.length && !used.has(i) && !types[i] && !simScenarioIsFilled(scenarios[i]);

    return groups.map((group) => {
        if (!group?.type) {
            used.add(activeIdx);
            return { kind: "existing", idx: activeIdx };
        }
        let idx = types.findIndex((type, i) => type === group.type && !used.has(i));
        if (idx >= 0) {
            used.add(idx);
            return { kind: "existing", idx };
        }
        idx = canAdopt(activeIdx) ? activeIdx : types.findIndex((_, i) => canAdopt(i));
        if (idx >= 0) {
            types[idx] = group.type;
            used.add(idx);
            return { kind: "adopt", idx };
        }
        return { kind: "new", idx: -1 };
    });
}
