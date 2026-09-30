import { formatEuros } from './realEstateProcess.js';

// LF-100430 — delega no formatEuros, o formatador de euros pt-PT do resto da
// aplicação. Antes era `toLocaleString('pt-PT', {style: 'currency'})`, e o Intl
// pt-PT (minimumGroupingDigits: 2) NÃO agrupa números de 4 dígitos: os ecrãs de
// comissões e o PDF mostravam «1500,00 €» ao lado de «15 000,00 €», e o mesmo
// valor saía «1 500,00 €» nos ecrãs formatados pelo PHP (number_format). Uma
// string (coluna decimal sem cast) passava intacta, com ponto e sem €; e um
// null rebentava a página com `null.toLocaleString`.
//
// O que fica diferente do formatEuros, de propósito:
//   • negativos com «-» (hífen), não com «−» (U+2212): o PDF de comissões usa a
//     Helvetica de base do @react-pdf/renderer (codificação WinAnsi), que não
//     tem o U+2212 — o sinal das devoluções e dívidas desapareceria do PDF. Os
//     ecrãs de comissões já mostravam «-», e assim continuam.
//   • null/undefined/'' e não-números dão «—», como no formatEuros.
export const formatarCurrency = (value) => formatEuros(value).replace('\u2212', '-');
