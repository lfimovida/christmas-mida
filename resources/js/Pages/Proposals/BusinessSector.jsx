import InputError from "@/Components/InputError";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, useForm } from "@inertiajs/react";
import { IoMdArrowDropdown } from "react-icons/io";
import PrimaryButton from "@/Components/PrimaryButton";

export default function BusinessSector({ auth, sectors }) {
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
        post(route("proposals.business-sector-post"));
    };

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
                <section className="flex justify-center">
                    <div className="w-full flex justify-between items-center">
                        <span className="uppercase font-black text-5xl text-lf-blue">
                            Emitir Proposta
                        </span>
                        <div className="inline-flex items-center bg-white rounded-lg px-4">
                            <span className="uppercase  text-black text-base">
                                Contactar suporte
                            </span>
                            <IoMdArrowDropdown color="#00A4DF"></IoMdArrowDropdown>
                        </div>
                    </div>
                </section>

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
                                            className="rounded-sm border-none  bg-lf-light-gray size-6 opacity-60"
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
