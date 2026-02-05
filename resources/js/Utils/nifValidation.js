export const validateNIF = (nif, isForeign = false, isOptional = true) => {
    if (!nif) return isOptional ? null : 'O NIF é obrigatório.';

    if (isForeign) {
        if (!/^[a-zA-Z0-9]+$/.test(nif)) return 'O NIF estrangeiro deve conter apenas letras e números.';
        if (nif.length < 5) return 'O NIF estrangeiro deve ter pelo menos 5 caracteres.';
        if (nif.length > 20) return 'O NIF estrangeiro não pode ter mais de 20 caracteres.';
    } else {
        if (!/^\d{9}$/.test(nif)) return 'O NIF deve ter exatamente 9 dígitos.';
    }
    return null;
};
