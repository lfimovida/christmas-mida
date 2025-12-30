import React, { useState, useMemo } from "react";
import InputError from "@/Components/InputError";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, useForm, router } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import ProposalsLayout from "@/Layouts/ProposalsLayout";
import CheckboxInput from "@/Components/CheckboxInput";
import TextInput from "@/Components/TextInput";
import { FaSearch } from "react-icons/fa";

export default function SelectCreator({ auth, users, currentUser }) {
    const [searchQuery, setSearchQuery] = useState("");
    const { data, setData, post, processing, errors } = useForm({
        creator_id: currentUser?.id ? parseInt(currentUser.id) : null,
    });

    // Filter users based on search query
    const filteredUsers = useMemo(() => {
        if (!searchQuery.trim()) {
            return users;
        }
        const query = searchQuery.toLowerCase();
        return users.filter(user => 
            user.name.toLowerCase().includes(query) || 
            (user.email && user.email.toLowerCase().includes(query))
        );
    }, [users, searchQuery]);

    const handleChange = (e) => {
        if (e.target.checked) {
            const selectedId = parseInt(e.target.value);
            setData("creator_id", selectedId);
        } else {
            setData("creator_id", null);
        }
    };

    const submit = (e) => {
        e.preventDefault();
        if (!data.creator_id || data.creator_id === null) {
            console.log('No creator selected, data:', data);
            return;
        }
        console.log('Submitting with creator_id:', data.creator_id, typeof data.creator_id);
        // useForm automatically sends data as-is
        post(route("proposal.select-creator-post"), {
            onSuccess: () => {
                // Manually redirect after successful POST
                router.visit(route('proposal.business-sector'), {
                    method: 'get',
                    preserveScroll: false,
                    preserveState: false,
                });
            },
            onError: (errors) => {
                console.error('Error:', errors);
            },
        });
    };

    return (
        <ProposalsLayout auth={auth}>
            <div className="inline-flex">
                <span className="text-primary uppercase font-bold">
                    Criar Proposta em Nome de
                </span>
                <span className="text-accent uppercase font-bold">*</span>
            </div>

            <p className="mt-2 text-sm text-gray-600">
                Selecione em nome de quem deseja criar esta proposta.
            </p>

            <form onSubmit={submit}>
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

                <div className="mt-4 max-h-96 overflow-y-auto border border-gray-200 rounded-lg p-4">
                    {filteredUsers.length > 0 ? (
                        filteredUsers.map((user) => (
                            <div key={user.id} className="mb-2">
                                <CheckboxInput
                                    value={user.id.toString()}
                                    checked={data.creator_id === user.id || data.creator_id === parseInt(user.id)}
                                    onChange={handleChange}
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

                <PrimaryButton disabled={processing} className="mt-5">
                    Seguinte
                </PrimaryButton>
            </form>
        </ProposalsLayout>
    );
}

