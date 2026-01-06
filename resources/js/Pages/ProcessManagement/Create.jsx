import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router, useForm } from "@inertiajs/react";
import { FaArrowLeft, FaSpinner, FaSearch } from "react-icons/fa";
import PrimaryButton from "@/Components/PrimaryButton";
import TextInput from "@/Components/TextInput";
import InputError from "@/Components/InputError";
import { useState, useMemo } from "react";

export default function Create({ auth, users = [], canCreateProcesso = false }) {
    const [searchQuery, setSearchQuery] = useState("");
    const { data, setData, post, processing, errors } = useForm({
        creator_id: null,
        requested_capital: "",
        client_name: "",
        client_email: "",
        client_phone: "",
        priority: "media",
    });

    // Filter users based on search query
    const filteredUsers = useMemo(() => {
        if (!users || users.length === 0) {
            return [];
        }
        if (!searchQuery.trim()) {
            return users;
        }
        const query = searchQuery.toLowerCase();
        return users.filter(user => 
            user.name.toLowerCase().includes(query) || 
            (user.email && user.email.toLowerCase().includes(query))
        );
    }, [users, searchQuery]);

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
                        {/* Agent Association Section - Only for users who can create processes */}
                        {canCreateProcesso && (
                            <div>
                                <h3 className="text-primary font-bold text-lg mb-4">Associar Agente</h3>
                                <p className="text-sm text-gray-600 mb-4">
                                    Opcionalmente, pode associar este processo a um agente. Se não selecionar nenhum agente, o processo será associado a si.
                                </p>
                                <div className="space-y-4">
                                    {/* Search Input */}
                                    <div>
                                        <div className="flex items-center rounded-full bg-white px-4 py-2 border border-gray-300 focus-within:border-primary focus-within:ring-2 focus-within:ring-primary/20">
                                            <input
                                                type="text"
                                                className="flex-1 bg-transparent border-none outline-none text-gray-900 placeholder-gray-500 focus:outline-none focus:ring-0"
                                                placeholder="Pesquisar por nome ou email..."
                                                value={searchQuery}
                                                onChange={(e) => setSearchQuery(e.target.value)}
                                            />
                                            <FaSearch className="w-4 h-4 text-accent" />
                                        </div>
                                    </div>

                                    {/* Users List */}
                                    <div className="max-h-64 overflow-y-auto border border-gray-200 rounded-lg p-4">
                                        {users.length > 0 ? (
                                            <>
                                                <div className="mb-2">
                                                    <label className="flex items-center cursor-pointer hover:bg-gray-50 p-2 rounded">
                                                        <input
                                                            type="radio"
                                                            name="creator_id"
                                                            value=""
                                                            checked={!data.creator_id}
                                                            onChange={() => setData('creator_id', null)}
                                                            className="mr-3"
                                                        />
                                                        <span className="text-sm font-medium text-gray-700">
                                                            Sem agente associado (criar em meu nome)
                                                        </span>
                                                    </label>
                                                </div>
                                                {filteredUsers.length > 0 ? (
                                                    filteredUsers.map((user) => (
                                                        <div key={user.id} className="mb-2">
                                                            <label className="flex items-center cursor-pointer hover:bg-gray-50 p-2 rounded">
                                                                <input
                                                                    type="radio"
                                                                    name="creator_id"
                                                                    value={user.id}
                                                                    checked={data.creator_id == user.id}
                                                                    onChange={() => setData('creator_id', user.id)}
                                                                    className="mr-3"
                                                                />
                                                                <div>
                                                                    <span className="text-sm font-medium text-gray-700">
                                                                        {user.name}
                                                                    </span>
                                                                    {user.email && (
                                                                        <span className="text-xs text-gray-500 ml-2">
                                                                            ({user.email})
                                                                        </span>
                                                                    )}
                                                                </div>
                                                            </label>
                                                        </div>
                                                    ))
                                                ) : searchQuery.trim() ? (
                                                    <p className="text-gray-500 text-sm text-center py-4">
                                                        Nenhum utilizador encontrado com "{searchQuery}".
                                                    </p>
                                                ) : null}
                                            </>
                                        ) : (
                                            <p className="text-gray-500 text-sm text-center py-4">
                                                Não há agentes disponíveis no sistema.
                                            </p>
                                        )}
                                    </div>
                                    <InputError message={errors.creator_id} />
                                </div>
                            </div>
                        )}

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

