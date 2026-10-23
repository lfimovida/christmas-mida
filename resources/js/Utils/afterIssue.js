// LF-1503 — para onde vai quem acabou de emitir uma proposta de seguro.
//
// A emissão não pede papel nenhum (grupo `proposal` em routes/emit_proposals.php),
// mas «Rever Propostas» só abre a ReviewProposalsAccess::ROLES. Mandar toda a
// gente para lá deu um 404 ao Coordenador Nacional logo a seguir a emitir
// (ticket TK-3), e continua a dar a qualquer papel que a lista recuse (Diretor
// de Operações, SuperAdmin…). A resposta vem do servidor
// (routeAccess.reviewProposals, a mesma regra da rota); sem ela, a página
// inicial, que abre a todos os que emitem.
export function afterIssueRouteName(routeAccess) {
    return routeAccess?.reviewProposals === true ? "proposal.review" : "homepage";
}
