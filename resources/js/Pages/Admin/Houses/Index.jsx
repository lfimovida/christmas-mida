import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import Modal from "@/Components/Modal";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import SelectInput from "@/Components/SelectInput";
import { roomCountLabel } from "@/lib/propertyDisplay";
import { Button } from "@/Components/ui/button";
import { useSessionFilter } from "@/Utils/useSessionFilter";

export default function HousesIndex({ auth, houses: initialHouses, agents, canManageHouses }) {
    // LF-279 — o separador e os filtros mantêm-se até o browser fechar.
    const [activeTab, setActiveTab] = useSessionFilter("tab", "ativas"); // "ativas", "inativas", or "pendentes"
    const [showRejectModal, setShowRejectModal] = useState(false);
    const [rejectingHouseId, setRejectingHouseId] = useState(null);

    const { data: rejectData, setData: setRejectData, post: rejectPost, processing: rejecting, reset: resetReject } = useForm({
        rejection_reason: '',
    });

    // LF-100576: who manages houses (sees «Pendentes», approves and rejects)
    // comes from the server's HousePolicy, not from role lists kept here.
    const isManager = canManageHouses === true;
    const missingCertificateCount = initialHouses.filter((h) => h.energy_certificate_missing).length;

    // Check if user is RealEstateAgent
    const isRealEstateAgent = auth.user?.roles?.some(role => {
        const roleName = typeof role === 'string' ? role : role?.name;
        return roleName === 'RealEstateAgent';
    });

    const [searchTerm, setSearchTerm] = useSessionFilter("search", "");
    const [filterListingType, setFilterListingType] = useSessionFilter("listingType", "");
    const [filterCity, setFilterCity] = useSessionFilter("city", "");
    const [filterPropertyType, setFilterPropertyType] = useSessionFilter("propertyType", "");
    const formatDate = (dateString) => {
        if (!dateString) return "N/A";
        try {
            return new Date(dateString).toLocaleDateString("pt-PT", {
                day: "2-digit",
                month: "2-digit",
                year: "numeric",
            });
        } catch {
            return dateString;
        }
    };

    const handleDelete = (id, location) => {
        if (confirm(`Tem certeza que deseja eliminar a casa "${location}"?`)) {
            router.delete(route("admin.houses.destroy", id));
        }
    };

    const handleToggleActive = (id, location, isActive) => {
        const action = isActive ? 'desativar' : 'ativar';
        const message = isActive
            ? `Tem certeza que deseja desativar a casa "${location}"? A casa não será exibida no site público.`
            : `Tem certeza que deseja ativar a casa "${location}"? A casa será exibida no site público.`;

        if (confirm(message)) {
            router.patch(route("admin.houses.toggle-active", id), {}, {
                preserveScroll: true,
            });
        }
    };

    // LF-100650 — a casa está fora do site porque um processo suspendeu o
    // anúncio; a gestão fica com a decisão e o processo deixa de a poder
    // voltar a publicar.
    const handleKeepOff = (id, location) => {
        if (confirm(`Manter desligada a casa "${location}"? O processo deixa de poder voltar a publicá-la; só a gestão a poderá ativar.`)) {
            router.patch(route("admin.houses.keep-off", id), {}, {
                preserveScroll: true,
            });
        }
    };

    const getListingTypeLabel = (type) => {
        return type === 'buy' ? 'Para Comprar' : 'Para Arrendar';
    };

    const handleApprove = (id) => {
        if (confirm('Tem certeza que deseja aprovar esta casa?')) {
            router.post(route('admin.houses.approve', id), {}, {
                preserveScroll: true,
            });
        }
    };

    const handleReject = (id) => {
        setRejectingHouseId(id);
        setShowRejectModal(true);
    };

    const rejectingHouse = initialHouses.find((h) => h.id === rejectingHouseId) || null;

    const submitReject = (e) => {
        e.preventDefault();
        rejectPost(route('admin.houses.reject', rejectingHouseId), {
            onSuccess: () => {
                setShowRejectModal(false);
                setRejectingHouseId(null);
                resetReject();
            },
        });
    };

    // Filter houses based on tab and filters
    const filteredHouses = initialHouses.filter(house => {
        // RealEstateAgent can only see their own houses (safety check - backend already filters)
        if (isRealEstateAgent && house.agent_id != auth.user?.id) return false;

        // Tab filter
        if (activeTab === "ativas" && (!house.is_active || house.status !== 'approved')) return false;
        if (activeTab === "inativas" && house.is_active) return false;
        if (activeTab === "pendentes") {
            if (house.status !== 'pending' && house.status !== 'pending_changes') return false;
        }

        // Search filter
        if (searchTerm) {
            const searchLower = searchTerm.toLowerCase();
            const matchesSearch =
                house.location?.toLowerCase().includes(searchLower) ||
                house.title?.toLowerCase().includes(searchLower) ||
                house.property_type?.toLowerCase().includes(searchLower) ||
                house.city?.toLowerCase().includes(searchLower) ||
                house.agent_name?.toLowerCase().includes(searchLower);
            if (!matchesSearch) return false;
        }

        // Listing type filter
        if (filterListingType && house.listing_type !== filterListingType) return false;

        // City filter
        if (filterCity && house.city !== filterCity) return false;

        // Property type filter
        if (filterPropertyType && house.property_type !== filterPropertyType) return false;

        return true;
    });

    // Get unique values for filters
    const cities = [...new Set(initialHouses.map(h => h.city).filter(Boolean))].sort();
    const propertyTypes = [...new Set(initialHouses.map(h => h.property_type).filter(Boolean))].sort();

    const listingTypeOptions = [
        { id: "", name: "Todos" },
        { id: "buy", name: "Para Comprar" },
        { id: "rent", name: "Para Arrendar" },
    ];

    const cityOptions = [
        { id: "", name: "Todas" },
        ...cities.map(city => ({ id: city, name: city })),
    ];

    const propertyTypeOptions = [
        { id: "", name: "Todas" },
        ...propertyTypes.map(type => ({ id: type, name: type })),
    ];

    return (
        <>
            <Head title="Gerir Casas" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Gerir Casas
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                        <div className="mb-6 flex justify-between items-center">
                            <h1 className="text-3xl font-bold text-primary">Casas</h1>
                            <PrimaryButton href={route("admin.houses.create")}>Criar Nova Casa</PrimaryButton>
                        </div>

                        {/* LF-1502 — as casas já no ar sem certificado ficam como estão, listadas à gestão. */}
                        {isManager && missingCertificateCount > 0 && (
                            <p className="mb-6 rounded-lg bg-yellow-100 text-yellow-800 px-4 py-3 text-sm">
                                {missingCertificateCount === 1
                                    ? "1 casa está no site público sem Certificado Energético."
                                    : `${missingCertificateCount} casas estão no site público sem Certificado Energético.`}
                                {" "}Estão marcadas na lista; carregue o certificado na ficha ou registe a exceção da gestão.
                            </p>
                        )}

                        {/* Tabs */}
                        <div className="mb-6 flex gap-2 border-b border-neutral-100">
                            <button
                                onClick={() => setActiveTab("ativas")}
                                className={`px-4 py-2 font-medium transition-colors ${
                                    activeTab === "ativas"
                                        ? "border-b-2 border-primary text-primary"
                                        : "text-neutral-700 hover:text-neutral-900"
                                }`}
                            >
                                Ativas ({
                                    initialHouses.filter(h => {
                                        if (isRealEstateAgent && h.agent_id != auth.user?.id) return false;
                                        return h.is_active && h.status === 'approved';
                                    }).length
                                })
                            </button>
                            <button
                                onClick={() => setActiveTab("inativas")}
                                className={`px-4 py-2 font-medium transition-colors ${
                                    activeTab === "inativas"
                                        ? "border-b-2 border-primary text-primary"
                                        : "text-neutral-700 hover:text-neutral-900"
                                }`}
                            >
                                Inativas ({
                                    initialHouses.filter(h => {
                                        if (isRealEstateAgent && h.agent_id != auth.user?.id) return false;
                                        return !h.is_active;
                                    }).length
                                })
                            </button>
                            {(isManager || isRealEstateAgent) && (
                                <button
                                    onClick={() => setActiveTab("pendentes")}
                                    className={`px-4 py-2 font-medium transition-colors ${
                                        activeTab === "pendentes"
                                            ? "border-b-2 border-primary text-primary"
                                            : "text-neutral-700 hover:text-neutral-900"
                                    }`}
                                >
                                    Pendentes ({
                                        isRealEstateAgent
                                            ? initialHouses.filter(h => (h.status === 'pending' || h.status === 'pending_changes') && h.agent_id == auth.user?.id).length
                                            : initialHouses.filter(h => h.status === 'pending' || h.status === 'pending_changes').length
                                    })
                                </button>
                            )}
                        </div>

                        {/* Filters */}
                        <div className="bg-white rounded-lg shadow-sm p-6 mb-6">
                            <h3 className="text-lg font-bold text-primary mb-4">Filtros</h3>
                            <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                                <TextInput
                                    title="Pesquisar"
                                    value={searchTerm}
                                    onChange={(e) => setSearchTerm(e.target.value)}
                                    placeholder="Localização, título, tipo..."
                                />
                                <SelectInput
                                    title="Tipo de Anúncio"
                                    options={listingTypeOptions}
                                    value={filterListingType || ""}
                                    onChange={(e) => setFilterListingType(e.target.value)}
                                />
                                <SelectInput
                                    title="Cidade"
                                    options={cityOptions}
                                    value={filterCity || ""}
                                    onChange={(e) => setFilterCity(e.target.value)}
                                />
                                <SelectInput
                                    title="Tipologia"
                                    options={propertyTypeOptions}
                                    value={filterPropertyType || ""}
                                    onChange={(e) => setFilterPropertyType(e.target.value)}
                                />
                            </div>
                        </div>

                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <div className="p-6">
                                {filteredHouses && filteredHouses.length > 0 ? (
                                    <div className="space-y-4">
                                        {filteredHouses.map((house) => (
                                            <div
                                                key={house.id}
                                                className="border-2 border-neutral-100 rounded-lg p-4 hover:border-primary transition-colors"
                                            >
                                                <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                                                    <Link
                                                        href={route("admin.houses.edit", house.id)}
                                                        className="flex-1 cursor-pointer"
                                                    >
                                                        <div className="flex items-center gap-3 mb-2 flex-wrap">
                                                            {house.main_image && (
                                                                <img
                                                                    src={house.main_image}
                                                                    alt={house.location}
                                                                    className="w-20 h-20 object-cover rounded-lg"
                                                                    onError={(e) => {
                                                                        e.target.style.display = 'none';
                                                                    }}
                                                                />
                                                            )}
                                                            <div className="flex-1">
                                                                <h3 className="font-bold text-lg text-primary hover:text-accent-ink transition-colors">
                                                                    {house.location}
                                                                </h3>
                                                                {house.title && (
                                                                    <p className="text-sm text-neutral-700">{house.title}</p>
                                                                )}
                                                            </div>
                                                            <span className="px-2 py-1 rounded-lg text-xs font-semibold bg-blue-100 text-blue-800">
                                                                {getListingTypeLabel(house.listing_type)}
                                                            </span>
                                                            {house.is_highlighted && (
                                                                <span className="px-2 py-1 rounded-lg text-xs font-semibold bg-accent text-accent-foreground">
                                                                    {house.highlight_message || "Destaque"}
                                                                </span>
                                                            )}
                                                            {isManager && house.energy_certificate_missing && (
                                                                <span className="px-2 py-1 rounded-lg text-xs font-semibold bg-yellow-100 text-yellow-800" title="Publicada antes da regra do Certificado Energético (LF-1502): carregue-o na ficha da casa ou registe a exceção.">
                                                                    No ar sem Certificado Energético
                                                                </span>
                                                            )}
                                                            {house.status && (
                                                                <span className={`px-2 py-1 rounded-lg text-xs font-semibold ${
                                                                    house.status === 'pending' && house.has_pending_changes ? 'bg-orange-100 text-orange-800' :
                                                                    house.status === 'pending' ? 'bg-yellow-100 text-yellow-800' :
                                                                    house.status === 'pending_changes' ? 'bg-orange-100 text-orange-800' :
                                                                    house.status === 'approved' ? 'bg-green-100 text-green-800' :
                                                                    house.status === 'rejected' ? 'bg-red-100 text-red-800' :
                                                                    'bg-neutral-50 text-neutral-900'
                                                                }`}>
                                                                    {/* LF-1819 — uma alteração a uma casa publicada fica `pending`
                                                                        como uma casa nova; o selo distingue-as. */}
                                                                    {house.status === 'pending' && house.has_pending_changes ? 'Alterações pendentes' :
                                                                     house.status === 'pending' ? 'Pendente' :
                                                                     house.status === 'pending_changes' ? 'Alterações Pendentes' :
                                                                     house.status === 'approved' ? 'Aprovada' :
                                                                     house.status === 'rejected' ? 'Rejeitada' : house.status}
                                                                </span>
                                                            )}
                                                        </div>
                                                        <div className="flex flex-wrap gap-4 text-sm text-neutral-700 mb-2">
                                                            <span>{house.property_type}</span>
                                                            {/* Sem preço o acessor devolve null (LF-100295): sem isto
                                                                a célula ficava em branco, indistinguível de um preço
                                                                que não carregou. Aqui a audiência é interna, por isso
                                                                a palavra é a do resto do backoffice («Não definido»,
                                                                em âmbar) e não o «Sob consulta» do site público. */}
                                                            {house.formatted_price
                                                                ? <span className="font-bold text-primary">{house.formatted_price}</span>
                                                                : <span className="italic text-amber-600">Preço não definido</span>}
                                                            {/* LF-100301 — o mesmo 0 do preço: `bedrooms`/`bathrooms` são
                                                                NOT NULL e o controlador escreve 0 quando o campo vem vazio,
                                                                por isso «0 quartos» diz «por preencher» e não «não tem».
                                                                Nas páginas públicas a estatística desaparece; aqui NÃO — a
                                                                audiência é interna e quem gere imóveis precisa de VER a
                                                                lacuna para a fechar, que é a mesma razão pela qual o preço
                                                                em falta diz «Não definido» em âmbar em vez de sumir. */}
                                                            {roomCountLabel(house.bedrooms)
                                                                ? <span>{roomCountLabel(house.bedrooms)} quartos</span>
                                                                : <span className="italic text-amber-600">Quartos não definidos</span>}
                                                            {roomCountLabel(house.bathrooms)
                                                                ? <span>{roomCountLabel(house.bathrooms)} casas de banho</span>
                                                                : <span className="italic text-amber-600">Casas de banho não definidas</span>}
                                                        </div>
                                                        <div className="flex flex-wrap gap-4 text-xs text-neutral-600">
                                                            {house.agent_name && (
                                                                <span>Agente: {house.agent_name}</span>
                                                            )}
                                                            <span>Criada em: {formatDate(house.created_at)}</span>
                                                        </div>
                                                    </Link>
                                                    <div className="flex flex-col sm:flex-row gap-2" onClick={(e) => e.stopPropagation()}>
                                                        {/* Approve/reject: whoever HousePolicy lets manage (LF-100576) */}
                                                        {isManager && (house.status === 'pending' || house.status === 'pending_changes') && (
                                                            <>
                                                                <Button variant="primary"
                                                                    onClick={() => handleApprove(house.id)}
                                                                >
                                                                    Aprovar
                                                                </Button>
                                                                <Button variant="danger"
                                                                    onClick={() => handleReject(house.id)}
                                                                >
                                                                    Rejeitar
                                                                </Button>
                                                            </>
                                                        )}
                                                        <Link
                                                            href={route("admin.houses.edit", house.id)}
                                                            className="bg-accent hover:bg-accent-dark text-accent-foreground px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                                        >
                                                            Editar
                                                        </Link>
                                                        {/* LF-100348: o agente pode desativar a sua casa; ativar é da gestão */}
                                                        {house.status === 'approved' && (!isRealEstateAgent || house.is_active) && (
                                                            <button
                                                                onClick={() => handleToggleActive(house.id, house.location, house.is_active)}
                                                                className={`px-4 py-2 rounded-full font-bold transition-colors text-center text-sm ${
                                                                    house.is_active
                                                                        ? "bg-primary hover:bg-primary/90 text-white"
                                                                        : "bg-green-500 hover:bg-green-600 text-white"
                                                                }`}
                                                            >
                                                                {house.is_active ? "Desativar" : "Ativar"}
                                                            </button>
                                                        )}
                                                        {isManager && house.suspended_by_process && (
                                                            <button
                                                                onClick={() => handleKeepOff(house.id, house.location)}
                                                                title="Suspensa por um processo. Manter desligada: o processo deixa de poder voltar a publicar."
                                                                className="px-4 py-2 rounded-full font-bold transition-colors text-center text-sm bg-neutral-200 hover:bg-neutral-300 text-neutral-800"
                                                            >
                                                                Manter desligada
                                                            </button>
                                                        )}
                                                        {/* RealEstateAgent cannot delete houses */}
                                                        {!isRealEstateAgent && (
                                                            <Button variant="danger"
                                                                onClick={() => handleDelete(house.id, house.location)}
                                                            >
                                                                Eliminar
                                                            </Button>
                                                        )}
                                                    </div>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                ) : (
                                    <div className="text-center py-12">
                                        <p className="text-neutral-600 text-lg">
                                            {activeTab === "ativas"
                                                ? "Não há casas ativas com os filtros selecionados."
                                                : activeTab === "inativas"
                                                ? "Não há casas inativas com os filtros selecionados."
                                                : "Não há casas pendentes de aprovação."}
                                        </p>
                                        {(searchTerm || filterListingType || filterCity || filterPropertyType) && (
                                            <button
                                                onClick={() => {
                                                    setSearchTerm("");
                                                    setFilterListingType("");
                                                    setFilterCity("");
                                                    setFilterPropertyType("");
                                                }}
                                                className="mt-4 text-primary hover:underline"
                                            >
                                                Limpar filtros
                                            </button>
                                        )}
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>

            {/* Reject Modal — Modal partilhado (LF-100369 B4); Esc e clique fora = Cancelar */}
            <Modal
                show={showRejectModal}
                onClose={() => {
                    setShowRejectModal(false);
                    setRejectingHouseId(null);
                    resetReject();
                }}
                maxWidth="sm"
                closeable={!rejecting}
                labelledBy="reject-house-title"
                panelClassName="mb-0 p-6"
            >
                            {/* LF-1819 — numa casa publicada só se rejeita a alteração. */}
                            <h3 id="reject-house-title" className="text-lg font-bold text-primary mb-4">
                                {rejectingHouse?.has_pending_changes ? 'Rejeitar alterações' : 'Rejeitar casa'}
                            </h3>
                            <form onSubmit={submitReject}>
                                <div className="mb-4">
                                    <label htmlFor="reject-house-reason" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Motivo da Rejeição *
                                    </label>
                                    <TextAreaInput
                                        id="reject-house-reason"
                                        value={rejectData.rejection_reason}
                                        onChange={(e) => setRejectData('rejection_reason', e.target.value)}
                                        rows={4}
                                        required
                                    />
                                </div>
                                <div className="flex justify-end gap-3">
                                    <SecondaryButton
                                        type="button"
                                        onClick={() => {
                                            setShowRejectModal(false);
                                            setRejectingHouseId(null);
                                            resetReject();
                                        }}
                                    >
                                        Cancelar
                                    </SecondaryButton>
                                    <PrimaryButton type="submit" disabled={rejecting || !rejectData.rejection_reason}>
                                        Rejeitar
                                    </PrimaryButton>
                                </div>
                            </form>
            </Modal>
        </>
    );
}

