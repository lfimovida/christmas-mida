/**
 * LF-1559 — os valores que a Mida preparou para um formulário (open_page).
 *
 * A Mida navega e o formulário de destino lê os valores UMA vez, ao montar, e
 * abre-se já preenchido para a pessoa rever. Nada é submetido: quem carrega em
 * «Guardar» é a pessoa. Os valores ficam só em memória (nunca no URL nem no
 * armazenamento do browser: são nomes e contactos de clientes) e expiram, para
 * um formulário aberto mais tarde à mão não aparecer preenchido do nada.
 */
const TTL_MS = 60_000;

let pending = null;

/** Guarda os valores de `form` para a próxima montagem desse formulário. */
export function stashPrefill(prefill, now = Date.now()) {
    if (!prefill || typeof prefill.form !== 'string') {
        pending = null;
        return;
    }
    // Sem valores (o PHP manda `[]`, ou nada) o formulário abre-se na mesma, vazio.
    const source = prefill.values && typeof prefill.values === 'object' ? prefill.values : {};
    const values = {};
    for (const [key, value] of Object.entries(source)) {
        if (typeof value === 'string') values[key] = value;
    }
    pending = { form: prefill.form, values, at: now };
}

/**
 * Os valores guardados para `form`, só desta vez. `allowed` são os campos que o
 * formulário aceita: qualquer outra chave é largada. Um pedido sem valores dá
 * `{}` (abre o formulário vazio); null só quando não há pedido para este formulário.
 */
export function takePrefill(form, allowed, now = Date.now()) {
    const entry = pending;
    if (!entry || entry.form !== form) return null;
    pending = null;
    if (now - entry.at > TTL_MS) return null;
    const values = {};
    for (const key of allowed) {
        if (typeof entry.values[key] === 'string') values[key] = entry.values[key];
    }
    return values;
}

/**
 * LF-100712 — o formulário pré-preenchível que está aberto no ecrã agora.
 * O widget manda-o no contexto da página (open_form) e o servidor só o usa
 * para não abrir outra vez, tal e qual, um formulário que ainda está à frente
 * da pessoa. Marcado enquanto o modal está montado; limpo ao fechar.
 */
let openForm = null;

export function markFormOpen(form, open) {
    if (open) openForm = form;
    else if (openForm === form) openForm = null;
}

export function currentOpenForm() {
    return openForm;
}

/**
 * LF-100598 — fechar (Cancelar ou fora do modal) um formulário que a Mida
 * preencheu. Os valores ficam no estado do `useForm` montado e voltariam a
 * aparecer ao reabrir à mão; por isso, e só nesse caso, o formulário é reposto.
 * Um rascunho manual não passa por aqui: continua como estava ao cancelar.
 * Devolve o novo valor da marca «preenchido pela Mida» (sempre false).
 */
export function dismissMidaPrefill(prefilledByMida, reset) {
    if (prefilledByMida) reset();
    return false;
}
