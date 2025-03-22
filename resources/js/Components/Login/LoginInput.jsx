import TextInput from "@/Components/TextInput";
import { IoIosMail } from "react-icons/io";
import { FaLock } from "react-icons/fa";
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
    const hasErrorMessage = errorMessage != null;
    const errorClasses = hasErrorMessage
        ? "border-2 border-red-500"
        : "border-none";
    const iconColor = hasErrorMessage ? "text-red-500" : "text-lf-blue";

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
                    type={type}
                    name={name}
                    value={value}
                    className={"w-full border-none bg-white lowercase"}
                    autoComplete={autoComplete}
                    onChange={onChangeCallback}
                />
            </div>
            <InputError className="mt-2 text-center" message={errorMessage} />
        </div>
    );
}
