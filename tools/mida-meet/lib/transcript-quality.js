// Offline comparison. Agreement between two engines is NOT measured accuracy.
export function words(text) {
    return String(text ?? '').normalize('NFKC').toLocaleLowerCase('pt-PT').match(/[\p{L}\p{N}]+/gu) || [];
}

/** Case/punctuation insensitive WER; accents and words remain significant. */
export function wordErrors(reference, hypothesis) {
    const a = words(reference), b = words(hypothesis);
    if (a.length > 5000 || b.length > 5000) throw Error('WER_INPUT_TOO_LONG');
    const d = Array.from({ length: a.length + 1 }, () => new Uint16Array(b.length + 1));
    for (let i = 0; i <= a.length; i++) d[i][0] = i;
    for (let j = 0; j <= b.length; j++) d[0][j] = j;
    for (let i = 1; i <= a.length; i++) for (let j = 1; j <= b.length; j++) {
        d[i][j] = Math.min(d[i - 1][j] + 1, d[i][j - 1] + 1, d[i - 1][j - 1] + Number(a[i - 1] !== b[j - 1]));
    }
    let i = a.length, j = b.length, substitutions = 0, deletions = 0, insertions = 0;
    const alignment = [];
    while (i || j) {
        if (i && j && d[i][j] === d[i - 1][j - 1] + Number(a[i - 1] !== b[j - 1])) {
            const same = a[i - 1] === b[j - 1];
            alignment.push({ type: same ? 'correct' : 'substitution', reference: a[--i], hypothesis: b[--j] });
            if (!same) substitutions++;
        } else if (i && d[i][j] === d[i - 1][j] + 1) {
            deletions++; alignment.push({ type: 'deletion', reference: a[--i] });
        } else { insertions++; alignment.push({ type: 'insertion', hypothesis: b[--j] }); }
    }
    const errors = substitutions + deletions + insertions;
    return { referenceWords: a.length, hypothesisWords: b.length, errors, substitutions, deletions, insertions,
        wer: a.length ? errors / a.length : null, emptyReference: !a.length, alignment: alignment.reverse() };
}
