import { legacyButton } from "@/Components/legacyButton";

/**
 * Botão branco com borda: invólucro de `<Button variant="secondary">`
 * (LF-100369 F5). `type="button"` por omissão, como sempre foi.
 */
export default legacyButton("secondary", { type: "button" });
