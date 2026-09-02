import { useEffect, useState } from "react";
import { router } from "@inertiajs/react";
import { UserPlus, X } from "lucide-react";
import SearchableUserSelect from "@/Components/SearchableUserSelect";

// LF-1131 — atribuir uma lead a alguém (decisão do Francisco, 29/08: a Super
// Gestor(a) de Crédito vê as leads e distribui-as).
//
// Partilhado pela listagem e pelo detalhe para que a ação seja a mesma nos dois
// sítios: os mesmos candidatos, a mesma opção de "deixar por atribuir" e o mesmo
// aviso de que atribuir dá acesso aos dados da pessoa.

export default function AssignLeadDialog({ lead, users = [], isOpen, onClose }) {
    const [selectedId, setSelectedId] = useState("");
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);

    useEffect(() => {
        setSelectedId(lead?.assigned_user_id ? String(lead.assigned_user_id) : "");
        setError(null);
    }, [lead?.id, lead?.assigned_user_id, isOpen]);

    if (!isOpen || !lead) return null;

    // Fecha em onSuccess, e NÃO em onFinish: o onFinish também corre quando a
    // validação recusa, e nesse caso o modal fechava-se a deitar fora a
    // mensagem do servidor — a pessoa via a ação simplesmente não acontecer.
    // O 422 vem do Rule::in (atribuir a alguém fora do conjunto de candidatos,
    // por exemplo depois de um papel mudar com a dropdown já aberta).
    const submit = (userId) => {
        setSaving(true);
        setError(null);
        router.patch(
            route("admin.credit-leads.assign", lead.id),
            { assigned_user_id: userId },
            {
                preserveScroll: true,
                onSuccess: () => onClose(),
                onError: (errors) =>
                    setError(
                        errors?.assigned_user_id ||
                            "Não foi possível atribuir a lead. Tente novamente.",
                    ),
                onFinish: () => setSaving(false),
            },
        );
    };

    const unchanged =
        String(lead.assigned_user_id ?? "") === String(selectedId ?? "");

    return (
        <div className="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4">
            <div className="bg-white rounded-xl shadow-xl w-full max-w-md p-6">
                <div className="flex items-start justify-between gap-4 mb-4">
                    <h3 className="text-lg font-bold text-primary flex items-center gap-2">
                        <UserPlus className="w-5 h-5" />
                        Atribuir lead
                    </h3>
                    <button
                        type="button"
                        onClick={onClose}
                        className="text-gray-400 hover:text-gray-600"
                        aria-label="Fechar"
                    >
                        <X className="w-5 h-5" />
                    </button>
                </div>

                <p className="text-sm text-gray-600 mb-4">
                    Escolher quem fica com o follow-up de{" "}
                    <strong>{lead.name}</strong>. Quem receber a lead passa a ver
                    esta lead — e só esta — na plataforma.
                </p>

                {users.length === 0 ? (
                    <p className="text-sm text-gray-500">
                        Não há utilizadores disponíveis para atribuição.
                    </p>
                ) : (
                    <SearchableUserSelect
                        options={users}
                        value={selectedId}
                        onChange={(id) => setSelectedId(String(id))}
                        title="Atribuir a"
                        placeholder="Pesquisar utilizador..."
                        optional
                    />
                )}

                {error ? (
                    <p className="mt-4 text-sm font-semibold text-red-600" role="alert">
                        {error}
                    </p>
                ) : null}

                <div className="mt-6 flex flex-wrap items-center justify-between gap-2">
                    {lead.assigned_user_id ? (
                        <button
                            type="button"
                            disabled={saving}
                            onClick={() => submit(null)}
                            className="px-4 py-2 rounded-lg bg-gray-100 text-gray-700 font-semibold hover:bg-gray-200 disabled:opacity-50"
                        >
                            Deixar por atribuir
                        </button>
                    ) : (
                        <span />
                    )}
                    <div className="flex gap-2 ml-auto">
                        <button
                            type="button"
                            onClick={onClose}
                            className="px-4 py-2 rounded-lg bg-gray-100 text-gray-700 font-semibold hover:bg-gray-200"
                        >
                            Cancelar
                        </button>
                        <button
                            type="button"
                            disabled={saving || !selectedId || unchanged}
                            onClick={() => submit(Number(selectedId))}
                            className="px-4 py-2 rounded-lg bg-primary text-white font-semibold hover:opacity-90 disabled:opacity-50"
                        >
                            {saving ? "A guardar..." : "Atribuir"}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    );
}
