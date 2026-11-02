// LF-1104 — os alvos de upload do pedido do documento de identificação na
// página do cliente. O servidor diz, por titular, com que documento ele se
// identifica (slot.identity_type, vazio nos payloads antigos = Cartão de
// Cidadão):
//   - Cartão de Cidadão → frente e verso, um ficheiro cada;
//   - passaporte / título de residência / outro → um alvo só, com o rótulo do
//     tipo, que aceita mais de um ficheiro (um passaporte digitalizado pode
//     vir em duas páginas).

export function isCcSlot(slot) {
    return !slot?.identity_type || slot.identity_type === 'cc';
}

export function identitySlotTargets(slot) {
    if (isCcSlot(slot)) {
        return [
            { side: 'front', label: 'Frente do CC', singleFile: true },
            { side: 'back', label: 'Verso do CC', singleFile: true },
        ];
    }
    return [{ side: null, label: slot.identity_label || 'Documento de identificação', singleFile: false }];
}

// Os ficheiros que pertencem a um alvo. Um CC sem lado gravado conta como a
// frente (como sempre); o alvo único de um passaporte mostra todos.
export function uploadsForTarget(uploaded, side) {
    const files = uploaded || [];
    if (side === null) return files;
    return files.filter((u) => (side === 'front' ? (u.cc_side || 'front') === 'front' : u.cc_side === 'back'));
}

// Se todos os titulares se identificam com Cartão de Cidadão: decide a frase
// do «Submeter» bloqueado (frente e verso do CC, ou o documento de identificação).
export function identityAllCc(requiredDocuments) {
    const identityReq = (requiredDocuments || []).find((req) => req.is_cc);
    return (identityReq?.slots || []).every(isCcSlot);
}
