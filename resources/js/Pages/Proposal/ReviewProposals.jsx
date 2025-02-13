import React from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head } from "@inertiajs/react";
import SearchInput from "@/Components/SearchInput";
import EntityDisplay from "@/Components/EntityDisplay";
import { Link } from "@inertiajs/react";

export default function ReviewProposals({ auth, proposals }) {
    const items = Array.from({ length: 50 }, (_, index) => index + 1);

    const isHighlighted = (item) => item === 1 || item === 4;

    const colorStatus = (item) => {
        return isHighlighted(item) ? "bg-yellow-500" : "bg-green-500";
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Revisão de Propostas
                </h2>
            }
        >
            <Head title="Revisão de Propostas" />

            <div className="pt-12 px-40">
                <section className="flex justify-center">
                    <div className="w-full flex justify-between items-center">
                        <span className="uppercase font-black text-5xl text-lf-blue">
                            Revisão de Propostas
                        </span>
                        <SearchInput />
                    </div>
                </section>

                <section className="mt-10 p-10 bg-white rounded-3xl">
                    <div className="grid grid-cols-8 gap-6">
                        {proposals.map((item) => (
                            <Link key={item.id}
                                href={route("proposal.review-specific", { id: item.id })}
                            >
                                <EntityDisplay
                                    id={item.id}
                                    statusColor="bg-yellow-500"
                                />
                            </Link>
                        ))}
                    </div>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
