// LF-1556 — o Cartão de Cidadão como primeiro passo de cada pessoa na emissão.
// As funções puras que decidem o que a leitura preenche no formulário: só os
// campos vazios recebem o valor lido (marcado «lido do CC»); um campo que o
// consultor já preencheu com outra coisa fica como está e a diferença é
// mostrada para ele escolher. Nada é submetido sem o consultor carregar em
// «Seguinte» e confirmar que verificou os dados lidos.

export const CC_FIRST_LABELS = {
    name: 'Nome completo',
    taxpayer_number: 'NIF',
    citizen_card: 'N.º do Cartão de Cidadão',
    citizen_card_expiration: 'Validade do C.C',
    birth_date: 'Data de nascimento',
    citizenship: 'Nacionalidade',
    gender: 'Género',
    place_of_birth: 'Naturalidade',
};

const compact = (value) => String(value ?? '').normalize('NFC').replace(/\s+/g, ' ').trim().toLowerCase();

/** Two values of the same field are the same reading (spacing and case ignored; digits only for numbers). */
export function sameCitizenCardValue(field, a, b) {
    if (field === 'taxpayer_number' || field === 'citizen_card') {
        return String(a ?? '').replace(/[\s.\-]/g, '').toUpperCase() === String(b ?? '').replace(/[\s.\-]/g, '').toUpperCase();
    }
    if (field === 'birth_date' || field === 'citizen_card_expiration') {
        return String(a ?? '').slice(0, 10) === String(b ?? '').slice(0, 10);
    }
    return compact(a) === compact(b);
}

const isEmpty = (value) => value === null || value === undefined || String(value).trim() === '';

/**
 * What a reading does to the form.
 *  - fill: the empty fields, with the value read (to set and mark «lido do CC»);
 *  - conflicts: the fields the consultant already filled with something else,
 *    { field: { current, read } } — never overwritten without a click;
 *  - same: the fields that already hold what was read.
 * Only fields the form has (`allowed`) are considered.
 */
export function planCitizenCardFill(current, suggestions, allowed) {
    const fill = {};
    const conflicts = {};
    const same = [];
    for (const field of allowed) {
        if (!suggestions || !Object.prototype.hasOwnProperty.call(suggestions, field)) continue;
        const read = suggestions[field];
        if (isEmpty(read)) continue;
        const now = current?.[field];
        if (isEmpty(now)) fill[field] = typeof read === 'number' ? read : String(read);
        else if (sameCitizenCardValue(field, now, read)) same.push(field);
        else conflicts[field] = { current: now, read };
    }
    return { fill, conflicts, same };
}

/**
 * The «lido do CC» mark stays only while the field still holds the value
 * read: once the consultant edits it, it is the consultant's value.
 */
export function citizenCardMarked(field, marks, data, suggestions) {
    return !!marks?.[field]
        && !!suggestions
        && Object.prototype.hasOwnProperty.call(suggestions, field)
        && sameCitizenCardValue(field, data?.[field], suggestions[field]);
}

/** The value shown to the consultant (dates as DD/MM/AAAA, gender by name). */
export function citizenCardDisplay(field, value, genders = []) {
    if (isEmpty(value)) return 'Por preencher';
    if (field === 'birth_date' || field === 'citizen_card_expiration') {
        const [y, m, d] = String(value).slice(0, 10).split('-');
        return d && m && y ? `${d}/${m}/${y}` : String(value);
    }
    if (field === 'gender') {
        const match = (genders || []).find((g) => String(g.id) === String(value));
        return match?.name ?? String(value);
    }
    return String(value);
}

/** «de» + the person label, contracted the pt-PT way: «o tomador» → «do tomador», «a 2.ª pessoa segura» → «da 2.ª pessoa segura». */
export function ofPerson(label) {
    const text = String(label ?? '').trim();
    const match = /^(os|as|o|a)\s+(.*)$/i.exec(text);
    return match ? `d${match[1].toLowerCase()} ${match[2]}` : `de ${text}`;
}

/** Front and back are both images or PDFs (the server checks again). */
export const CC_FIRST_ACCEPT = 'image/jpeg,image/png,application/pdf';
export const CC_FIRST_MAX_BYTES = 16 * 1024 * 1024;

/** A pt-PT reason the file cannot be sent, or null. */
export function citizenCardFileProblem(file) {
    if (!file) return null;
    if (!['image/jpeg', 'image/png', 'application/pdf'].includes(file.type)) {
        return 'Formato não suportado. Use uma fotografia (JPG ou PNG) ou um PDF.';
    }
    if (file.size > CC_FIRST_MAX_BYTES) return 'O ficheiro tem mais de 16 MB. Use uma fotografia mais pequena ou um PDF.';
    return null;
}
