// LF-100449: os três campos de contacto da grelha do cartão «Comunicação com
// os Bancos» vêm do servidor já resolvidos (override do processo por cima do
// padrão partilhado). Quando as props mudam (ex.: a gestora corrigiu o email na
// matriz do Mapa), o cartão tem de os acompanhar — senão o envio seguinte
// reescreve o valor antigo por cima da correção. Só não se toca no campo que a
// gestora tem a meio de escrever (`dirty`).
export const CONTACT_FIELDS = ['gestor_nome', 'email', 'gestor_contacto'];

/**
 * @param {object} before  linha atual do cartão
 * @param {object} fresh   linha vinda das props
 * @param {Set<string>} dirty  campos desta linha que a gestora editou e ainda não foram gravados
 */
export function syncContactFields(before, fresh, dirty) {
    const out = {};
    for (const field of CONTACT_FIELDS) {
        out[field] = dirty && dirty.has(field) ? before[field] : fresh[field];
    }
    return out;
}
