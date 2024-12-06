import React, { createContext, useContext, useEffect } from "react";
import InputError from "@/Components/InputError";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import TitleSection from "@/Components/TitleSection";
import { StorageHandler } from "@/Utils/StorageHandler";

export default function BusinessSector ({ auth, sectors }){
    // Load saved form data from localStorage
    const savedData = StorageHandler.getData();

    // Initialize useForm with saved data or default values
    const { data, setData, post, processing, errors } = useForm({
        business_sector: savedData.business_sector || "",
    });

    useEffect(() => {
        StorageHandler.updateData(data);
    }, [data]);


    const handleChange = (e) => {
        const newData =
            e.target.value != data.business_sector ? e.target.value : "";
        setData("business_sector", newData);
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.business-sector-post"));
    }

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Propostas
                </h2>
            }
        >
            <Head title="Propostas" />

            <div className="pt-12 px-40">
                <TitleSection title="Emitir Proposta"></TitleSection>

                <section className="mt-10 p-10 flex-col bg-white rounded-3xl">
                    <div className="inline-flex">
                        <span className="text-lf-blue uppercase font-bold">
                            Sector de Negócio
                        </span>
                        <span className="text-lf-orange uppercase font-bold">
                            *
                        </span>
                    </div>

                    <form onSubmit={submit}>
                        <InputError
                            className="mt-1"
                            message={
                                errors.business_sector &&
                                "Escolha um sector de negócio"
                            }
                        />

                        <div className="mt-2">
                            {sectors.map((item, i) => (
                                <div key={i}>
                                    <div className="inline-flex items-center gap-2">
                                        <input
                                            className="rounded-sm border-none  bg-lf-light-gray size-6"
                                            type="checkbox"
                                            checked={
                                                data.business_sector ==
                                                item.name
                                            }
                                            value={item.name}
                                            onChange={handleChange}
                                        />
                                        <span className="text-normal text-black">
                                            {item.name}
                                        </span>
                                    </div>
                                </div>
                            ))}
                        </div>

                        <PrimaryButton disabled={processing} className="mt-5">
                            Seguinte
                        </PrimaryButton>
                    </form>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
