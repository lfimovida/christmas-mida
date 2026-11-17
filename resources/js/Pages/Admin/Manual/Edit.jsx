import { Head, Link } from "@inertiajs/react";
import { ArrowLeft } from "lucide-react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import ManualForm from "@/Components/Manual/ManualForm";

export default function ManualEdit({ auth, article, categories, roles }) {
    return (
        <>
            <Head title="Editar Artigo do Manual" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Editar Artigo do Manual
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                        <div className="mb-6">
                            <Link
                                href={route("admin.manual.index")}
                                className="text-primary hover:text-accent-ink font-medium flex items-center gap-2"
                            >
                                <ArrowLeft className="w-5 h-5" />
                                Voltar
                            </Link>
                        </div>

                        <ManualForm article={article} categories={categories} roles={roles} />
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
