import { Head, Link, router } from "@inertiajs/react";
import { useMemo, useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { BookOpen, Search, Settings } from "lucide-react";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

export default function ManualIndex({ auth, articles = [], canSeeAll = false, seeAll = false, canManage = false }) {
    const [searchTerm, setSearchTerm] = useState("");

    const filteredArticles = useMemo(() => {
        const term = searchTerm.trim().toLowerCase();
        if (!term) return articles;
        return articles.filter((article) => {
            const title = article.title?.toLowerCase() || "";
            const summary = article.summary?.toLowerCase() || "";
            return title.includes(term) || summary.includes(term);
        });
    }, [articles, searchTerm]);

    // Group filtered articles by category, preserving backend order.
    const grouped = useMemo(() => {
        const groups = [];
        const indexByCategory = {};
        filteredArticles.forEach((article) => {
            const category = article.category || "Geral";
            if (indexByCategory[category] === undefined) {
                indexByCategory[category] = groups.length;
                groups.push({ category, articles: [] });
            }
            groups[indexByCategory[category]].articles.push(article);
        });
        return groups;
    }, [filteredArticles]);

    const toggleSeeAll = () => {
        router.get(
            route("manual.index", seeAll ? {} : { all: 1 }),
            {},
            { preserveScroll: true, preserveState: false }
        );
    };

    return (
        <>
            <Head title="Manual" />
            <AuthenticatedLayout user={auth.user} news={false}>
                <div className="py-12">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                        <div className="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                            <div className="flex items-center gap-3">
                                <BookOpen className="w-8 h-8 text-primary" />
                                <h1 className="text-3xl font-bold text-primary">Manual</h1>
                            </div>
                            <div className="flex items-center gap-3">
                                {canSeeAll && (
                                    <button
                                        onClick={toggleSeeAll}
                                        className="px-4 py-2 rounded-full font-semibold text-sm border-2 border-primary text-primary hover:bg-primary hover:text-white transition-colors"
                                    >
                                        {seeAll ? "Só os meus" : "Ver tudo"}
                                    </button>
                                )}
                                {canManage && (
                                    <Link
                                        href={route("admin.manual.index")}
                                        className="inline-flex items-center gap-2 bg-accent hover:bg-accent-dark text-accent-foreground px-4 py-2 rounded-full font-bold transition-colors text-sm"
                                    >
                                        <Settings className="w-4 h-4" />
                                        Gerir manual
                                    </Link>
                                )}
                            </div>
                        </div>

                        {/* Search */}
                        <div className="mb-8 relative max-w-2xl">
                            <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-5 h-5 text-neutral-600" />
                            <input
                                type="text"
                                value={searchTerm}
                                onChange={(e) => setSearchTerm(e.target.value)}
                                placeholder="Pesquisar no manual..."
                                className={cn(fieldClass({ size: "lg" }), "w-full pl-11 pr-4")}
                            />
                        </div>

                        {grouped.length > 0 ? (
                            <div className="space-y-10">
                                {grouped.map((group) => (
                                    <section key={group.category}>
                                        <h2 className="text-xl font-bold text-primary mb-4 pb-2 border-b border-neutral-100">
                                            {group.category}
                                        </h2>
                                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                                            {group.articles.map((article) => (
                                                <Link
                                                    key={article.id}
                                                    href={route("manual.show", article.slug)}
                                                    className="block bg-white rounded-lg shadow-sm border-2 border-neutral-100 hover:border-primary transition-colors p-5"
                                                >
                                                    <h3 className="font-bold text-lg text-primary hover:text-accent-ink transition-colors">
                                                        {article.title}
                                                    </h3>
                                                    {article.summary && (
                                                        <p className="text-sm text-neutral-700 mt-1 line-clamp-3">
                                                            {article.summary}
                                                        </p>
                                                    )}
                                                    <div className="flex flex-wrap gap-1.5 mt-3">
                                                        {article.is_general ? (
                                                            <span className="px-2 py-0.5 rounded-full text-xs font-semibold bg-green-100 text-green-800">
                                                                Todos
                                                            </span>
                                                        ) : (
                                                            article.roles.map((roleName) => (
                                                                <span
                                                                    key={roleName}
                                                                    className="px-2 py-0.5 rounded-full text-xs font-semibold bg-blue-100 text-blue-800"
                                                                >
                                                                    {roleName}
                                                                </span>
                                                            ))
                                                        )}
                                                    </div>
                                                </Link>
                                            ))}
                                        </div>
                                    </section>
                                ))}
                            </div>
                        ) : (
                            <div className="text-center py-16">
                                <BookOpen className="w-12 h-12 text-neutral-600 mx-auto mb-4" />
                                <p className="text-neutral-600 text-lg">
                                    {searchTerm
                                        ? "Nenhum artigo corresponde à sua pesquisa."
                                        : "Ainda não existem artigos disponíveis para si."}
                                </p>
                                {searchTerm && (
                                    <button
                                        onClick={() => setSearchTerm("")}
                                        className="mt-4 text-primary hover:underline"
                                    >
                                        Limpar pesquisa
                                    </button>
                                )}
                            </div>
                        )}
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
