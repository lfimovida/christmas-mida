import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, usePage, router } from "@inertiajs/react";
import { useState, useMemo } from "react";
import { IoChevronDown, IoChevronUp, IoPeople, IoPersonOutline, IoAdd, IoRemove, IoRefresh, IoMove } from "react-icons/io5";
import Modal from "@/Components/Modal";
import { handleToast } from "@/Components/toast";
import { pressable, PRESSABLE_FOCUS } from "@/lib/pressable";
import { Button } from "@/Components/ui/button";
import BulkChangeDialog from "@/Components/Staff/BulkChangeDialog";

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
    "3D Designer": "Designer 3D",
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
    Consultant: { bar: "bg-neutral-400", tint: "bg-white", ring: "ring-neutral-100" },
    Trainee: { bar: "bg-orange-400", tint: "bg-orange-50", ring: "ring-orange-200" },
};
const DEFAULT_STYLE = { bar: "bg-neutral-200", tint: "bg-white", ring: "ring-neutral-100" };

// LF-1394 — os supervisores que se podem escolher para mover a seleção: todos
// os do organograma menos os selecionados e quem está abaixo deles (seria um
// ciclo). O servidor volta a verificar tudo.
export function bulkTargets(names, subtree, selectedIds) {
    const blocked = new Set();
    selectedIds.forEach((id) => {
        blocked.add(id);
        (subtree[id] ?? []).forEach((x) => blocked.add(x));
    });
    return Object.entries(names)
        .map(([id, name]) => ({ id: Number(id), name }))
        .filter((t) => !blocked.has(t.id))
        .sort((a, b) => a.name.localeCompare(b.name, "pt"));
}

// A caixa de seleção de um nó (modo de seleção múltipla). Não abre/fecha o ramo.
export function SelectBox({ id, name, selection }) {
    if (!selection) return null;
    return (
        <input
            type="checkbox"
            className="mr-1"
            checked={selection.isSelected(id)}
            onChange={() => selection.toggle(id, name)}
            onClick={(e) => e.stopPropagation()}
            onKeyDown={(e) => e.stopPropagation()}
            aria-label={`Selecionar ${name}`}
        />
    );
}

// Count every descendant under a node (for the collapsed badge).
const countDescendants = (node) =>
    (node.children || []).reduce((sum, c) => sum + 1 + countDescendants(c), 0);

function NodeBox({ node, expanded, onToggle, authUserId, dnd }) {
    const hasChildren = node.children && node.children.length > 0;
    const style = ROLE_STYLE[node.role] || DEFAULT_STYLE;
    const roleLabel = ROLE_LABELS[node.role] || node.role;
    const isMe = node.id === authUserId;

    const canEdit = dnd?.canEdit;
    const beingDragged = dnd?.dragId === node.id;
    const validTarget = canEdit && dnd?.dragId != null && dnd.isValidTarget(node.id);

    let ringClass = "";
    if (validTarget) ringClass = "ring-2 ring-green-500";
    else if (isMe) ringClass = `ring-2 ${style.ring}`;

    const dragProps = canEdit
        ? {
              draggable: true,
              onDragStart: (e) => {
                  e.stopPropagation();
                  e.dataTransfer.effectAllowed = "move";
                  e.dataTransfer.setData("text/plain", String(node.id));
                  dnd.onDragStart(node.id);
              },
              onDragEnd: () => dnd.onDragEnd(),
              onDragOver: (e) => {
                  if (dnd.dragId != null && dnd.isValidTarget(node.id)) e.preventDefault();
              },
              onDrop: (e) => {
                  e.preventDefault();
                  e.stopPropagation();
                  dnd.onDrop(node.id);
              },
          }
        : {};

    return (
        <div
            {...dragProps}
            {...(hasChildren
                ? { ...pressable(() => onToggle()), "aria-expanded": !!expanded }
                : {})}
            className={`relative w-52 rounded-2xl border border-neutral-100 ${style.tint} shadow-sm overflow-hidden transition-all hover:shadow-lg ${PRESSABLE_FOCUS} ${
                canEdit ? "cursor-grab active:cursor-grabbing" : hasChildren ? "cursor-pointer" : ""
            } ${beingDragged ? "opacity-40" : ""} ${ringClass}`}
        >
            {/* Top accent bar coloured by role */}
            <div className={`h-1.5 w-full ${style.bar}`} />

            <div className="flex items-center gap-3 p-3">
                {node.photo ? (
                    <img
                        src={`/storage/${node.photo}`}
                        alt={node.name}
                        draggable={false}
                        className="w-10 h-10 rounded-full object-cover border-2 border-white shadow-sm flex-shrink-0"
                    />
                ) : (
                    <div className="w-10 h-10 rounded-full bg-white flex items-center justify-center text-lg font-bold text-neutral-600 border border-neutral-100 flex-shrink-0">
                        {node.name?.charAt(0) || "?"}
                    </div>
                )}

                <div className="flex-1 min-w-0">
                    <p className="font-semibold text-sm leading-tight text-neutral-900 break-words">
                        <SelectBox id={node.id} name={node.name} selection={dnd?.selection} />
                        {node.name}
                        {isMe && <span className="text-neutral-600 font-normal"> (eu)</span>}
                    </p>
                    <div className="flex items-center gap-1 flex-wrap">
                        <span className="text-xs text-neutral-600">{roleLabel}</span>
                        {node.agent_code && (
                            <span className="text-xs text-neutral-600">({node.agent_code})</span>
                        )}
                    </div>
                </div>
            </div>

            {/* LF-1394 — selecionar a equipa direta de uma vez (mover uma equipa inteira). */}
            {hasChildren && dnd?.selection && (
                <div className="px-3 pb-1">
                    <button
                        type="button"
                        className="text-xs font-semibold text-accent-ink hover:underline"
                        onClick={(e) => {
                            e.stopPropagation();
                            dnd.selection.selectMany(node.children.map((c) => [c.id, c.name]));
                        }}
                        onKeyDown={(e) => e.stopPropagation()}
                    >
                        Selecionar a equipa direta ({node.children.length})
                    </button>
                </div>
            )}

            {/* Subordinate badge + expand/collapse indicator */}
            {hasChildren && (
                <div className="flex items-center justify-end gap-1 px-3 pb-2 -mt-1 text-xs text-neutral-600">
                    <IoPeople className="text-neutral-600" />
                    <span className="font-medium">{countDescendants(node)}</span>
                    {expanded ? <IoChevronUp size={13} /> : <IoChevronDown size={13} />}
                </div>
            )}
        </div>
    );
}

function OrgNode({ node, depth = 0, authUserId, dnd }) {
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
                dnd={dnd}
            />

            {showChildren && (
                <>
                    {/* Vertical drop line from this node down to the children bar */}
                    <div className="w-px h-6 bg-neutral-200" />

                    {/* Children row. Each child cell draws its own connector segment:
                        a vertical line up (before) + a horizontal bar (after), with the
                        first/last cell trimming the outer half so the bar spans only
                        between the outermost siblings. */}
                    <div className="flex items-start">
                        {node.children.map((child) => (
                            <div
                                key={child.id}
                                className="relative flex flex-col items-center px-3 pt-6
                                    before:content-[''] before:absolute before:top-0 before:left-1/2 before:-translate-x-1/2 before:w-px before:h-6 before:bg-neutral-200
                                    after:content-[''] after:absolute after:top-0 after:left-0 after:right-0 after:h-px after:bg-neutral-200
                                    first:after:left-1/2 last:after:right-1/2 only:after:hidden"
                            >
                                <OrgNode node={child} depth={depth + 1} authUserId={authUserId} dnd={dnd} />
                            </div>
                        ))}
                    </div>
                </>
            )}
        </div>
    );
}

// LF-1505 — quem não tem supervisor também se arrasta para cima de um nó da
// árvore, pelo MESMO mecanismo e pelo mesmo endpoint (organograma.update-supervisor)
// que os nós; quem decide é o servidor (EDIT_ROLES / âmbito). Sem `dnd` (papel
// sem edição) é só texto, como antes.
export function UnlinkedUser({ user, dnd }) {
    const canEdit = dnd?.canEdit;
    const beingDragged = dnd?.dragId === user.id;
    const dragProps = canEdit
        ? {
              draggable: true,
              onDragStart: (e) => {
                  e.dataTransfer.effectAllowed = "move";
                  e.dataTransfer.setData("text/plain", String(user.id));
                  dnd.onDragStart(user.id);
              },
              onDragEnd: () => dnd.onDragEnd(),
          }
        : {};

    return (
        <div
            {...dragProps}
            className={`text-xs text-neutral-600 py-1 ${
                canEdit ? "cursor-grab active:cursor-grabbing rounded-lg px-2 hover:bg-neutral-50" : ""
            } ${beingDragged ? "opacity-40" : ""}`}
        >
            <SelectBox id={user.id} name={user.name} selection={dnd?.selection} />
            <span className="font-medium text-neutral-800">{user.name}</span>
            <span className="ml-1">· {ROLE_LABELS[user.role] || user.role}</span>
        </div>
    );
}

const ZOOM_MIN = 0.4;
const ZOOM_MAX = 1.4;
const ZOOM_STEP = 0.1;

// Build, for every node, the set of ids in its own subtree (incl. itself), plus
// a id -> name lookup. Used to block cycle-creating drops and label the dialog.
function buildSubtreeIndex(tree) {
    const subtree = {}; // id -> Set(ids in subtree incl self)
    const names = {};
    const walk = (node) => {
        names[node.id] = node.name;
        const set = new Set([node.id]);
        (node.children || []).forEach((c) => {
            walk(c);
            subtree[c.id].forEach((x) => set.add(x));
        });
        subtree[node.id] = set;
        return set;
    };
    (tree || []).forEach(walk);
    return { subtree, names };
}

export default function OrganogramaIndex({ tree, unlinked = [], canEdit = false, scope = "rede_inteira" }) {
    const { auth } = usePage().props;
    const authUserId = auth?.user?.id;
    const [showUnlinked, setShowUnlinked] = useState(false);
    const [zoom, setZoom] = useState(1);

    // Drag & drop state
    const [dragId, setDragId] = useState(null);
    const [pending, setPending] = useState(null); // { dragId, targetId }
    const [saving, setSaving] = useState(false);

    // LF-1394 — seleção múltipla: várias pessoas para o mesmo supervisor.
    const [selecting, setSelecting] = useState(false);
    const [selected, setSelected] = useState(() => new Map());
    const [bulkOpen, setBulkOpen] = useState(false);
    const [bulkTarget, setBulkTarget] = useState("");
    const selection = selecting
        ? {
              isSelected: (id) => selected.has(id),
              toggle: (id, name) =>
                  setSelected((prev) => {
                      const next = new Map(prev);
                      if (next.has(id)) next.delete(id);
                      else next.set(id, name);
                      return next;
                  }),
              selectMany: (pairs) =>
                  setSelected((prev) => {
                      const next = new Map(prev);
                      pairs.forEach(([id, name]) => next.set(id, name));
                      return next;
                  }),
          }
        : null;
    const stopSelecting = () => {
        setSelecting(false);
        setSelected(new Map());
        setBulkTarget("");
    };

    const { subtree, names } = useMemo(() => {
        const index = buildSubtreeIndex(tree);
        // Quem não tem supervisor não está na árvore: o diálogo precisa do nome.
        // Não tem subárvore (senão seria raiz), por isso não há ciclo a evitar.
        unlinked.forEach((u) => {
            if (!(u.id in index.names)) index.names[u.id] = u.name;
        });
        return index;
    }, [tree, unlinked]);

    const countNodes = (nodes) =>
        nodes.reduce((sum, n) => sum + 1 + countNodes(n.children || []), 0);
    const linkedCount = countNodes(tree || []);

    const clampZoom = (z) => Math.min(ZOOM_MAX, Math.max(ZOOM_MIN, Math.round(z * 10) / 10));

    // A drop is valid when the target is neither the dragged node itself nor any
    // of its descendants (which would create a cycle).
    const isValidTarget = (targetId) =>
        dragId != null && targetId !== dragId && !(subtree[dragId]?.has(targetId));

    const dnd = canEdit
        ? {
              canEdit,
              selection,
              dragId,
              isValidTarget,
              onDragStart: (id) => setDragId(id),
              onDragEnd: () => setDragId(null),
              onDrop: (targetId) => {
                  if (isValidTarget(targetId)) setPending({ dragId, targetId });
                  setDragId(null);
              },
          }
        : null;

    const confirmDrop = () => {
        if (!pending) return;
        setSaving(true);
        router.patch(
            route("organograma.update-supervisor", { user: pending.dragId }),
            { supervisor_id: pending.targetId },
            {
                preserveScroll: true,
                onSuccess: () => handleToast({ message: "Supervisor atualizado com sucesso!", type: "success" }),
                onError: (errors) =>
                    handleToast({ message: Object.values(errors)[0] || "Erro ao atualizar supervisor", type: "error" }),
                onFinish: () => {
                    setSaving(false);
                    setPending(null);
                },
            }
        );
    };

    return (
        <AuthenticatedLayout user={auth?.user}>
            <Head title="Organograma" />
            <div className="max-w-[1700px] mx-auto py-8 px-4">
                <div className="mb-6 flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold text-neutral-900">Organograma</h1>
                        <p className="text-sm text-neutral-600 mt-1">
                            {linkedCount} membros na hierarquia
                            {unlinked.length > 0 && ` · ${unlinked.length} sem supervisor atribuído`}
                        </p>
                        {scope === "propria_estrutura" && (
                            <p className="text-xs text-neutral-600 mt-1">
                                A mostrar a sua estrutura e o seu superior direto.
                            </p>
                        )}
                        {canEdit && (
                            <p className="text-xs text-accent-ink mt-1 flex items-center gap-1">
                                <IoMove /> Arrasta uma caixa para cima de outra para mudar o supervisor.
                            </p>
                        )}
                    </div>

                    {canEdit && (
                        <Button variant={selecting ? "secondary" : "dark"} size="sm" type="button" className="self-start sm:self-auto"
                            onClick={() => (selecting ? stopSelecting() : setSelecting(true))}>
                            {selecting ? "Cancelar seleção" : "Mover várias pessoas"}
                        </Button>
                    )}

                    {/* Zoom controls */}
                    <div className="flex items-center gap-1 bg-white border border-neutral-100 rounded-lg p-1 shadow-sm self-start sm:self-auto">
                        <button
                            onClick={() => setZoom((z) => clampZoom(z - ZOOM_STEP))}
                            disabled={zoom <= ZOOM_MIN}
                            className="p-2 rounded-full hover:bg-neutral-50 disabled:opacity-40 disabled:cursor-not-allowed text-neutral-700"
                            title="Reduzir"
                        >
                            <IoRemove size={16} />
                        </button>
                        <span className="text-xs font-medium text-neutral-600 w-10 text-center tabular-nums">
                            {Math.round(zoom * 100)}%
                        </span>
                        <button
                            onClick={() => setZoom((z) => clampZoom(z + ZOOM_STEP))}
                            disabled={zoom >= ZOOM_MAX}
                            className="p-2 rounded-full hover:bg-neutral-50 disabled:opacity-40 disabled:cursor-not-allowed text-neutral-700"
                            title="Ampliar"
                        >
                            <IoAdd size={16} />
                        </button>
                        <div className="w-px h-5 bg-neutral-100 mx-1" />
                        <button
                            onClick={() => setZoom(1)}
                            className="p-2 rounded-full hover:bg-neutral-50 text-neutral-700"
                            title="Repor zoom"
                        >
                            <IoRefresh size={16} />
                        </button>
                    </div>
                </div>

                {selecting && (
                    <div className="sticky top-2 z-20 mb-4 flex flex-wrap items-center gap-3 rounded-2xl border border-neutral-100 bg-white p-3 shadow-sm">
                        <span className="text-sm font-semibold text-neutral-800">
                            {selected.size === 1 ? "1 pessoa selecionada" : `${selected.size} pessoas selecionadas`}
                        </span>
                        <span className="text-xs text-neutral-600">Cada pessoa leva o seu ramo.</span>
                        <Button variant="secondary" size="sm" type="button" disabled={selected.size === 0} onClick={() => setSelected(new Map())}>
                            Limpar
                        </Button>
                        <Button variant="primary" size="sm" type="button" disabled={selected.size === 0} onClick={() => setBulkOpen(true)}>
                            Mover para…
                        </Button>
                    </div>
                )}

                {/* Diagram canvas — scrolls horizontally and vertically for large trees */}
                <div className="bg-neutral-50 rounded-2xl shadow-sm border border-neutral-100 mb-6 overflow-auto min-h-[75vh]">
                    {(tree || []).length === 0 ? (
                        <p className="text-neutral-600 text-center py-12">Sem dados de hierarquia disponíveis.</p>
                    ) : (
                        <div className="p-8 min-w-max">
                            <div
                                className="flex items-start justify-center gap-12"
                                style={{ transform: `scale(${zoom})`, transformOrigin: "top center" }}
                            >
                                {tree.map((root) => (
                                    <OrgNode key={root.id} node={root} depth={0} authUserId={authUserId} dnd={dnd} />
                                ))}
                            </div>
                        </div>
                    )}
                </div>

                {/* Unlinked users */}
                {unlinked.length > 0 && (
                    <div className="bg-white rounded-2xl shadow-sm border border-neutral-100">
                        <button
                            onClick={() => setShowUnlinked(!showUnlinked)}
                            className="w-full flex items-center justify-between p-4 text-left hover:bg-neutral-50 transition-colors rounded-full"
                        >
                            <div className="flex items-center gap-2">
                                <IoPersonOutline className="text-neutral-600" />
                                <span className="text-sm font-semibold text-neutral-700">
                                    Sem supervisor atribuído ({unlinked.length})
                                </span>
                            </div>
                            {showUnlinked ? <IoChevronUp className="text-neutral-600" /> : <IoChevronDown className="text-neutral-600" />}
                        </button>
                        {showUnlinked && (
                            <div className="border-t border-neutral-50 p-4">
                                <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-2">
                                    {unlinked.map((u) => (
                                        <UnlinkedUser key={u.id} user={u} dnd={dnd} />
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>
                )}
            </div>

            {canEdit && (
                <BulkChangeDialog
                    show={bulkOpen}
                    onClose={() => setBulkOpen(false)}
                    title="Mover para outro supervisor"
                    count={selected.size}
                    url={route("organograma.bulk-update-supervisor")}
                    method="patch"
                    payload={{ user_ids: [...selected.keys()], supervisor_id: bulkTarget ? Number(bulkTarget) : null }}
                    ready={selected.size > 0 && !!bulkTarget}
                    onDone={(message) => {
                        setBulkOpen(false);
                        stopSelecting();
                        handleToast({ message, type: "success" });
                        router.reload({ preserveScroll: true });
                    }}
                >
                    <p className="text-sm text-neutral-700">
                        {[...selected.values()].join(", ")}
                    </p>
                    <label htmlFor="bulk-target" className="text-sm text-neutral-700">Supervisor novo</label>
                    <select
                        id="bulk-target"
                        value={bulkTarget}
                        onChange={(e) => setBulkTarget(e.target.value)}
                        className="w-full rounded-full border border-neutral-300 px-4 py-2 text-sm"
                    >
                        <option value="">Escolha o supervisor</option>
                        {bulkTargets(names, subtree, [...selected.keys()]).map((t) => (
                            <option key={t.id} value={t.id}>{t.name}</option>
                        ))}
                    </select>
                    <p className="text-xs text-neutral-600">
                        Antes de gravar vê o que muda em cada pessoa. Se alguma não puder ser movida, nada é gravado.
                    </p>
                </BulkChangeDialog>
            )}

            {/* Confirm supervisor change */}
            <Modal show={!!pending} onClose={() => !saving && setPending(null)} maxWidth="md">
                {pending && (
                    <div className="p-6">
                        <h3 className="text-lg font-bold text-neutral-900 mb-2">Mudar supervisor</h3>
                        <p className="text-sm text-neutral-700 mb-6">
                            Tornar <span className="font-semibold text-neutral-900">{names[pending.dragId]}</span> subordinado(a) de{" "}
                            <span className="font-semibold text-neutral-900">{names[pending.targetId]}</span>?
                            <br />
                            <span className="text-neutral-600">O ramo inteiro acompanha esta mudança.</span>
                        </p>
                        <div className="flex justify-end gap-3">
                            <button
                                onClick={() => setPending(null)}
                                disabled={saving}
                                className="px-4 py-2 rounded-lg border border-neutral-200 text-sm font-medium text-neutral-800 hover:bg-neutral-50 disabled:opacity-50"
                            >
                                Cancelar
                            </button>
                            <Button variant="primary"
                                onClick={confirmDrop}
                                disabled={saving}
                            >
                                {saving ? "A guardar..." : "Confirmar"}
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>
        </AuthenticatedLayout>
    );
}
