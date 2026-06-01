import { useState, useEffect } from "react";
import { router, usePage } from "@inertiajs/react";
import { FaSpinner } from "react-icons/fa";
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
    const { auth } = usePage().props;
    const authUserId = auth?.user?.id;

    useEffect(() => {
        setSelectedUserId(currentAssignedId ? String(currentAssignedId) : "");
    }, [currentAssignedId]);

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
                console.error(`Error reassigning ${itemType}:`, errors);
                handleToast({ message: `Erro ao reatribuir ${itemType}`, type: 'error' });
            },
            onFinish: () => {
                setIsSaving(false);
            }
        });
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            <h3 className="text-primary font-extrabold text-base sm:text-lg mb-4 uppercase">
                {title}
            </h3>
            <div className="space-y-4">
                <div>
                    <label className="block text-sm font-bold text-gray-700 mb-2">
                        {currentAssignedId ? 'Novo Responsável' : 'Responsável'}
                    </label>
                    <select
                        value={selectedUserId}
                        onChange={(e) => setSelectedUserId(e.target.value)}
                        className="w-full px-4 py-2 border border-gray-300 rounded-lg text-sm text-gray-700 bg-white focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent"
                    >
                        <option value="">Selecione um utilizador...</option>
                        {assignableUsers.map((user) => (
                            <option key={user.id} value={user.id}>
                                {user.name}{user.id === authUserId ? ' (eu)' : ''} ({user.email})
                            </option>
                        ))}
                    </select>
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
