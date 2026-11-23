import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head } from "@inertiajs/react";

export default function GenericResponsibilityLayout({
    auth,
    headerTitle,
    documentTitle,
    title,
    subtitle,
    children,
    news = true
}) {
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                    {headerTitle}
                </h2>
            }
            news={news}
        >
            {/* LF-1819 — o separador do browser diz a página em que se está
                (ex.: «Prémios em atraso»), não só a área. */}
            <Head title={documentTitle || headerTitle} />
            <div className="pt-4 sm:pt-6 md:pt-8 lg:pt-12 px-4 sm:px-6 md:px-8 lg:px-12 xl:px-20 2xl:px-32">
                <div className="flex flex-col gap-y-2">
                    <h1 className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-primary">
                        {title}
                    </h1>
                    {subtitle ? (
                        <span className="text-xs">{subtitle}</span>
                    ) : null}
                </div>

                {children}
            </div>
        </AuthenticatedLayout>
    );
}
