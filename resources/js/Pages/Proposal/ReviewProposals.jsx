import React from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head } from "@inertiajs/react";
import SearchInput from "@/Components/SearchInput";
import EntityDisplay from "@/Components/EntityDisplay";
import { Link } from "@inertiajs/react";

export default function ReviewProposals({ auth, proposals, businessSector }) {
    const title = `Revisão de<br>${
        businessSector.slug === "insurances" ? "Propostas" : "Financiamentos"
    }`;

    const getTargetRoute = (sector) => {
        // Convert to number for comparison (handles both string "1" and number 1)
        const sectorNum = Number(sector);
        // Default to insurance if sector is not set or invalid
        if (!sector || sectorNum === 1) {
            return "proposal.review-insurance-specific";
        }
        return "proposal.review-funding-specific";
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
            <Head
                title={`Revisão de ${
                    businessSector.slug === "insurances"
                        ? "Propostas"
                        : "Financiamentos"
                }`}
            />

            <div className="pt-12 px-40">
                <section className="flex justify-center">
                    <div className="w-full flex justify-between items-center">
                        <span
                            dangerouslySetInnerHTML={{ __html: title }}
                            className="uppercase font-black text-5xl text-neutral-800"
                        ></span>
                        <SearchInput />
                    </div>
                </section>

                <section className="mt-10 p-10 bg-white rounded-3xl">
                    {proposals.length == 0 && (
                        <span>Não existem processos pedentes de revisão.</span>
                    )}
                    <div className="grid grid-cols-8 gap-6">
                        {proposals.map((item) => (
                            <Link
                                key={item.id}
                                href={route(
                                    getTargetRoute(item.business_sector_id),
                                    {
                                        id: item.id,
                                    }
                                )}
                            >
                                <EntityDisplay
                                    id={item.id}
                                    statusColor="bg-yellow-500"
                                    defaultColor={Number(item.business_sector_id) === 1 ?"#00A4DF" : "#FE690A"}
                                />
                            </Link>
                        ))}
                    </div>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
