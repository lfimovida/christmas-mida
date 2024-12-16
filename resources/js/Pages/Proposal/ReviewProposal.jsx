import React, { useEffect } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, useForm } from "@inertiajs/react";
import TitleSection from "@/Components/TitleSection";
import SearchInput from "@/Components/SearchInput";
import { IoMdFolder } from "react-icons/io";

export default function ReviewProposal({ auth, sectors }) {

    const { data, setData, post, get, processing, errors } = useForm();

    const items = Array.from({ length: 32 }, (_, index) => index + 1);

    const handleClick = (item) => {
        get(route("proposal.details", { id: item }));
    };

    const isHighlighted = (item) => item === 1 || item === 4;

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Review Proposal
                </h2>
            }
        >
            <Head title="Revisar Proposta" />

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
                        {items.map((item) => (
                            <div
                                key={item}
                                className="relative cursor-pointer flex flex-col items-center justify-center p-4 rounded-lg"
                                onClick={() => handleClick(1234 + '' + item)}
                            >
                                {/* Ícone */}
                                <IoMdFolder className="text-blue-500" size={70} />

                                {/* Texto abaixo do ícone */}
                                <span className="text-gray-800 text-xs font-semibold">
                                    Nº 1234{item}
                                </span>

                                {/* Indicador colorido */}
                                <span
                                    className={`absolute top-5 left-16 w-3 h-3 rounded-full ${isHighlighted(item) ? "bg-yellow-500" : "bg-green-500"
                                        }`}
                                ></span>
                            </div>
                        ))}
                    </div>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
