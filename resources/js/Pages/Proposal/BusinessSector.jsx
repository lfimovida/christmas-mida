import React, { createContext, useContext, useEffect } from "react";
import InputError from "@/Components/InputError";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import TitleSection from "@/Components/TitleSection";
import CheckboxInput from "@/Components/CheckboxInput";
import ProposalsLayout from "@/Layouts/ProposalsLayout";

export default function BusinessSector({ auth, sectors }) {
    // Initialize useForm with saved data or default values
    const { data, setData, post, processing, errors } = useForm({
        business_sector: "",
    });

    const handleChange = (e) => {
        const newData =
            e.target.value != data.business_sector ? e.target.value : "";
        setData("business_sector", newData);
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.business-sector-post"));
    };

    return (
        <ProposalsLayout auth={auth}>
            <div className="inline-flex">
                <span className="text-lf-blue uppercase font-bold">
                    Sector de Negócio
                </span>
                <span className="text-lf-orange uppercase font-bold">*</span>
            </div>

            <form onSubmit={submit}>
                <InputError
                    className="mt-1"
                    message={
                        errors.business_sector && "Escolha um sector de negócio"
                    }
                />

                <div className="mt-2">
                    {sectors.map((item, i) => (
                        <div key={i}>
                            <CheckboxInput
                                value={item.id}
                                checked={data.business_sector == item.id}
                                onChange={handleChange}
                                name={item.name}
                            />
                        </div>
                    ))}
                </div>

                <PrimaryButton disabled={processing} className="mt-5">
                    Seguinte
                </PrimaryButton>
            </form>
        </ProposalsLayout>
    );
}
