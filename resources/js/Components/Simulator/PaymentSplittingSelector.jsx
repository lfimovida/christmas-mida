import { useId, useState } from "react";
import { BiChevronDown } from "react-icons/bi";
import InputError from "@/Components/InputError";

// `errorMessage` (LF-100259): texto debaixo do campo + contorno vermelho, como
// nos outros inputs; sem ele fica exactamente como estava.
//
// LF-100369 B7/B10 — era um input readOnly que abria uma lista de <div>: não
// abria com o teclado (Enter, Espaço, setas) e, como o Fracionamento é
// obrigatório no Vida Pleno, quem usa só o teclado não conseguia simular. Um
// <select> nativo abre com o teclado e, no telemóvel, com o seletor do sistema.
export default function PaymentSplittingSelector({
    paymentSplittings,
    onChange,
    errorMessage = null,
}) {
    const id = useId();
    const errorId = `${id}-error`;
    const [value, setValue] = useState("");

    const handleChange = (e) => {
        setValue(e.target.value);
        const option = paymentSplittings.find((o) => String(o.rv_code) === e.target.value);
        if (option) onChange(option.rv_code);
    };

    return (
        <>
            <label htmlFor={id} className="pt-4 pb-4">Fracionamento</label>
            <div className="w-2/4 relative">
                <select
                    id={id}
                    name="parcel"
                    value={value}
                    onChange={handleChange}
                    aria-invalid={errorMessage ? true : undefined}
                    aria-describedby={errorMessage ? errorId : undefined}
                    className={`appearance-none w-full rounded-full bg-neutral-100 text-primary p-4 pr-10 font-semibold focus:outline-none focus:ring-2 ${
                        errorMessage
                            ? "border border-red-500 focus:border-red-500 focus:ring-red-300"
                            : "border border-transparent focus:border-primary focus:ring-accent"
                    }`}
                >
                    <option value="" disabled>
                        Escolher
                    </option>
                    {paymentSplittings.map((option) => (
                        <option key={option.rv_code} value={String(option.rv_code)}>
                            {option.name}
                        </option>
                    ))}
                </select>
                <BiChevronDown
                    aria-hidden="true"
                    className="pointer-events-none absolute right-4 top-1/2 -translate-y-1/2 text-accent-ink font-bold"
                />
                <InputError id={errorId} message={errorMessage} />
            </div>
        </>
    );
}
