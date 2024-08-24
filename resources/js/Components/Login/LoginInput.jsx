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
            <InputError className="text-center mb-2" message={errorMessage} />

            <div className="flex items-center justify-center">
                <div className="inline-flex items-center bg-white  w-4/5 rounded-3xl">
                    <div className="flex items-center ml-3">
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
                        className={
                            "w-full border-none focus:ring-0" + className
                        }
                        autoComplete={autoComplete}
                        onChange={onChangeCallback}
                    />
                </div>
            </div>
        </div>
    );
}
