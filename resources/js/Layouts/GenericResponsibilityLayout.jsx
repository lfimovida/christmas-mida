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
            <div className="pt-6 px-6 2xl:pt-12 2xl:px-32">
                <div className="flex flex-col gap-y-2">
                    <span className="uppercase font-black text-5xl text-lf-blue">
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
