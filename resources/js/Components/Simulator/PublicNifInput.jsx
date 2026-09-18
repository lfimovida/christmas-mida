import NifInput from "@/Components/NifInput";
import { PUBLIC_NIF_CAPTION, PUBLIC_NIF_PLACEHOLDER, PUBLIC_NIF_TITLE } from "@/Utils/publicNif";

// LF-1136 — campo NIF dos simuladores públicos (vida, saúde, acidentes
// pessoais): claramente opcional, com a legenda que explica porque é pedido.
// A validação (formato, quando preenchido) continua nos simuladores e no
// servidor; aqui só a apresentação.
export default function PublicNifInput({ value, onChange, isForeign, onForeignChange }) {
    return (
        <NifInput
            name="policyHolderNIF"
            title={PUBLIC_NIF_TITLE}
            placeholder={PUBLIC_NIF_PLACEHOLDER}
            hint={PUBLIC_NIF_CAPTION}
            className="bg-white text-primary p-4"
            value={value}
            onChange={onChange}
            isForeign={isForeign}
            onForeignChange={onForeignChange}
            optional
            noUppercase={true}
        />
    );
}
