// LF-1393 — «recebe comissões» / «recebe salário» na ficha da pessoa. O
// servidor decide (App\Support\PayFlags, StaffController::updatePayFlag); aqui
// só os textos, para a ficha e o histórico dizerem o mesmo.

export const PAY_FLAGS = ['receives_commissions', 'receives_salary'];

const LABELS = {
    receives_commissions: 'Recebe comissões',
    receives_salary: 'Recebe salário',
};

const MONTHS = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

export function payFlagLabel(flag) {
    return LABELS[flag] ?? flag;
}

/** «2026-11» → «novembro de 2026». Um valor inválido volta tal como veio. */
export function monthLabel(ym) {
    const m = /^(\d{4})-(\d{2})$/.exec(ym ?? '');
    if (!m) return ym ?? '';
    const idx = Number(m[2]) - 1;
    if (idx < 0 || idx > 11) return ym;
    return `${MONTHS[idx]} de ${m[1]}`;
}

export function onOff(value) {
    return value ? 'ligado' : 'desligado';
}

/** Uma linha do histórico, completa: o quê, antes → depois, desde quando, quem e quando. */
export function payFlagHistoryLine(entry) {
    const who = entry.changed_by ?? 'um utilizador entretanto removido';
    return `${payFlagLabel(entry.flag)}: ${onOff(entry.old_value)} → ${onOff(entry.new_value)} a partir de ${monthLabel(entry.from)} — ${who}, ${entry.created_at}`;
}

/** O estado deste mês e, se houver, a mudança agendada. */
export function payFlagStatus(state) {
    if (!state) return '';
    let text = onOff(state.current);
    if (state.scheduled) {
        text += ` (passa a ${onOff(state.scheduled.value)} em ${monthLabel(state.scheduled.from)})`;
    }
    return text;
}
