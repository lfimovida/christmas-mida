import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import { BookOpen, Pencil, Trash2, Eye, EyeOff } from "lucide-react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SelectInput from "@/Components/SelectInput";
import TextInput from "@/Components/TextInput";

export default function ManualIndex({ auth, articles = [], categories = [] }) {
    const [searchTerm, setSearchTerm] = useState("");
    const [filterCategory, setFilterCategory] = useState("");
    const [filterStatus, setFilterStatus] = useState("");

    const formatDate = (dateString) => {
        if (!dateString) return "N/A";
        try {
            return new Date(dateString).toLocaleDateString("pt-PT", {
                day: "2-digit",
                month: "2-digit",
                year: "numeric",
            });
        } catch {
            return dateString;
        }
    };

    const handleDelete = (id, title) => {
        if (confirm(`Tem certeza que deseja eliminar o artigo "${title}"?`)) {
            router.delete(route("admin.manual.destroy", id), { preserveScroll: true });
        }
    };

    const handleToggleStatus = (id) => {
        router.patch(route("admin.manual.toggle-status", id), {}, { preserveScroll: true });
    };

    const filteredArticles = articles.filter((article) => {
        if (filterCategory && article.category !== filterCategory) return false;
        if (filterStatus && article.status !== filterStatus) return false;
        if (searchTerm) {
            const term = searchTerm.toLowerCase();
            const matches =
                article.title?.toLowerCase().includes(term) ||
                article.slug?.toLowerCase().includes(term) ||
                article.category?.toLowerCase().includes(term);
            if (!matches) return false;
        }
        return true;
    });

    const categoryOptions = [
        { id: "", name: "Todas" },
        ...categories.map((category) => ({ id: category, name: category })),
    ];

    const statusOptions = [
        { id: "", name: "Todos" },
        { id: "draft", name: "Rascunho" },
        { id: "published", name: "Publicado" },
    ];

    return (
        <>
            <Head title="Gerir Manual" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                        Gerir Manual
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                        <div className="mb-6 flex justify-between items-center">
                            <h1 className="text-3xl font-bold text-primary flex items-center gap-2">
                                <BookOpen className="w-7 h-7" />
                                Manual do Utilizador
                            </h1>
                            <Link href={route("admin.manual.create")}>
                                <PrimaryButton>Novo artigo</PrimaryButton>
                            </Link>
                        </div>

                        {/* Filters */}
                        <div className="bg-white rounded-lg shadow-sm p-6 mb-6">
                            <h3 className="text-lg font-bold text-primary mb-4">Filtros</h3>
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                                <TextInput
                                    title="Pesquisar"
                                    value={searchTerm}
                                    onChange={(e) => setSearchTerm(e.target.value)}
                                    placeholder="Título, slug, categoria..."
                                />
                                <SelectInput
                                    title="Categoria"
                                    options={categoryOptions}
                                    value={filterCategory}
                                    onChange={(e) => setFilterCategory(e.target.value)}
                                />
                                <SelectInput
                                    title="Estado"
                                    options={statusOptions}
                                    value={filterStatus}
                                    onChange={(e) => setFilterStatus(e.target.value)}
                                />
                            </div>
                        </div>

                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <div className="p-6">
                                {filteredArticles.length > 0 ? (
                                    <div className="overflow-x-auto">
                                        <table className="w-full text-sm">
                                            <thead>
                                                <tr className="text-left text-gray-500 border-b border-gray-200">
                                                    <th className="py-3 pr-4 font-semibold">Título</th>
                                                    <th className="py-3 pr-4 font-semibold">Categoria</th>
                                                    <th className="py-3 pr-4 font-semibold">Estado</th>
                                                    <th className="py-3 pr-4 font-semibold">Funções</th>
                                                    <th className="py-3 pr-4 font-semibold">Ordem</th>
                                                    <th className="py-3 pr-4 font-semibold">Atualizado</th>
                                                    <th className="py-3 pr-4 font-semibold text-right">Ações</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {filteredArticles.map((article) => (
                                                    <tr
                                                        key={article.id}
                                                        className="border-b border-gray-100 hover:bg-gray-50"
                                                    >
                                                        <td className="py-3 pr-4">
                                                            <Link
                                                                href={route("admin.manual.edit", article.id)}
                                                                className="font-semibold text-primary hover:text-accent-ink"
                                                            >
                                                                {article.title}
                                                            </Link>
                                                            <div className="text-xs text-neutral-600">/{article.slug}</div>
                                                        </td>
                                                        <td className="py-3 pr-4">
                                                            <span className="px-2 py-1 rounded text-xs font-semibold bg-blue-100 text-blue-800">
                                                                {article.category}
                                                            </span>
                                                        </td>
                                                        <td className="py-3 pr-4">
                                                            <span
                                                                className={`px-2 py-1 rounded text-xs font-semibold ${
                                                                    article.status === "published"
                                                                        ? "bg-green-100 text-green-800"
                                                                        : "bg-gray-100 text-gray-700"
                                                                }`}
                                                            >
                                                                {article.status === "published" ? "Publicado" : "Rascunho"}
                                                            </span>
                                                        </td>
                                                        <td className="py-3 pr-4">
                                                            {article.is_general ? (
                                                                <span className="text-xs text-gray-600">Todos</span>
                                                            ) : article.roles && article.roles.length > 0 ? (
                                                                <div className="flex flex-wrap gap-1">
                                                                    {article.roles.map((role) => (
                                                                        <span
                                                                            key={role.id}
                                                                            className="px-2 py-0.5 rounded text-xs bg-gray-100 text-gray-700"
                                                                        >
                                                                            {role.display_name}
                                                                        </span>
                                                                    ))}
                                                                </div>
                                                            ) : (
                                                                <span className="text-xs text-neutral-600">—</span>
                                                            )}
                                                        </td>
                                                        <td className="py-3 pr-4 text-gray-600">{article.order}</td>
                                                        <td className="py-3 pr-4 text-gray-500 text-xs">
                                                            {formatDate(article.updated_at)}
                                                        </td>
                                                        <td className="py-3 pr-4">
                                                            <div className="flex items-center justify-end gap-2">
                                                                <button
                                                                    onClick={() => handleToggleStatus(article.id)}
                                                                    title={
                                                                        article.status === "published"
                                                                            ? "Despublicar"
                                                                            : "Publicar"
                                                                    }
                                                                    className={`p-2 rounded-full text-white transition-colors ${
                                                                        article.status === "published"
                                                                            ? "bg-primary hover:bg-primary/90"
                                                                            : "bg-green-500 hover:bg-green-600"
                                                                    }`}
                                                                >
                                                                    {article.status === "published" ? (
                                                                        <EyeOff className="w-4 h-4" />
                                                                    ) : (
                                                                        <Eye className="w-4 h-4" />
                                                                    )}
                                                                </button>
                                                                <Link
                                                                    href={route("admin.manual.edit", article.id)}
                                                                    title="Editar"
                                                                    className="p-2 rounded-full bg-accent hover:bg-accent-dark text-accent-foreground transition-colors"
                                                                >
                                                                    <Pencil className="w-4 h-4" />
                                                                </Link>
                                                                <button
                                                                    onClick={() => handleDelete(article.id, article.title)}
                                                                    title="Eliminar"
                                                                    className="p-2 rounded-full bg-red-500 hover:bg-red-600 text-white transition-colors"
                                                                >
                                                                    <Trash2 className="w-4 h-4" />
                                                                </button>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                ) : (
                                    <div className="text-center py-12">
                                        <p className="text-gray-500 text-lg">
                                            Não há artigos com os filtros selecionados.
                                        </p>
                                        {(searchTerm || filterCategory || filterStatus) && (
                                            <button
                                                onClick={() => {
                                                    setSearchTerm("");
                                                    setFilterCategory("");
                                                    setFilterStatus("");
                                                }}
                                                className="mt-4 text-primary hover:underline"
                                            >
                                                Limpar filtros
                                            </button>
                                        )}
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
