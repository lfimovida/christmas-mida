// LF-1701 (Plataforma 2.0, D9) — regras puras da página «Contratos dos
// consultores» 2.0 (sem React, para os testes em node --test).

export const FOCUS_PRODUCTION_NO_CONTRACT = "producao-sem-contrato";

export const STATUS_PILL = {
    finalizado: { label: "Finalizado", tone: "positive" },
    pendente: { label: "Pendente", tone: "caution" },
    rejeitado: { label: "Rejeitado", tone: "negative" },
};

export const STATUS_CHIP = {
    finalizado: "Finalizado",
    pendente: "Pendente",
    rejeitado: "Rejeitado",
};

// O cargo de cada linha no singular (os separadores do servidor vêm no plural).
const ROLE_SINGULAR = {
    Consultant: "Consultor",
    TeamDirector: "Diretor de Equipa",
    JuniorDistrictDirector: "Diretor Distrital Júnior",
};

export function roleSingular(row) {
    return ROLE_SINGULAR[row?.role] ?? row?.role_label ?? row?.role ?? "";
}

export function statusPill(status) {
    return STATUS_PILL[status] ?? { label: status || "—", tone: "neutral" };
}

export function initials(name) {
    const parts = String(name || "").trim().split(/\s+/).filter(Boolean);
    if (parts.length === 0) return "?";
    const first = parts[0][0] ?? "";
    const last = parts.length > 1 ? parts[parts.length - 1][0] ?? "" : "";
    return (first + last).toUpperCase();
}

/** Os 4 indicadores, a partir de `tiles` do servidor. */
export function kpiTiles(tiles = {}) {
    const roles = Array.isArray(tiles.roles) ? tiles.roles : [];
    const out = roles.map((r) => {
        const total = Number(r.total) || 0;
        const done = Number(r.finalizados) || 0;
        const left = Math.max(total - done, 0);
        return {
            key: `role-${r.role}`,
            label: r.role === "Consultant" ? "Consultores com contrato" : r.label,
            value: `${done} de ${total}`,
            note: total === 0 ? "ninguém com este cargo" : left === 0 ? "todos finalizados" : `${left} por finalizar`,
        };
    });
    out.push({
        key: "production-no-contract",
        label: "Com produção este mês",
        value: String(Number(tiles.production_no_contract) || 0),
        note: "sem contrato finalizado",
    });
    return out;
}

/** «O que fazer primeiro»: só as regras com alguém para tratar. */
export function firstThings(tiles = {}) {
    const items = [];
    const chase = Number(tiles.production_no_contract) || 0;
    if (chase > 0) {
        items.push({
            key: "producao-sem-contrato",
            title: `${chase} com produção e sem contrato`,
            text: "Estão a vender este mês sem contrato finalizado.",
            query: { foco: FOCUS_PRODUCTION_NO_CONTRACT },
            primary: true,
        });
    }
    const rejected = Number(tiles.rejeitados) || 0;
    if (rejected > 0) {
        items.push({
            key: "rejeitados",
            title: rejected === 1 ? "1 contrato rejeitado" : `${rejected} contratos rejeitados`,
            text: "Pedir nova versão à pessoa.",
            query: { estado: "rejeitado" },
            primary: false,
        });
    }
    return items;
}

/**
 * Os parâmetros do pedido da lista: os de agora com `changes` por cima. Um
 * valor vazio sai do URL. Mudar estado, cargo ou nome tira o foco (o foco é
 * uma lista própria, aberta pelo «O que fazer primeiro»).
 */
export function listQuery(filters = {}, changes = {}) {
    const next = { nome: filters.nome || "", estado: filters.estado || null, cargo: filters.cargo || null, foco: filters.foco || null };
    const touchesList = ["nome", "estado", "cargo"].some((k) => k in changes);
    Object.assign(next, changes);
    if (touchesList && !("foco" in changes)) next.foco = null;
    const out = {};
    for (const [k, v] of Object.entries(next)) {
        if (v !== null && v !== undefined && v !== "") out[k] = v;
    }
    return out;
}

/** A célula «Produção este mês»: prémio anual em €, escrituras à parte; «—» sem nada. */
export function productionText(row, money) {
    const policies = Number(row?.production_policies) || 0;
    const deeds = Number(row?.production_deeds) || 0;
    if (policies === 0 && deeds === 0) return { main: "—", sub: null, empty: true };
    const main = policies > 0 ? money(row.production_api) : deeds === 1 ? "1 escritura" : `${deeds} escrituras`;
    const sub = policies > 0 && deeds > 0 ? (deeds === 1 ? "+ 1 escritura" : `+ ${deeds} escrituras`) : null;
    return { main, sub, empty: false };
}
