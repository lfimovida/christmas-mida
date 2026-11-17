// O estilo único dos campos (LF-100369 F5, DESIGN-proposta §7): input, select
// e textarea. Antes havia 37 combinações medidas de altura, raio, fundo e borda.
//
// • 40 px (`md`, backoffice) ou 48 px (`lg`, formulários públicos); pílula para
//   input/select, 16 px de raio para textarea;
// • fundo #F5F5F5, borda transparente, texto #212121 a 16 px (menos que 16 px
//   faz o iOS ampliar a página ao focar), placeholder #616161;
// • foco visível: borda #333 + anel dourado de 2 px (nunca `focus:ring-0` sem
//   substituto);
// • erro: borda #B91C1C; desactivado: fundo #E6E6E6, texto #616161.
//
// Devolve uma string de classes; quem chama junta as suas (largura, margens)
// com `cn(fieldClass(), "…")`, e o `twMerge` do `cn` deixa as de quem chama
// ganhar em caso de conflito.
import { cn } from "./utils.js";

const BASE =
    "block w-full border bg-neutral-50 text-base text-neutral-900 placeholder:text-neutral-600 " +
    "focus:outline-none focus:ring-2 focus:ring-accent focus:ring-offset-0 " +
    "disabled:cursor-not-allowed disabled:bg-neutral-100 disabled:text-neutral-600 " +
    "transition-colors duration-150 motion-reduce:transition-none";

const OK = "border-transparent focus:border-neutral-800";
const INVALID = "border-danger focus:border-danger";

const SIZES = {
    md: "h-10 px-4",
    lg: "h-12 px-5",
};

export function fieldClass({ size = "md", invalid = false, multiline = false } = {}) {
    return cn(
        BASE,
        invalid ? INVALID : OK,
        multiline ? "min-h-[6rem] rounded-2xl px-4 py-2" : cn("rounded-full py-0", SIZES[size] ?? SIZES.md),
    );
}
