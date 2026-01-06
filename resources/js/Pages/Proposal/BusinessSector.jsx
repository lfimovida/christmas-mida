import React, { useState, useMemo } from "react";
import InputError from "@/Components/InputError";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, useForm, Link } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TitleSection from "@/Components/TitleSection";
import CheckboxInput from "@/Components/CheckboxInput";
import ProposalsLayout from "@/Layouts/ProposalsLayout";
import { FaSearch } from "react-icons/fa";

export default function BusinessSector({ auth, sectors, isCoordinator, users, selectedCreatorId }) {
    const [searchQuery, setSearchQuery] = useState("");
    
    // Initialize useForm with saved data or default values
    const { data, setData, post, processing, errors } = useForm({
        business_sector: "",
        creator_id: selectedCreatorId || null,
    });

    // Filter users based on search query (only for coordinators)
    const filteredUsers = useMemo(() => {
        if (!isCoordinator || !users) {
            return [];
        }
        if (!searchQuery.trim()) {
            return users;
        }
        const query = searchQuery.toLowerCase();
        return users.filter(user => 
            user.name.toLowerCase().includes(query) || 
            (user.email && user.email.toLowerCase().includes(query))
        );
    }, [users, searchQuery, isCoordinator]);

    const handleCreatorChange = (e) => {
        if (e.target.checked) {
            const selectedId = parseInt(e.target.value);
            setData("creator_id", selectedId);
        } else {
            setData("creator_id", null);
        }
    };

    const handleSectorChange = (e) => {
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
            <div className="mb-6 flex justify-end">
                <Link href={route('proposal.drafts')}>
                    <SecondaryButton>
                        Ver Rascunhos
                    </SecondaryButton>
                </Link>
            </div>
            
            {isCoordinator && (
                <>
                    <div className="inline-flex">
                        <span className="text-primary uppercase font-bold">
                            Criar Proposta em Nome de
                        </span>
                        <span className="text-accent uppercase font-bold">*</span>
                    </div>

                    <p className="mt-2 text-sm text-gray-600">
                        Selecione em nome de quem deseja criar esta proposta.
                    </p>

                    <InputError
                        className="mt-1"
                        message={
                            errors.creator_id && "Selecione uma pessoa"
                        }
                    />

                    {/* Search Input */}
                    <div className="mt-4 mb-4">
                        <div className="flex items-center rounded-full bg-white px-4 py-2 border border-gray-300 focus-within:border-primary focus-within:ring-2 focus-within:ring-primary/20">
                            <input
                                type="text"
                                className="flex-1 bg-transparent border-none outline-none text-gray-900 placeholder-gray-500 focus:outline-none focus:ring-0"
                                placeholder="Pesquisar por nome ou email..."
                                value={searchQuery}
                                onChange={(e) => setSearchQuery(e.target.value)}
                            />
                            <FaSearch className="w-4 h-4 text-accent" />
                        </div>
                    </div>

                    <div className="mt-4 mb-6 max-h-96 overflow-y-auto border border-gray-200 rounded-lg p-4">
                        {filteredUsers.length > 0 ? (
                            filteredUsers.map((user) => (
                                <div key={user.id} className="mb-2">
                                    <CheckboxInput
                                        value={user.id.toString()}
                                        checked={data.creator_id === user.id || data.creator_id === parseInt(user.id)}
                                        onChange={handleCreatorChange}
                                        name={`${user.name}${user.email ? ` (${user.email})` : ''}`}
                                    />
                                </div>
                            ))
                        ) : (
                            <p className="text-gray-500 text-sm text-center py-4">
                                Nenhum utilizador encontrado.
                            </p>
                        )}
                    </div>
                </>
            )}

            <div className="inline-flex">
                <span className="text-primary uppercase font-bold">
                    Sector de Negócio
                </span>
                <span className="text-accent uppercase font-bold">*</span>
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
                                onChange={handleSectorChange}
                                name={item.name}
                            />
                        </div>
                    ))}
                </div>

                <div className="flex gap-2 mt-5">
                    <PrimaryButton disabled={processing}>
                        Seguinte
                    </PrimaryButton>
                </div>
            </form>
        </ProposalsLayout>
    );
}
