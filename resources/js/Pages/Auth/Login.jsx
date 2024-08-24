import Checkbox from "@/Components/Checkbox";
import GuestLayout from "@/Layouts/GuestLayout";
import InputError from "@/Components/InputError";
import LoginButton from "@/Components/Login/LoginButton";
import LoginInput from "@/Components/Login/LoginInput";

import TextInput from "@/Components/TextInput";
import { Head, Link, useForm } from "@inertiajs/react";
import { IoIosMail } from "react-icons/io";

export default function Login({ status, canResetPassword }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        email: "",
        password: "",
        remember: false,
    });

    const submit = (e) => {
        e.preventDefault();

        post(route("login"), {
            onFinish: () => reset("password"),
        });
    };

    return (
        <GuestLayout>
            <Head title="Log in" />

                <div className="flex flex-col items-center space-y-2 sm:mt-20 mt-10">
                <span className="sm:text-5xl text-3xl font-black uppercase text-white">Olá,</span>
                <span className="sm:text-3xl text-xl font-black uppercase text-white">Bem vindo/a de volta</span>

            </div>

            <div>
                {status && (
                    <div className="mb-4 font-medium text-sm text-green-600">
                        {status}
                    </div>
                )}

                <form onSubmit={submit}>
                    <div className="flex-col mt-10 space-y-6">
                        <LoginInput
                            id="email"
                            type="email"
                            name="email"
                            value={data.email}
                            autoComplete="username"
                            onChangeCallback={(e) =>
                                setData("email", e.target.value)
                            }
                        ></LoginInput>

                        <LoginInput
                            id="password"
                            type="password"
                            name="password"
                            value={data.password}
                            autoComplete="current-password"
                            onChangeCallback={(e) =>
                                setData("password", e.target.value)
                            }
                            errorMessage={errors.password}
                        />
                    </div>

                    <div className="flex-col mt-8">
                        <label className="flex items-center justify-center">
                            <Checkbox
                                name="remember"
                                className="opacity-60"
                                checked={data.remember}
                                onChange={(e) =>
                                    setData("remember", e.target.checked)
                                }
                            />
                            <span className="ms-2 text-sm text-white">
                                Guardar login
                            </span>
                        </label>

                        {canResetPassword && (
                            <div className="flex mt-4 justify-center">
                                <Link
                                    href={route("password.request")}
                                    className="underline text-sm text-white"
                                >
                                    Esqueci a minha password
                                </Link>
                            </div>
                        )}

                        <div className="flex mt-4 justify-center">
                            <LoginButton disabled={processing}>
                                Login
                            </LoginButton>
                        </div>
                    </div>
                </form>
            </div>
        </GuestLayout>
    );
}
