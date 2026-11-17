import { useState } from "react";

import GuestLayout from "@/Layouts/LoginLayout";
import InputError from "@/Components/InputError";
import InputLabel from "@/Components/InputLabel";
import PrimaryButton from "@/Components/PrimaryButton";
import TextInput from "@/Components/TextInput";
import { Head, Link, useForm } from "@inertiajs/react";
import DateInput from "@/Components/DateInput";
import { format } from "date-fns";

const GenericInputLabel = ({ htmlFor, value }) => {
    return (
        <InputLabel
            className="text-white text-center"
            htmlFor={htmlFor}
            value={value}
        />
    );
};

export default function Register({ roles }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        name: "",
        email: "",
        password: "",
        password_confirmation: "",
        role: "",
        register_date: format(new Date(), "yyyy-MM-dd"),
    });

    const submit = (e) => {
        e.preventDefault();

        post(route("register"), {
            onFinish: () => reset("password", "password_confirmation"),
        });
    };

    return (
        <GuestLayout>
            <Head title="Registar" />

            <form
                className="flex flex-col items-center justify-center"
                onSubmit={submit}
            >
                <div className="mt-10">
                    <GenericInputLabel htmlFor="name" value="Name" />
                    <TextInput
                        id="name"
                        name="name"
                        value={data.name}
                        className="mt-1 block w-full"
                        autoComplete="name"
                        isFocused={true}
                        onChange={(e) => setData("name", e.target.value)}
                        required
                    />

                    <InputError message={errors.name} className="mt-2 text-red-400" />
                </div>

                <div className="mt-4">
                    <GenericInputLabel htmlFor="email" value="Email" />

                    <TextInput
                        id="email"
                        type="email"
                        name="email"
                        value={data.email}
                        className="mt-1 block w-full"
                        autoComplete="username"
                        onChange={(e) => setData("email", e.target.value)}
                        required
                    />

                    <InputError message={errors.email} className="mt-2 text-red-400" />
                </div>

                <div className="mt-4">
                    <GenericInputLabel htmlFor="password" value="Palavra-passe" />

                    <TextInput
                        id="password"
                        type="password"
                        name="password"
                        value={data.password}
                        className="mt-1 block w-full"
                        autoComplete="new-password"
                        onChange={(e) => setData("password", e.target.value)}
                        required
                    />

                    <InputError message={errors.password} className="mt-2 text-red-400" />
                </div>

                <div className="mt-4">
                    <GenericInputLabel
                        htmlFor="password_confirmation"
                        value="Confirmar palavra-passe"
                    />

                    <TextInput
                        id="password_confirmation"
                        type="password"
                        name="password_confirmation"
                        value={data.password_confirmation}
                        className="mt-1 block w-full"
                        autoComplete="new-password"
                        onChange={(e) =>
                            setData("password_confirmation", e.target.value)
                        }
                        required
                    />

                    <InputError
                        message={errors.password_confirmation}
                        className="mt-2 text-red-400"
                    />
                </div>

                <div className="mt-4">
                    <GenericInputLabel htmlFor="role" value="Roles" />

                    <select
                        id="role"
                        value={data.role}
                        onChange={(e) => setData("role", e.target.value)}
                        className="border-none focus:ring-0 rounded-full shadow-sm"
                    >
                        <option value=""></option>
                        {roles.map((role, i) => (
                            <option key={i} value={role.name}>
                                {role.display_name}
                            </option>
                        ))}
                    </select>
                </div>

                <div className="mt-4">
                    <GenericInputLabel
                        htmlFor="register_date"
                        value="Data de entrada"
                    />

                    <DateInput
                        optional
                        id="register_date"
                        name="register_date"
                        value={data.register_date}
                        onChange={(e) =>
                            setData("register_date", e.target.value)
                        }
                    />

                    <InputError
                        message={errors.register_date}
                        className="mt-2 text-red-400"
                    />
                </div>

                <div className="flex items-center justify-end mt-4">
                    <PrimaryButton
                        className="bg-accent ms-4"
                        disabled={processing}
                    >
                        Register
                    </PrimaryButton>
                </div>
            </form>
        </GuestLayout>
    );
}
