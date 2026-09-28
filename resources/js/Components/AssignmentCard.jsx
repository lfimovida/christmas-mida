import { useState, useEffect, useRef } from "react";
import { router, usePage } from "@inertiajs/react";
import { FaSpinner } from "react-icons/fa";
import { BiChevronDown } from "react-icons/bi";
import { matchesPersonQuery } from "@/lib/personSearch";
import { handleToast } from "@/Components/toast";

/**
 * AssignmentCard Component - for reassigning process/proposal to another user
 *
 * @param {number} itemId - The ID of the item (process or proposal) to reassign
 * @param {number} currentAssignedId - The current assigned responsible person's ID
 * @param {Array} assignableUsers - List of users that can be assigned to [{id, name, email}]
 * @param {Function} onAssignmentChange - Callback when assignment changes
 * @param {string} routeName - The route name to call for updating assignment
 * @param {string} title - Title displayed in the card header (e.g., "Reatribuir Processo")
 * @param {string} itemType - Type of item for messages (e.g., "processo", "proposta")
 */
export default function AssignmentCard({
    itemId,
    currentAssignedId,
    assignableUsers = [],
    onAssignmentChange,
    routeName,
    title = "Reatribuir",
    itemType = "item"
}) {
    const [selectedUserId, setSelectedUserId] = useState(currentAssignedId ? String(currentAssignedId) : "");
    const [isSaving, setIsSaving] = useState(false);
    const [isOpen, setIsOpen] = useState(false);
    const [searchTerm, setSearchTerm] = useState("");
    const dropdownRef = useRef(null);
    const { auth } = usePage().props;
    const authUserId = auth?.user?.id;

    useEffect(() => {
        setSelectedUserId(currentAssignedId ? String(currentAssignedId) : "");
    }, [currentAssignedId]);

    // Close the dropdown when clicking outside of it
    useEffect(() => {
        const handleClickOutside = (event) => {
            if (dropdownRef.current && !dropdownRef.current.contains(event.target)) {
                setIsOpen(false);
                setSearchTerm("");
            }
        };
        document.addEventListener("mousedown", handleClickOutside);
        return () => document.removeEventListener("mousedown", handleClickOutside);
    }, []);

    // Every whitespace-separated token must appear in the name or the email, in
    // any order — "Tiago Teixeira" has to find "Tiago João Ribeiro Teixeira",
    // which a contiguous substring match never did.
    const filteredUsers = assignableUsers.filter((user) => matchesPersonQuery(user, searchTerm));

    const selectedUser = assignableUsers.find((u) => String(u.id) === String(selectedUserId));

    // Role included on purpose: two people can share a name (there are two
    // "Liliana Maio Meireles" and two "Mara de Sousa Fernandes"), and picking
    // the wrong one hands over the process and, later, the production commission.
    const labelFor = (user) =>
        `${user.name}${user.id === authUserId ? ' (eu)' : ''}${user.role ? ` — ${user.role}` : ''} (${user.email})`;

    const handleSelect = (userId) => {
        setSelectedUserId(String(userId));
        setIsOpen(false);
        setSearchTerm("");
    };

    const handleAssign = () => {
        if (!itemId || !selectedUserId || String(selectedUserId) === String(currentAssignedId)) return;

        setIsSaving(true);

        router.patch(route(routeName, { id: itemId }), {
            assigned_id: selectedUserId
        }, {
            preserveScroll: true,
            onSuccess: () => {
                handleToast({
                    message: `${itemType.charAt(0).toUpperCase() + itemType.slice(1)} reatribuído(a) com sucesso!`,
                    type: 'success'
                });
                if (onAssignmentChange) {
                    onAssignmentChange(selectedUserId);
                }
            },
            onError: (errors) => {
                console.error(`Error reassigning ${itemType}:`, Object.keys(errors ?? {}).join(', '));
                handleToast({ message: `Erro ao reatribuir ${itemType}`, type: 'error' });
            },
            onFinish: () => {
                setIsSaving(false);
            }
        });
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            <h3 className="text-primary font-extrabold text-base sm:text-lg mb-4 uppercase">
                {title}
            </h3>
            <div className="space-y-4">
                <div>
                    <label className="block text-sm font-bold text-neutral-800 mb-2">
                        {currentAssignedId ? 'Novo Responsável' : 'Responsável'}
                    </label>
                    <div className="relative" ref={dropdownRef}>
                        <button
                            type="button"
                            onClick={() => setIsOpen((open) => !open)}
                            className="w-full px-4 py-2 border border-neutral-200 rounded-lg text-sm bg-white text-left flex items-center justify-between gap-2 focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent"
                        >
                            <span className={selectedUser ? "text-neutral-800 truncate" : "text-neutral-600"}>
                                {selectedUser ? labelFor(selectedUser) : 'Selecione um utilizador...'}
                            </span>
                            <BiChevronDown
                                className={`text-accent-ink flex-shrink-0 transition-transform ${isOpen ? "rotate-180" : ""}`}
                                size="20"
                            />
                        </button>

                        {isOpen && (
                            <div className="absolute z-50 w-full mt-1 bg-white border border-neutral-200 rounded-lg shadow-lg overflow-hidden">
                                <div className="p-2 border-b border-neutral-100">
                                    <input
                                        type="text"
                                        placeholder="Pesquisar por nome ou email..."
                                        value={searchTerm}
                                        onChange={(e) => setSearchTerm(e.target.value)}
                                        className="w-full px-3 py-2 border border-neutral-200 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-accent"
                                        autoFocus
                                    />
                                </div>
                                <div className="max-h-60 overflow-y-auto">
                                    {filteredUsers.length > 0 ? (
                                        filteredUsers.map((user) => (
                                            <button
                                                key={user.id}
                                                type="button"
                                                onClick={() => handleSelect(user.id)}
                                                className={`w-full text-left px-4 py-2 text-sm hover:bg-primary-light transition-colors ${
                                                    String(selectedUserId) === String(user.id) ? "bg-primary-light font-semibold" : ""
                                                }`}
                                            >
                                                {labelFor(user)}
                                            </button>
                                        ))
                                    ) : (
                                        <div className="px-4 py-3 text-neutral-600 text-sm">
                                            Nenhum utilizador encontrado
                                        </div>
                                    )}
                                </div>
                            </div>
                        )}
                    </div>
                </div>
                <button
                    onClick={handleAssign}
                    disabled={!selectedUserId || String(selectedUserId) === String(currentAssignedId) || isSaving}
                    className="w-full sm:w-auto bg-accent text-black px-6 py-2 rounded-lg text-sm font-medium hover:bg-accent/90 transition-colors disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-2"
                >
                    {isSaving ? (
                        <>
                            <FaSpinner className="animate-spin" />
                            {currentAssignedId ? 'A reatribuir...' : 'A atribuir...'}
                        </>
                    ) : (
                        currentAssignedId ? 'Reatribuir' : 'Atribuir'
                    )}
                </button>
            </div>
        </div>
    );
}
