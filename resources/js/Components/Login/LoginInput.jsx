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
            <div
                className={
                    "w-full inline-flex items-center bg-white rounded-3xl " +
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
                    className={"w-full border-none bg-white"}
                    autoComplete={autoComplete}
                    onChange={onChangeCallback}
                />
                {isPasswordField && (
                    <button
                        type="button"
                        onClick={() => setShowPassword(!showPassword)}
                        className="mr-3 cursor-pointer focus:outline-none"
                        aria-label={showPassword ? "Hide password" : "Show password"}
                    >
                        {showPassword ? (
                            <FaEyeSlash className={iconColor} size={22} />
                        ) : (
                            <FaEye className={iconColor} size={22} />
                        )}
                    </button>
                )}
            </div>
            <InputError className="mt-2 text-center text-red-400" message={errorMessage} />
        </div>
    );
}
