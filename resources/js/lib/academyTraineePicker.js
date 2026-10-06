/**
 * Seleção de formandos de uma turma (Academia → Turmas → Formandos Inscritos,
 * LF-100252).
 *
 * A pesquisa usa a mesma regra dos outros seletores de pessoas
 * (matchesPersonQuery): sem acentos nem maiúsculas, e cada palavra pode estar
 * em qualquer parte do nome ou do email. Com um `includes` simples, «joao» não
 * encontrava «João» e «Tiago Teixeira» não encontrava «Tiago João Ribeiro
 * Teixeira» — a maior parte dos nomes tem nome do meio.
 */
import { matchesPersonQuery } from './personSearch.js';

/** Nome a mostrar: o do utilizador, senão o da candidatura. */
export function traineeLabel(trainee) {
    return trainee?.user?.name || trainee?.candidate?.nome_completo || 'N/A';
}

/** Email a mostrar: o do utilizador, senão o da candidatura. */
export function traineeEmail(trainee) {
    return trainee?.user?.email || trainee?.candidate?.email || '';
}

/** Formandos que correspondem à pesquisa (todos, com a pesquisa vazia). */
export function filterTraineesForPicker(trainees, query) {
    return (trainees ?? []).filter((trainee) =>
        matchesPersonQuery({ name: traineeLabel(trainee), email: traineeEmail(trainee) }, query),
    );
}
