import { Head, Link } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { FaArrowLeft } from "react-icons/fa";
import DOMPurify from "dompurify";

export default function NewsShow({ auth, news }) {
    return (
        <>
            <Head title={news.title} />
            <AuthenticatedLayout
                user={auth.user}
                news={true}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Notícia
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-4xl mx-auto sm:px-6 lg:px-8">
                        <Link
                            href={route("homepage")}
                            className="inline-flex items-center text-primary hover:text-accent-ink mb-6"
                        >
                            <FaArrowLeft className="mr-2" />
                            Voltar
                        </Link>

                        <article className="bg-white rounded-lg shadow-sm p-6 md:p-10">
                            {news.image_url && (
                                <div className="mb-6">
                                    <img
                                        src={news.image_url}
                                        alt={news.title}
                                        className="w-full h-auto rounded-lg"
                                    />
                                </div>
                            )}

                            <div className="mb-4">
                                {news.category && (
                                    <span className="inline-block bg-primary text-white px-3 py-1 rounded-full text-sm font-semibold mb-2">
                                        {news.category}
                                    </span>
                                )}
                            </div>

                            <h1 className="text-3xl md:text-4xl font-black text-primary mb-4">
                                {news.title}
                            </h1>

                            {news.excerpt && (
                                <p className="text-lg text-neutral-700 mb-6 italic">
                                    {news.excerpt}
                                </p>
                            )}

                            <div className="flex flex-wrap items-center gap-4 text-sm text-neutral-600 mb-6 pb-6 border-b">
                                {news.author && (
                                    <span>Por: <strong>{news.author}</strong></span>
                                )}
                                {news.published_at && (
                                    <span>Publicado em: {news.published_at}</span>
                                )}
                            </div>

                            <div
                                className="prose prose-lg max-w-none"
                                dangerouslySetInnerHTML={{ __html: DOMPurify.sanitize(news.content) }}
                            />
                        </article>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}

