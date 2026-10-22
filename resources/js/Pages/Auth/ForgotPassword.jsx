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

    const hasErrorMessage = errors.email != null;
    const errorClasses = hasErrorMessage
        ? "border-2 border-red-500"
        : "border-none";
    const iconColor = hasErrorMessage ? "text-red-500" : "text-accent-ink";

    return (
        <GuestLayout>
            <Head title="Recuperar palavra-passe" />

            <h1 className="text-2xl text-white sm:mt-20 mt-10 font-black text-center">
                Recuperar palavra-passe
            </h1>
            <p className="mt-3 text-lg text-white font-semibold text-center">
                Indique o email da sua conta. Enviamos um link para definir uma
                palavra-passe nova.
            </p>

            <form className="mt-4" onSubmit={submit}>
                <label htmlFor="email" className="sr-only">Email</label>
                <div
                    className={
                        "w-full inline-flex items-center bg-white rounded-2xl " +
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
                        autoComplete="email"
                        aria-invalid={errors.email ? true : undefined}
                        aria-describedby={errors.email ? "email-error" : undefined}
                        onChange={(e) => setData("email", e.target.value)}
                    />
                </div>

                <InputError
                    id="email-error"
                    message={errors.email}
                    className="mt-2 text-center text-red-400"
                />

                {status && (
                    <div role="status" className="mt-2 font-medium text-sm text-green-400">
                        {status}
                    </div>
                )}

                <div className="flex mt-4 justify-center">
                    <LoginButton disabled={processing}>
                        {processing ? "A enviar…" : "Enviar link"}
                    </LoginButton>
                </div>
            </form>
        </GuestLayout>
    );
}
