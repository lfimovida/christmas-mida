import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link } from "@inertiajs/react";

export default function PdeadsEligible({ auth, consultants }) {
    const items = consultants.data ?? [];

    return (
        <>
            <Head title="Consultores Elegíveis para PDEADS" />
            <AuthenticatedLayout
                user={auth.user}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Consultores Elegíveis para PDEADS
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-6xl mx-auto sm:px-6 lg:px-8">
                        <div className="mb-6">
                            <h1 className="text-3xl font-bold text-primary mb-1">
                                Consultores Elegíveis para PDEADS
                            </h1>
                            <p className="text-neutral-600 text-sm">
                                Consultores que atingiram 5 ou mais apólices ativas e estão elegíveis para o curso PDEADS.
                            </p>
                        </div>

                        <div className="bg-white rounded-lg shadow-sm overflow-hidden">
                            {items.length > 0 ? (
                                <>
                                    <div className="overflow-x-auto">
                                    <table className="min-w-full divide-y divide-neutral-100">
                                        <thead className="bg-neutral-50">
                                            <tr>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                                    Nome
                                                </th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                                    Email
                                                </th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                                    Data de Elegibilidade
                                                </th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                                    Apólices Ativas
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-neutral-100">
                                            {items.map((consultant) => (
                                                <tr key={consultant.id} className="hover:bg-neutral-50">
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm font-medium text-neutral-900">
                                                        {consultant.name}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-neutral-600">
                                                        {consultant.email}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-neutral-600">
                                                        {consultant.pdeads_eligible_at}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm">
                                                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">
                                                            {consultant.active_policies_count} apólices
                                                        </span>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                    </div>

                                    {consultants.links && consultants.links.length > 3 && (
                                        <div className="px-6 py-4 border-t border-neutral-50 flex justify-center flex-wrap gap-1">
                                            {consultants.links.map((link, index) => (
                                                <Link
                                                    key={index}
                                                    href={link.url || "#"}
                                                    className={`px-3 py-1.5 rounded-full text-sm ${
                                                        link.active
                                                            ? "bg-primary text-white"
                                                            : "bg-neutral-50 text-neutral-800 hover:bg-neutral-100"
                                                    } ${!link.url && "opacity-50 cursor-not-allowed pointer-events-none"}`}
                                                    dangerouslySetInnerHTML={{ __html: link.label }}
                                                />
                                            ))}
                                        </div>
                                    )}
                                </>
                            ) : (
                                <div className="p-16 text-center">
                                    <h3 className="text-lg font-medium text-neutral-900 mb-1">
                                        Sem consultores elegíveis
                                    </h3>
                                    <p className="text-neutral-600">
                                        Nenhum consultor atingiu ainda 5 apólices ativas.
                                    </p>
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
