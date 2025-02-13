import Checkbox from "@/Components/Checkbox";
import LoginLayout from "@/Layouts/LoginLayout";
import LoginButton from "@/Components/Login/LoginButton";
import LoginInput from "@/Components/Login/LoginInput";
import { Head, Link, useForm } from "@inertiajs/react";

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
        <LoginLayout>
            <Head title="Log in" />

            <div className="flex flex-col items-center space-y-2 sm:mt-20 mt-10">
                <span className="sm:text-5xl text-3xl font-black uppercase text-white">
                    Olá,
                </span>
                <span className="sm:text-3xl text-xl font-black uppercase text-white">
                    Bem vindo/a de volta
                </span>
            </div>

            <div className="flex justify-center">
                <div className="mt-10  inline-flex justify-center items-center px-4 py-1 mx-auto">
                    <span className="flex justify-center sm:text-lg text-sm text-center font-bold text-white">
                        Área reservada para membros L&F
                    </span>
                </div>
            </div>
            <div>
                <form onSubmit={submit}>
                    <div className="flex-col mt-2 space-y-6">
                        <LoginInput
                            id="email"
                            type="email"
                            name="email"
                            value={data.email}
                            autoComplete="username"
                            onChangeCallback={(e) =>
                                setData("email", e.target.value)
                            }
                            errorMessage={errors.email}
                        />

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
        </LoginLayout>
    );
}
