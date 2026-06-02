import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, usePage } from "@inertiajs/react";
import { useState } from "react";
import { IoChevronDown, IoChevronUp, IoPeople, IoPersonOutline, IoAdd, IoRemove, IoRefresh } from "react-icons/io5";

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

// Each role maps to an accent bar colour (solid) and a soft card tint.
const ROLE_STYLE = {
    CEO: { bar: "bg-amber-500", tint: "bg-amber-50", ring: "ring-amber-200" },
    OperationsDirector: { bar: "bg-purple-500", tint: "bg-purple-50", ring: "ring-purple-200" },
    FinancialDirector: { bar: "bg-blue-500", tint: "bg-blue-50", ring: "ring-blue-200" },
    AdministrativeCoordinator: { bar: "bg-sky-500", tint: "bg-sky-50", ring: "ring-sky-200" },
    MarketingDirector: { bar: "bg-pink-500", tint: "bg-pink-50", ring: "ring-pink-200" },
    NationalCoordinator: { bar: "bg-indigo-500", tint: "bg-indigo-50", ring: "ring-indigo-200" },
    Coordinator: { bar: "bg-indigo-500", tint: "bg-indigo-50", ring: "ring-indigo-200" },
    JuniorDistrictDirector: { bar: "bg-teal-500", tint: "bg-teal-50", ring: "ring-teal-200" },
    TeamDirector: { bar: "bg-green-500", tint: "bg-green-50", ring: "ring-green-200" },
    CreditManager: { bar: "bg-cyan-600", tint: "bg-cyan-50", ring: "ring-cyan-200" },
    AcademyDirector: { bar: "bg-fuchsia-500", tint: "bg-fuchsia-50", ring: "ring-fuchsia-200" },
    Consultant: { bar: "bg-gray-400", tint: "bg-white", ring: "ring-gray-200" },
    Trainee: { bar: "bg-orange-400", tint: "bg-orange-50", ring: "ring-orange-200" },
};
const DEFAULT_STYLE = { bar: "bg-gray-300", tint: "bg-white", ring: "ring-gray-200" };

// Count every descendant under a node (for the collapsed badge).
const countDescendants = (node) =>
    (node.children || []).reduce((sum, c) => sum + 1 + countDescendants(c), 0);

function NodeBox({ node, expanded, onToggle, authUserId }) {
    const hasChildren = node.children && node.children.length > 0;
    const style = ROLE_STYLE[node.role] || DEFAULT_STYLE;
    const roleLabel = ROLE_LABELS[node.role] || node.role;
    const isMe = node.id === authUserId;

    return (
        <div
            onClick={() => hasChildren && onToggle()}
            className={`relative w-52 rounded-xl border border-gray-200 ${style.tint} shadow-sm overflow-hidden transition-all hover:shadow-md ${
                hasChildren ? "cursor-pointer" : ""
            } ${isMe ? `ring-2 ${style.ring}` : ""}`}
        >
            {/* Top accent bar coloured by role */}
            <div className={`h-1.5 w-full ${style.bar}`} />

            <div className="flex items-center gap-3 p-3">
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
                    <p className="font-semibold text-sm leading-tight text-gray-900 break-words">
                        {node.name}
                        {isMe && <span className="text-gray-400 font-normal"> (eu)</span>}
                    </p>
                    <div className="flex items-center gap-1 flex-wrap">
                        <span className="text-xs text-gray-500">{roleLabel}</span>
                        {node.agent_code && (
                            <span className="text-xs text-gray-400">({node.agent_code})</span>
                        )}
                    </div>
                </div>
            </div>

            {/* Subordinate badge + expand/collapse indicator */}
            {hasChildren && (
                <div className="flex items-center justify-end gap-1 px-3 pb-2 -mt-1 text-xs text-gray-500">
                    <IoPeople className="text-gray-400" />
                    <span className="font-medium">{countDescendants(node)}</span>
                    {expanded ? <IoChevronUp size={13} /> : <IoChevronDown size={13} />}
                </div>
            )}
        </div>
    );
}

function OrgNode({ node, depth = 0, authUserId }) {
    const [expanded, setExpanded] = useState(depth < 2);
    const hasChildren = node.children && node.children.length > 0;
    const showChildren = hasChildren && expanded;

    return (
        <div className="flex flex-col items-center">
            <NodeBox
                node={node}
                expanded={expanded}
                onToggle={() => setExpanded((e) => !e)}
                authUserId={authUserId}
            />

            {showChildren && (
                <>
                    {/* Vertical drop line from this node down to the children bar */}
                    <div className="w-px h-6 bg-gray-300" />

                    {/* Children row. Each child cell draws its own connector segment:
                        a vertical line up (before) + a horizontal bar (after), with the
                        first/last cell trimming the outer half so the bar spans only
                        between the outermost siblings. */}
                    <div className="flex items-start">
                        {node.children.map((child) => (
                            <div
                                key={child.id}
                                className="relative flex flex-col items-center px-3 pt-6
                                    before:content-[''] before:absolute before:top-0 before:left-1/2 before:-translate-x-1/2 before:w-px before:h-6 before:bg-gray-300
                                    after:content-[''] after:absolute after:top-0 after:left-0 after:right-0 after:h-px after:bg-gray-300
                                    first:after:left-1/2 last:after:right-1/2 only:after:hidden"
                            >
                                <OrgNode node={child} depth={depth + 1} authUserId={authUserId} />
                            </div>
                        ))}
                    </div>
                </>
            )}
        </div>
    );
}

const ZOOM_MIN = 0.4;
const ZOOM_MAX = 1.4;
const ZOOM_STEP = 0.1;

export default function OrganogramaIndex({ tree, unlinked = [] }) {
    const { auth } = usePage().props;
    const authUserId = auth?.user?.id;
    const [showUnlinked, setShowUnlinked] = useState(false);
    const [zoom, setZoom] = useState(1);

    const countNodes = (nodes) =>
        nodes.reduce((sum, n) => sum + 1 + countNodes(n.children || []), 0);
    const linkedCount = countNodes(tree || []);

    const clampZoom = (z) => Math.min(ZOOM_MAX, Math.max(ZOOM_MIN, Math.round(z * 10) / 10));

    return (
        <AuthenticatedLayout user={auth?.user}>
            <Head title="Organograma" />
            <div className="max-w-[1700px] mx-auto py-8 px-4">
                <div className="mb-6 flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold text-gray-900">Organograma</h1>
                        <p className="text-sm text-gray-500 mt-1">
                            {linkedCount} membros na hierarquia
                            {unlinked.length > 0 && ` · ${unlinked.length} sem supervisor atribuído`}
                        </p>
                    </div>

                    {/* Zoom controls */}
                    <div className="flex items-center gap-1 bg-white border border-gray-200 rounded-lg p-1 shadow-sm self-start sm:self-auto">
                        <button
                            onClick={() => setZoom((z) => clampZoom(z - ZOOM_STEP))}
                            disabled={zoom <= ZOOM_MIN}
                            className="p-2 rounded-md hover:bg-gray-100 disabled:opacity-40 disabled:cursor-not-allowed text-gray-600"
                            title="Reduzir"
                        >
                            <IoRemove size={16} />
                        </button>
                        <span className="text-xs font-medium text-gray-500 w-10 text-center tabular-nums">
                            {Math.round(zoom * 100)}%
                        </span>
                        <button
                            onClick={() => setZoom((z) => clampZoom(z + ZOOM_STEP))}
                            disabled={zoom >= ZOOM_MAX}
                            className="p-2 rounded-md hover:bg-gray-100 disabled:opacity-40 disabled:cursor-not-allowed text-gray-600"
                            title="Ampliar"
                        >
                            <IoAdd size={16} />
                        </button>
                        <div className="w-px h-5 bg-gray-200 mx-1" />
                        <button
                            onClick={() => setZoom(1)}
                            className="p-2 rounded-md hover:bg-gray-100 text-gray-600"
                            title="Repor zoom"
                        >
                            <IoRefresh size={16} />
                        </button>
                    </div>
                </div>

                {/* Diagram canvas — scrolls horizontally and vertically for large trees */}
                <div className="bg-gray-50 rounded-xl shadow-sm border border-gray-200 mb-6 overflow-auto min-h-[75vh]">
                    {(tree || []).length === 0 ? (
                        <p className="text-gray-400 text-center py-12">Sem dados de hierarquia disponíveis.</p>
                    ) : (
                        <div className="p-8 min-w-max">
                            <div
                                className="flex items-start justify-center gap-12"
                                style={{ transform: `scale(${zoom})`, transformOrigin: "top center" }}
                            >
                                {tree.map((root) => (
                                    <OrgNode key={root.id} node={root} depth={0} authUserId={authUserId} />
                                ))}
                            </div>
                        </div>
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
