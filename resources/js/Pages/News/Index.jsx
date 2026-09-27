import { Head, Link, router } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";

export default function NewsIndex({ auth, news }) {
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

    const handleDelete = (id, title) => {
        if (confirm(`Tem certeza que deseja eliminar a notícia "${title}"?`)) {
            router.delete(route("news.destroy", id));
        }
    };

    const handleTogglePublish = (id) => {
        router.patch(route("news.toggle-publish", id), {}, {
            preserveScroll: true,
        });
    };

    return (
        <>
            <Head title="Gerir Notícias" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                        Gerir Notícias
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                        <div className="mb-6 flex justify-between items-center">
                            <h1 className="text-3xl font-bold text-primary">Notícias</h1>
                            <Link href={route("news.create")}>
                                <PrimaryButton>Criar Nova Notícia</PrimaryButton>
                            </Link>
                        </div>

                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <div className="p-6">
                                {news && news.length > 0 ? (
                                    <div className="space-y-4">
                                        {news.map((item) => (
                                            <div
                                                key={item.id}
                                                className="border-2 border-gray-200 rounded-lg p-4 hover:border-primary transition-colors"
                                            >
                                                <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                                                    <Link
                                                        href={route("news.edit", item.id)}
                                                        className="flex-1 cursor-pointer"
                                                    >
                                                        <div className="flex items-center gap-3 mb-2">
                                                            <h3 className="font-bold text-lg text-primary hover:text-accent-ink transition-colors">
                                                                {item.title}
                                                            </h3>
                                                            <span
                                                                className={`px-2 py-1 rounded text-xs font-semibold ${
                                                                    item.published
                                                                        ? "bg-green-100 text-green-800"
                                                                        : "bg-gray-100 text-gray-800"
                                                                }`}
                                                            >
                                                                {item.published ? "Publicada" : "Rascunho"}
                                                            </span>
                                                            {item.is_public && (
                                                                <span className="px-2 py-1 rounded text-xs font-semibold bg-blue-100 text-blue-800">
                                                                    Pública
                                                                </span>
                                                            )}
                                                        </div>
                                                        {item.excerpt && (
                                                            <p className="text-sm text-gray-600 mb-2">
                                                                {item.excerpt}
                                                            </p>
                                                        )}
                                                        <div className="flex flex-wrap gap-4 text-xs text-gray-500">
                                                            {item.category && (
                                                                <span>Categoria: {item.category}</span>
                                                            )}
                                                            {item.author && (
                                                                <span>Autor: {item.author}</span>
                                                            )}
                                                            <span>Criada em: {formatDate(item.created_at)}</span>
                                                            {item.published_at && (
                                                                <span>Publicada em: {formatDate(item.published_at)}</span>
                                                            )}
                                                        </div>
                                                    </Link>
                                                    <div className="flex flex-col sm:flex-row gap-2" onClick={(e) => e.stopPropagation()}>
                                                        <Link
                                                            href={route("news.edit", item.id)}
                                                            className="bg-lf-blue hover:bg-lf-orange text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                                        >
                                                            Editar
                                                        </Link>
                                                        <button
                                                            onClick={() => handleTogglePublish(item.id)}
                                                            className={`px-4 py-2 rounded-full font-bold transition-colors text-center text-sm ${
                                                                item.published
                                                                    ? "bg-yellow-500 hover:bg-yellow-600 text-white"
                                                                    : "bg-green-500 hover:bg-green-600 text-white"
                                                            }`}
                                                        >
                                                            {item.published ? "Despublicar" : "Publicar"}
                                                        </button>
                                                        <button
                                                            onClick={() => handleDelete(item.id, item.title)}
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
                                            Ainda não há notícias criadas.
                                        </p>
                                        <Link href={route("news.create")} className="mt-4 inline-block">
                                            <PrimaryButton>Criar Primeira Notícia</PrimaryButton>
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

