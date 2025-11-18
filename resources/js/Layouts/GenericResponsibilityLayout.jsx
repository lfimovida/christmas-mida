import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head } from "@inertiajs/react";

export default function GenericResponsibilityLayout({
    auth,
    headerTitle,
    title,
    subtitle,
    children,
    news = true
}) {
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    {headerTitle}
                </h2>
            }
            news={news}
        >
            <Head title={headerTitle} />
            <div className="pt-4 sm:pt-6 md:pt-8 lg:pt-12 px-4 sm:px-6 md:px-8 lg:px-12 xl:px-20 2xl:px-32">
                <div className="flex flex-col gap-y-2">
                    <span className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-neutral-800">
                        {title}
                    </span>
                    {subtitle ? (
                        <span className="text-xs">{subtitle}</span>
                    ) : null}
                </div>

                {children}
            </div>
        </AuthenticatedLayout>
    );
}
