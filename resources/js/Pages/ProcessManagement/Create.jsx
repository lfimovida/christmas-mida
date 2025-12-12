import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router, useForm } from "@inertiajs/react";
import { FaArrowLeft, FaSpinner } from "react-icons/fa";
import PrimaryButton from "@/Components/PrimaryButton";
import TextInput from "@/Components/TextInput";
import InputError from "@/Components/InputError";
import { useState } from "react";

export default function Create({ auth }) {
    const { data, setData, post, processing, errors } = useForm({
        requested_capital: "",
        client_name: "",
        client_email: "",
        client_phone: "",
        priority: "media",
    });

    const submit = (e) => {
        e.preventDefault();
        post(route('process.store'), {
            onSuccess: () => {
                // Redirect handled by backend
            },
        });
    };

    return (
        <AuthenticatedLayout
            bgColor="bg-lf-gray"
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Criar Novo Processo de Crédito
                </h2>
            }
        >
            <Head title="Criar Novo Processo de Crédito" />
            <div className="pt-6 sm:pt-8 md:pt-12 px-2 sm:px-6 md:px-12 lg:px-20 xl:px-40 bg-lf-gray min-h-screen">
                {/* Header Section */}
                <section className="mb-6">
                    <button
                        onClick={() => router.visit(route('processes'))}
                        className="flex items-center gap-2 text-primary hover:text-primary/80 transition-colors mb-4"
                    >
                        <FaArrowLeft />
                        <span>Voltar</span>
                    </button>
                    <span className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-primary">
                        CRIAR NOVO PROCESSO DE CRÉDITO
                    </span>
                </section>

                {/* Form Section */}
                <section className="bg-white rounded-2xl p-6 sm:p-8 shadow-below max-w-2xl">
                    <form onSubmit={submit} className="space-y-6">
                        {/* Client Information */}
                        <div>
                            <h3 className="text-primary font-bold text-lg mb-4">Informações do Cliente</h3>
                            <div className="space-y-4">
                                <div>
                                    <label className="block text-sm font-bold text-gray-700 mb-2">
                                        Nome do Cliente *
                                    </label>
                                    <TextInput
                                        type="text"
                                        value={data.client_name}
                                        onChange={(e) => setData('client_name', e.target.value)}
                                        className="w-full"
                                        required
                                    />
                                    <InputError message={errors.client_name} />
                                </div>

                                <div>
                                    <label className="block text-sm font-bold text-gray-700 mb-2">
                                        Email *
                                    </label>
                                    <TextInput
                                        type="email"
                                        value={data.client_email}
                                        onChange={(e) => setData('client_email', e.target.value)}
                                        className="w-full"
                                        required
                                    />
                                    <InputError message={errors.client_email} />
                                </div>

                                <div>
                                    <label className="block text-sm font-bold text-gray-700 mb-2">
                                        Telefone *
                                    </label>
                                    <TextInput
                                        type="text"
                                        value={data.client_phone}
                                        onChange={(e) => setData('client_phone', e.target.value)}
                                        className="w-full"
                                        required
                                    />
                                    <InputError message={errors.client_phone} />
                                </div>
                            </div>
                        </div>

                        {/* Funding Information */}
                        <div>
                            <h3 className="text-primary font-bold text-lg mb-4">Informações do Financiamento</h3>
                            <div className="space-y-4">
                                <div>
                                    <label className="block text-sm font-bold text-gray-700 mb-2">
                                        Capital Requisitado (€) *
                                    </label>
                                    <TextInput
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        value={data.requested_capital}
                                        onChange={(e) => setData('requested_capital', e.target.value)}
                                        className="w-full"
                                        required
                                    />
                                    <InputError message={errors.requested_capital} />
                                </div>

                                <div>
                                    <label className="block text-sm font-bold text-gray-700 mb-2">
                                        Prioridade
                                    </label>
                                    <select
                                        value={data.priority}
                                        onChange={(e) => setData('priority', e.target.value)}
                                        className="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-lf-blue"
                                    >
                                        <option value="alta">Alta</option>
                                        <option value="media">Média</option>
                                        <option value="baixa">Baixa</option>
                                    </select>
                                    <InputError message={errors.priority} />
                                </div>
                            </div>
                        </div>

                        {/* Action Buttons */}
                        <div className="flex gap-4 pt-4">
                            <button
                                type="button"
                                onClick={() => router.visit(route('processes'))}
                                className="flex-1 bg-gray-200 text-gray-700 px-6 py-2 rounded-lg text-sm font-medium hover:bg-gray-300 transition-colors"
                            >
                                Cancelar
                            </button>
                            <PrimaryButton
                                type="submit"
                                disabled={processing}
                                className="flex-1"
                            >
                                {processing ? (
                                    <>
                                        <FaSpinner className="animate-spin inline mr-2" />
                                        A criar...
                                    </>
                                ) : (
                                    "Criar Processo"
                                )}
                            </PrimaryButton>
                        </div>
                    </form>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}

