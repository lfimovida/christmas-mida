import { useState } from "react";
import TextInput from "@/Components/TextInput";
import { IoIosMail } from "react-icons/io";
import { FaLock, FaEye, FaEyeSlash } from "react-icons/fa";
import InputError from "../InputError";

export default function LoginInput({
    id,
    type,
    name,
    value,
    autoComplete,
    onChangeCallback,
    errorMessage = null,
    // LF-100369 C1 — nome do campo. Visualmente o ícone basta; o <label>
    // sr-only é o que o leitor de ecrã lê (antes o campo não tinha nome).
    label = null,
}) {
    const [showPassword, setShowPassword] = useState(false);
    const hasErrorMessage = errorMessage != null;
    const errorClasses = hasErrorMessage
        ? "border-2 border-red-500"
        : "border-none";
    const iconColor = hasErrorMessage ? "text-red-500" : "text-accent";
    const isPasswordField = type === "password";
    const inputType = isPasswordField && showPassword ? "text" : type;

    return (
        <div>
            {label && (
                <label htmlFor={id} className="sr-only">
                    {label}
                </label>
            )}
            {/* Hotfix 12.1 — o anel de foco do campo partilhado (fieldClass)
                desenhava uma pílula dentro da caixa branca. O anel passa para a
                caixa inteira (ícone incluído) e o campo de dentro fica sem anel;
                o botão do olho mantém o seu, por isso `has-[input:focus]` e não
                `focus-within`. */}
            <div
                className={
                    "w-full inline-flex items-center bg-white rounded-2xl has-[input:focus]:ring-2 has-[input:focus]:ring-accent " +
                    errorClasses
                }
            >
                <div className="ml-3">
                    {type === "password" ? (
                        <FaLock className={iconColor} size={22} />
                    ) : (
                        <IoIosMail className={iconColor} size={25} />
                    )}
                </div>

                <TextInput
                    id={id}
                    type={inputType}
                    name={name}
                    value={value}
                    className={"w-full border-none bg-white focus:ring-0"}
                    autoComplete={autoComplete}
                    onChange={onChangeCallback}
                    aria-invalid={hasErrorMessage ? true : undefined}
                    aria-describedby={hasErrorMessage ? `${id}-error` : undefined}
                />
                {isPasswordField && (
                    <button
                        type="button"
                        onClick={() => setShowPassword(!showPassword)}
                        className="mr-1 inline-flex items-center justify-center w-11 h-11 rounded-full cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                        aria-label={showPassword ? "Ocultar palavra-passe" : "Mostrar palavra-passe"}
                        aria-pressed={showPassword}
                    >
                        {showPassword ? (
                            <FaEyeSlash className={iconColor} size={22} />
                        ) : (
                            <FaEye className={iconColor} size={22} />
                        )}
                    </button>
                )}
            </div>
            <InputError id={`${id}-error`} className="mt-2 text-center text-red-400" message={errorMessage} />
        </div>
    );
}
