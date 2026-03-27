import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, usePage } from "@inertiajs/react";
import { useState } from "react";
import { IoChevronDown, IoChevronUp, IoPeople, IoPersonOutline } from "react-icons/io5";

const ROLE_LABELS = {
    Consultant: "Consultor(a)",
    TeamDirector: "Diretor(a) de Equipa",
    JuniorDistrictDirector: "DDJ",
    NationalCoordinator: "Coord. Nacional",
    OperationsDirector: "Dir. Operações",
    FinancialDirector: "Dir. Financeiro",
    AdministrativeCoordinator: "Coord. Admin.",
    MarketingDirector: "Dir. Marketing",
    CEO: "CEO",
    AcademyDirector: "Dir. Academia",
    Trainer: "Formador(a)",
    Trainee: "Estagiário(a)",
    CreditManager: "Gestor Crédito",
    Coordinator: "Coordenador(a)",
    NorthCoordinator: "Coord. Norte",
    SouthCoordinator: "Coord. Sul",
    RealEstateManager: "Gestor Imob.",
    RealEstateAgent: "Agente Imob.",
    SuperAdmin: "Super Admin",
};

const ROLE_COLORS = {
    CEO: "border-l-amber-500 bg-amber-50",
    OperationsDirector: "border-l-purple-500 bg-purple-50",
    FinancialDirector: "border-l-blue-500 bg-blue-50",
    NationalCoordinator: "border-l-indigo-500 bg-indigo-50",
    Coordinator: "border-l-indigo-500 bg-indigo-50",
    JuniorDistrictDirector: "border-l-teal-500 bg-teal-50",
    TeamDirector: "border-l-green-500 bg-green-50",
    Consultant: "border-l-gray-400 bg-gray-50",
    Trainee: "border-l-orange-400 bg-orange-50",
};

function OrgNode({ node, depth = 0 }) {
    const [expanded, setExpanded] = useState(depth < 3);
    const hasChildren = node.children && node.children.length > 0;
    const roleColor = ROLE_COLORS[node.role] || "border-l-gray-300 bg-gray-50";
    const roleLabel = ROLE_LABELS[node.role] || node.role;

    return (
        <div className={depth > 0 ? "ml-8 relative" : ""}>
            {/* Vertical connector line */}
            {depth > 0 && (
                <div className="absolute left-[-16px] top-0 bottom-0 w-px bg-gray-300" />
            )}
            {/* Horizontal connector */}
            {depth > 0 && (
                <div className="absolute left-[-16px] top-[22px] w-4 h-px bg-gray-300" />
            )}

            <div
                className={`flex items-center gap-3 p-3 rounded-lg border-l-4 border border-gray-200 ${roleColor} mb-2 cursor-pointer transition-all hover:shadow-md`}
                onClick={() => hasChildren && setExpanded(!expanded)}
            >
                {node.photo ? (
                    <img
                        src={`/storage/${node.photo}`}
                        alt={node.name}
                        className="w-10 h-10 rounded-full object-cover border-2 border-white shadow-sm flex-shrink-0"
                    />
                ) : (
                    <div className="w-10 h-10 rounded-full bg-white flex items-center justify-center text-lg font-bold text-gray-500 border border-gray-200 flex-shrink-0">
                        {node.name?.charAt(0) || "?"}
                    </div>
                )}

                <div className="flex-1 min-w-0">
                    <p className="font-semibold text-sm truncate text-gray-900">{node.name}</p>
                    <div className="flex items-center gap-2">
                        <span className="text-xs text-gray-500">{roleLabel}</span>
                        {node.agent_code && (
                            <span className="text-xs text-gray-400">({node.agent_code})</span>
                        )}
                    </div>
                </div>

                {hasChildren && (
                    <div className="flex items-center gap-1 text-xs text-gray-500 flex-shrink-0">
                        <IoPeople className="text-gray-400" />
                        <span className="font-medium">{node.children.length}</span>
                        {expanded ? <IoChevronUp size={14} /> : <IoChevronDown size={14} />}
                    </div>
                )}
            </div>

            {hasChildren && expanded && (
                <div className="relative">
                    {node.children.map((child, i) => (
                        <OrgNode key={child.id} node={child} depth={depth + 1} />
                    ))}
                </div>
            )}
        </div>
    );
}

export default function OrganogramaIndex({ tree, unlinked = [] }) {
    const { auth } = usePage().props;
    const [showUnlinked, setShowUnlinked] = useState(false);

    const countNodes = (nodes) =>
        nodes.reduce((sum, n) => sum + 1 + countNodes(n.children || []), 0);
    const linkedCount = countNodes(tree || []);

    return (
        <AuthenticatedLayout user={auth?.user}>
            <Head title="Organograma" />
            <div className="max-w-5xl mx-auto py-8 px-4">
                <div className="mb-6">
                    <h1 className="text-2xl font-bold text-gray-900">Organograma</h1>
                    <p className="text-sm text-gray-500 mt-1">
                        {linkedCount} membros na hierarquia
                        {unlinked.length > 0 && ` · ${unlinked.length} sem supervisor atribuído`}
                    </p>
                </div>

                {/* Hierarchy tree */}
                <div className="bg-white rounded-xl shadow-sm border border-gray-200 p-6 mb-6">
                    {(tree || []).length === 0 ? (
                        <p className="text-gray-400 text-center py-8">Sem dados de hierarquia disponíveis.</p>
                    ) : (
                        tree.map((root) => (
                            <OrgNode key={root.id} node={root} depth={0} />
                        ))
                    )}
                </div>

                {/* Unlinked users */}
                {unlinked.length > 0 && (
                    <div className="bg-white rounded-xl shadow-sm border border-gray-200">
                        <button
                            onClick={() => setShowUnlinked(!showUnlinked)}
                            className="w-full flex items-center justify-between p-4 text-left hover:bg-gray-50 transition-colors rounded-xl"
                        >
                            <div className="flex items-center gap-2">
                                <IoPersonOutline className="text-gray-400" />
                                <span className="text-sm font-semibold text-gray-600">
                                    Sem supervisor atribuído ({unlinked.length})
                                </span>
                            </div>
                            {showUnlinked ? <IoChevronUp className="text-gray-400" /> : <IoChevronDown className="text-gray-400" />}
                        </button>
                        {showUnlinked && (
                            <div className="border-t border-gray-100 p-4">
                                <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-2">
                                    {unlinked.map((u) => (
                                        <div key={u.id} className="text-xs text-gray-500 py-1">
                                            <span className="font-medium text-gray-700">{u.name}</span>
                                            <span className="ml-1">· {ROLE_LABELS[u.role] || u.role}</span>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
