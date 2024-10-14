import TextInput from "@/Components/TextInput";
import InputError from "@/Components/InputError";
import { IoIosMail } from "react-icons/io";
import { FaLock } from "react-icons/fa";

export default function LoginInput({
    className = "",
    id,
    type,
    name,
    value,
    autoComplete,
    onChangeCallback,
    errorMessage = null,
}) {
    return (
        <div>
            <InputError className="mb-2 text-red-500" message={errorMessage} />

            <div className="w-full inline-flex items-center bg-white rounded-3xl">
                <div className="ml-3">
                    {type === "password" ? (
                        <FaLock
                            style={{
                                color: "#00A4DF",
                                fontSize: "20px",
                            }}
                        />
                    ) : (
                        <IoIosMail
                            style={{
                                color: "#00A4DF",
                                fontSize: "24px",
                            }}
                        />
                    )}
                </div>

                <TextInput
                    id={id}
                    type={type}
                    name={name}
                    value={value}
                    className={"w-full grow border-none " + className}
                    autoComplete={autoComplete}
                    onChange={onChangeCallback}
                />
            </div>
        </div>
    );
}
