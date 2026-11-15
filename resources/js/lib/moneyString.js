// LF-1612 — leitura de um montante escrito em pt-PT.
//
// Em pt-PT o PONTO agrupa milhares e a VÍRGULA é o separador decimal. A versão
// anterior tratava o último `,` ou `.` como decimal, por isso «250.000» ficava
// 250 (e «1.234» ficava 1,234).
//
// Regras (devolve sempre "1234.56", ponto decimal, ou "" se não houver dígitos):
//   • há vírgula  -> a ÚLTIMA vírgula é o decimal; todos os pontos (e vírgulas
//     anteriores) são milhares: «250.000,50» = 250000.50, «12,5» = 12.5,
//     «1,234,567» = 1234567.
//   • só pontos, 2 ou mais -> milhares: «1.234.567» = 1234567.
//   • um só ponto:
//       - 1-3 dígitos (sem zero à frente), ponto, exatamente 3 dígitos
//         -> milhares: «250.000» = 250000, «1.234» = 1234;
//       - qualquer outra coisa -> decimal: «12.5», «1234.56», «0.500», «1.2».
//     (Dinheiro nunca se escreve com 3 casas decimais; e quem cola «1234.56»
//     de um Excel inglês continua a ser lido como 1234,56.)
//   • espaços (normais, NBSP, NNBSP) são ignorados: «1 234,56» = 1234.56.
//   • um separador final fica sem efeito: «250.» = 250.
//   • o campo não aceita sinal: não há negativos.
export function normalizeMoneyString(raw) {
    const trimmed = (raw ?? "").toString().trim();
    if (trimmed === "") return "";
    // Só dígitos e separadores; tudo o resto (espaços de milhares incluídos) cai.
    const cleaned = trimmed.replace(/[^0-9.,]/g, "");
    if (cleaned === "") return "";

    const lastComma = cleaned.lastIndexOf(",");
    if (lastComma >= 0) {
        const intPart = cleaned.slice(0, lastComma).replace(/[.,]/g, "");
        const fracPart = cleaned.slice(lastComma + 1).replace(/[.,]/g, "");
        return fracPart === "" ? intPart : `${intPart}.${fracPart}`;
    }

    const dots = cleaned.split(".").length - 1;
    if (dots === 0) return cleaned;
    if (dots > 1) return cleaned.replace(/\./g, "");
    // Um só ponto.
    if (/^[1-9]\d{0,2}\.\d{3}$/.test(cleaned)) return cleaned.replace(".", "");
    const [intPart, fracPart] = cleaned.split(".");
    return fracPart === "" ? intPart : `${intPart}.${fracPart}`;
}
