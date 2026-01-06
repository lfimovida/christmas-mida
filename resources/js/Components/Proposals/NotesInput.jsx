import TextAreaInput from "../TextAreaInput";

export default function NotesInput({ value, onChange, hasError, placeholder, optional = true }) {
    return (
        <TextAreaInput
            id="notes"
            type="text"
            name="notes"
            title="NOTAS"
            value={value}
            optional={optional}
            placeholder={placeholder ?? "Ex: desconto aplicado, melhor hora para entrar em contacto com o cliente, uso e porte de arma, etc"}
            onChange={(e) => onChange(e.target.value)}
            errorMessage={hasError && "Insira as notas em falta"}
        />
    );
}
