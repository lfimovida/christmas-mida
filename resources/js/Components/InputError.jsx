import { cn } from "@/lib/utils";

/**
 * Erro de validação por baixo de um campo.
 *
 * red-600 dá 4,8:1 sobre branco (o red-400 de antes dava 2,77:1 e falhava a
 * WCAG). Nos ecrãs de fundo escuro (LoginLayout) passa-se `text-red-400` em
 * `className`: aí é o vermelho claro que se lê. `aria-live` faz o leitor de
 * ecrã anunciar o erro quando ele aparece; quem quiser ligar o erro ao campo
 * passa `id` e põe `aria-describedby` no input (o TextInput já o faz).
 */
export default function InputError({ message, className = "", ...props }) {
    return message ? (
        <p
            aria-live="polite"
            {...props}
            className={cn("font-semibold text-red-600 text-sm mb-1", className)}
        >
            {message}
        </p>
    ) : null;
}
