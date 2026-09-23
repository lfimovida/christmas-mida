// LF-100294 — o nome da saudação do topo («Olá …»).
//
// O formato é deliberado desde fev/2025: primeiro nome + inicial do último
// nome e ponto («Ana Matos» → «Ana M.»). Não há nenhum corte do último
// carácter. O «Utilizador 20» → «Utilizador 2.» do card vem daqui: a
// «inicial» de «20» é «2», e o resultado é o nome de OUTRA pessoa.
//
// Só se abrevia o que é um nome: se o último token não começa por uma letra
// (um número, como nas contas sintéticas «Utilizador N»), mostra-se inteiro.
export function greetingName(fullName) {
    const parts = String(fullName ?? '').trim().split(/\s+/).filter(Boolean);

    if (parts.length === 0) return '';

    const first = parts[0];
    if (parts.length === 1) return first;

    const last = parts[parts.length - 1];
    if (!/^\p{L}/u.test(last)) return `${first} ${last}`;

    return `${first} ${last.charAt(0)}.`;
}
