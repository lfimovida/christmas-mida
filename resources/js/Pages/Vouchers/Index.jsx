import React from "react";
import { Head, Link, router } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SearchableUserSelect from "@/Components/SearchableUserSelect";

export default function VouchersIndex({ auth, vouchers, users }) {
    const formatDate = (dateString) => {
        if (!dateString) return "N/A";
        try {
            return new Date(dateString).toLocaleDateString("pt-PT", {
                day: "2-digit",
                month: "2-digit",
                year: "numeric",
                hour: "2-digit",
                minute: "2-digit",
            });
        } catch {
            return dateString;
        }
    };

    const formatFileSize = (bytes) => {
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
    };

    const handleDelete = (id, name) => {
        if (confirm(`Tem certeza que deseja eliminar o voucher "${name}"?`)) {
            router.delete(route("vouchers.destroy", id));
        }
    };

    const [filterUserId, setFilterUserId] = React.useState("");

    const handleFilterChange = (userId) => {
        setFilterUserId(userId);
        router.get(route("vouchers.manage"), { user_id: userId || null }, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const userOptions = [
        { id: "", name: "Todos os utilizadores" },
        ...users.map((user) => ({ id: user.id, name: user.name })),
    ];

    return (
        <>
            <Head title="Gerir Vouchers" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                        Gerir Vouchers
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                        <div className="mb-6 flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
                            <span className="uppercase font-black text-5xl text-primary">Vouchers</span>
                            <div className="flex gap-4 items-center">
                                <div className="w-64">
                                    <SearchableUserSelect
                                        title="Filtrar por utilizador"
                                        options={userOptions}
                                        value={filterUserId}
                                        onChange={handleFilterChange}
                                        placeholder="Todos os utilizadores"
                                        optional
                                    />
                                </div>
                                <Link href={route("vouchers.create")}>
                                    <PrimaryButton>Criar Novo Voucher</PrimaryButton>
                                </Link>
                            </div>
                        </div>

                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <div className="p-6">
                                {vouchers && vouchers.length > 0 ? (
                                    <div className="space-y-4">
                                        {vouchers.map((item) => (
                                            <div
                                                key={item.id}
                                                className="border-2 border-gray-200 rounded-lg p-4 hover:border-primary transition-colors"
                                            >
                                                <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                                                    <div className="flex-1">
                                                        <div className="flex items-center gap-3 mb-2">
                                                            <h3 className="font-bold text-lg text-primary">
                                                                {item.name}
                                                            </h3>
                                                        </div>
                                                        <div className="flex flex-wrap gap-4 text-xs text-gray-500">
                                                            {item.user && (
                                                                <span>Atribuído a: {item.user}</span>
                                                            )}
                                                            {item.creator && (
                                                                <span>Criado por: {item.creator}</span>
                                                            )}
                                                            <span>Tamanho: {formatFileSize(item.size)}</span>
                                                            <span>Criado em: {formatDate(item.created_at)}</span>
                                                        </div>
                                                    </div>
                                                    <div className="flex flex-col sm:flex-row gap-2">
                                                        <Link
                                                            href={route("vouchers.edit", item.id)}
                                                            className="bg-accent hover:bg-accent-hover text-accent-foreground px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                                        >
                                                            Editar
                                                        </Link>
                                                        <button
                                                            onClick={() => handleDelete(item.id, item.name)}
                                                            className="bg-red-500 hover:bg-red-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                                        >
                                                            Eliminar
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                ) : (
                                    <div className="text-center py-12">
                                        <p className="text-gray-500 text-lg">
                                            Ainda não há vouchers criados.
                                        </p>
                                        <Link href={route("vouchers.create")} className="mt-4 inline-block">
                                            <PrimaryButton>Criar Primeiro Voucher</PrimaryButton>
                                        </Link>
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}

