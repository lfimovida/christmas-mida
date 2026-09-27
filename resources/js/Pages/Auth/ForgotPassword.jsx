import GuestLayout from "@/Layouts/LoginLayout";
import InputError from "@/Components/InputError";
import TextInput from "@/Components/TextInput";
import { Head, useForm } from "@inertiajs/react";
import LoginButton from "@/Components/Login/LoginButton";
import { IoIosMail } from "react-icons/io";

export default function ForgotPassword({ status }) {
    const { data, setData, post, processing, errors } = useForm({
        email: "",
    });

    const submit = (e) => {
        e.preventDefault();

        post(route("password.email"));
    };

    const hasErrorMessage = errors.mail != null;
    const errorClasses = hasErrorMessage
        ? "border-2 border-red-500"
        : "border-none";
    const iconColor = hasErrorMessage ? "text-red-500" : "text-accent-ink";

    return (
        <GuestLayout>
            <Head title="Recuperar Password" />

            <div className="text-lg text-white sm:mt-20 mt-10 font-semibold text-center">
                Oops! Esqueceu a palavra-passe? Não se preocupe, acontece aos melhores!
                Basta digitar o seu e-mail e, como magia, enviaremos um link
                para redefinir a sua palavra-passe.
            </div>

            <form className="mt-4" onSubmit={submit}>
                <div
                    className={
                        "w-full inline-flex items-center bg-white rounded-3xl " +
                        errorClasses
                    }
                >
                    <div className="ml-3">
                        <IoIosMail className={iconColor} size={25} />
                    </div>

                    <TextInput
                        id="email"
                        type="email"
                        name="email"
                        value={data.email}
                        className="bg-white"
                        onChange={(e) => setData("email", e.target.value)}
                    />
                </div>

                <InputError
                    message={errors.email}
                    className="mt-2 text-center text-red-400"
                />

                {status && (
                    <div className="mt-2 font-medium text-sm text-green-400">
                        {status}
                    </div>
                )}

                <div className="flex mt-4 justify-center">
                    <LoginButton disabled={processing}>
                        Enviar Email
                    </LoginButton>
                </div>
            </form>
        </GuestLayout>
    );
}
