import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, usePage } from "@inertiajs/react";
import { useState } from "react";
import { IoChevronDown, IoChevronUp, IoPeople } from "react-icons/io5";

const ROLE_LABELS = {
    Consultant: "Consultor(a)",
    TeamDirector: "Diretor(a) de Equipa",
    JuniorDistrictDirector: "Diretor(a) de Distrito Júnior",
    NationalCoordinator: "Coordenador(a) Nacional",
    OperationsDirector: "Diretor(a) de Operações",
    FinancialDirector: "Diretor(a) Financeiro",
    AdministrativeCoordinator: "Coordenador(a) Administrativo",
    MarketingDirector: "Diretor(a) de Marketing",
    CEO: "CEO",
    AcademyDirector: "Diretor(a) de Academia",
    Trainer: "Formador(a)",
    Trainee: "Estagiário(a)",
    CreditManager: "Gestor(a) de Crédito",
    Coordinator: "Coordenador(a)",
    NorthCoordinator: "Coordenador(a) Norte",
    SouthCoordinator: "Coordenador(a) Sul",
    RealEstateManager: "Gestor(a) Imobiliário",
    RealEstateAgent: "Agente Imobiliário",
    SuperAdmin: "Super Admin",
};

const ROLE_COLORS = {
    CEO: "bg-amber-100 text-amber-800 border-amber-300",
    OperationsDirector: "bg-purple-100 text-purple-800 border-purple-300",
    FinancialDirector: "bg-blue-100 text-blue-800 border-blue-300",
    NationalCoordinator: "bg-indigo-100 text-indigo-800 border-indigo-300",
    Coordinator: "bg-indigo-100 text-indigo-800 border-indigo-300",
    JuniorDistrictDirector: "bg-teal-100 text-teal-800 border-teal-300",
    TeamDirector: "bg-green-100 text-green-800 border-green-300",
    Consultant: "bg-gray-100 text-gray-700 border-gray-300",
    Trainee: "bg-orange-100 text-orange-700 border-orange-300",
};

function OrgNode({ node, depth = 0 }) {
    const [expanded, setExpanded] = useState(depth < 2);
    const hasChildren = node.children && node.children.length > 0;
    const roleColor = ROLE_COLORS[node.role] || "bg-gray-50 text-gray-600 border-gray-200";
    const roleLabel = ROLE_LABELS[node.role] || node.role;

    return (
        <div className={depth > 0 ? "ml-6 border-l-2 border-gray-200 pl-4" : ""}>
            <div className={`flex items-center gap-3 p-3 rounded-lg border ${roleColor} mb-2 transition-all hover:shadow-sm`}>
                {node.photo ? (
                    <img
                        src={`/storage/${node.photo}`}
                        alt={node.name}
                        className="w-10 h-10 rounded-full object-cover border-2 border-white shadow-sm"
                    />
                ) : (
                    <div className="w-10 h-10 rounded-full bg-white/50 flex items-center justify-center text-lg font-bold">
                        {node.name?.charAt(0) || "?"}
                    </div>
                )}

                <div className="flex-1 min-w-0">
                    <p className="font-semibold text-sm truncate">{node.name}</p>
                    <p className="text-xs opacity-75">{roleLabel}</p>
                    {node.agent_code && (
                        <p className="text-xs opacity-50">Cód: {node.agent_code}</p>
                    )}
                </div>

                {hasChildren && (
                    <button
                        onClick={() => setExpanded(!expanded)}
                        className="flex items-center gap-1 text-xs opacity-60 hover:opacity-100 transition-opacity"
                    >
                        <IoPeople />
                        <span>{node.children.length}</span>
                        {expanded ? <IoChevronUp size={12} /> : <IoChevronDown size={12} />}
                    </button>
                )}
            </div>

            {hasChildren && expanded && (
                <div className="mt-1">
                    {node.children.map((child) => (
                        <OrgNode key={child.id} node={child} depth={depth + 1} />
                    ))}
                </div>
            )}
        </div>
    );
}

export default function OrganogramaIndex({ tree }) {
    const { auth } = usePage().props;
    const [searchTerm, setSearchTerm] = useState("");

    // Count total users
    const countNodes = (nodes) =>
        nodes.reduce((sum, n) => sum + 1 + countNodes(n.children || []), 0);
    const totalUsers = countNodes(tree || []);

    return (
        <AuthenticatedLayout user={auth?.user}>
            <Head title="Organograma" />
            <div className="max-w-5xl mx-auto py-8 px-4">
                <div className="flex items-center justify-between mb-6">
                    <div>
                        <h1 className="text-2xl font-bold text-gray-900">Organograma</h1>
                        <p className="text-sm text-gray-500 mt-1">
                            {totalUsers} {totalUsers === 1 ? "membro" : "membros"} ativos
                        </p>
                    </div>
                    <input
                        type="text"
                        placeholder="Pesquisar..."
                        value={searchTerm}
                        onChange={(e) => setSearchTerm(e.target.value)}
                        className="border border-gray-300 rounded-lg px-3 py-2 text-sm w-64 focus:ring-2 focus:ring-amber-300 focus:border-amber-300"
                    />
                </div>

                <div className="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
                    {(tree || []).length === 0 ? (
                        <p className="text-gray-400 text-center py-8">Sem dados de hierarquia disponíveis.</p>
                    ) : (
                        tree.map((root) => (
                            <OrgNode key={root.id} node={root} depth={0} />
                        ))
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
