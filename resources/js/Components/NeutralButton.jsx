import { legacyButton } from "@/Components/legacyButton";

const Dark = legacyButton("dark");
const Light = legacyButton("secondary");

/**
 * `variant="dark"` (por omissão) → `<Button variant="dark">`; qualquer outro
 * valor era o botão branco → `secondary` (LF-100369 F5).
 */
export default function NeutralButton({ variant = "dark", ...props }) {
    return variant === "dark" ? <Dark {...props} /> : <Light {...props} />;
}
