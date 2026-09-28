import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import Modal from "@/Components/Modal";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import SelectInput from "@/Components/SelectInput";
import { PROPERTY_LEAD_STATUS_TONE, statusBadge } from "@/lib/statusStyles";
//import { route } from "ziggy-js";

// LF-100326 — `canManageLeads` é false para o Gestor(a) de Imobiliário: ele vê
// as leads de todos os agentes, mas criar/editar/apagar é só do agente dono
// (as rotas de escrita são role:RealEstateAgent). Sem a prop, o agente mantém
// os botões.
export default function Leads({ auth, leads, houses, filters: initialFilters, canManageLeads = true }) {
    const [showCreateModal, setShowCreateModal] = useState(false);
    const [editingLead, setEditingLead] = useState(null);
    const [filters, setFilters] = useState(initialFilters || { status: '', house_id: '' });

    const { data: createData, setData: setCreateData, post: createPost, processing: creating, reset: resetCreate, errors: createErrors } = useForm({
        house_id: '',
        name: '',
        email: '',
        phone: '',
        inquiry_date: new Date().toISOString().split('T')[0],
        status: 'interested',
        notes: '',
        follow_up_date: '',
    });

    const { data: editData, setData: setEditData, put: updatePut, processing: updating, reset: resetEdit, errors: editErrors } = useForm({
        name: '',
        email: '',
        phone: '',
        inquiry_date: '',
        status: 'interested',
        notes: '',
        follow_up_date: '',
    });

    const statusOptions = [
        { id: '', name: 'Todos' },
        { id: 'interested', name: 'Interessado' },
        { id: 'viewing', name: 'A Visitar' },
        { id: 'offer', name: 'Oferta' },
        { id: 'closed', name: 'Fechado' },
        { id: 'lost', name: 'Perdido' },
    ];

    const statusLabels = {
        interested: 'Interessado',
        viewing: 'A Visitar',
        offer: 'Oferta',
        closed: 'Fechado',
        lost: 'Perdido',
    };

    const statusColors = Object.fromEntries(
        Object.keys(PROPERTY_LEAD_STATUS_TONE).map((k) => [k, statusBadge(PROPERTY_LEAD_STATUS_TONE, k)]),
    );

    const houseOptions = [
        { id: '', name: 'Todas' },
        ...houses.map(house => ({ id: house.id, name: `${house.title || 'Sem título'} - ${house.location}` })),
    ];

    const handleFilterChange = (key, value) => {
        const newFilters = { ...filters, [key]: value };
        setFilters(newFilters);
        router.get(route('real-estate-agent.leads'), newFilters, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const handleCreate = (e) => {
        e.preventDefault();
        createPost(route('real-estate-agent.leads.store'), {
            onSuccess: () => {
                setShowCreateModal(false);
                resetCreate();
            },
        });
    };

    const handleEdit = (lead) => {
        setEditingLead(lead);
        setEditData({
            name: lead.name || '',
            email: lead.email || '',
            phone: lead.phone || '',
            inquiry_date: lead.inquiry_date || '',
            status: lead.status || 'interested',
            notes: lead.notes || '',
            follow_up_date: lead.follow_up_date || '',
        });
    };

    const handleUpdate = (e) => {
        e.preventDefault();
        updatePut(route('real-estate-agent.leads.update', editingLead.id), {
            onSuccess: () => {
                setEditingLead(null);
                resetEdit();
            },
        });
    };

    const handleDelete = (id) => {
        if (confirm('Tem certeza que deseja eliminar este lead?')) {
            router.delete(route('real-estate-agent.leads.delete', id));
        }
    };

    const formatDate = (dateString) => {
        if (!dateString) return 'N/A';
        try {
            return new Date(dateString).toLocaleDateString('pt-PT');
        } catch {
            return dateString;
        }
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                    Gerir Leads
                </h2>
            }
        >
            <Head title="Gerir Leads - Agente Imobiliário" />

            <div className="py-12">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                    <div className="mb-6 flex justify-between items-center">
                        <Link
                            href={route('homepage')}
                            className="text-primary hover:text-accent-ink font-semibold"
                        >
                            ← Voltar à Página Inicial
                        </Link>
                        {canManageLeads && (
                            <PrimaryButton onClick={() => setShowCreateModal(true)}>
                                Criar Novo Lead
                            </PrimaryButton>
                        )}
                    </div>

                    {/* Filters */}
                    <div className="bg-white rounded-2xl p-6 mb-6 shadow-sm">
                        <h3 className="text-lg font-bold text-primary mb-4">Filtros</h3>
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-sm font-medium text-neutral-800 mb-2">
                                    Estado
                                </label>
                                <SelectInput
                                    value={filters.status || ''}
                                    onChange={(e) => handleFilterChange('status', e.target.value)}
                                    options={statusOptions}
                                />
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-neutral-800 mb-2">
                                    Casa
                                </label>
                                <SelectInput
                                    value={filters.house_id || ''}
                                    onChange={(e) => handleFilterChange('house_id', e.target.value)}
                                    options={houseOptions}
                                />
                            </div>
                        </div>
                    </div>

                    {/* Leads Table */}
                    <div className="bg-white rounded-2xl shadow-sm overflow-hidden">
                        <div className="overflow-x-auto">
                            <table className="min-w-full divide-y divide-neutral-100">
                                <thead className="bg-neutral-50">
                                    <tr>
                                        <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                            Nome
                                        </th>
                                        <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                            Contacto
                                        </th>
                                        <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                            Casa
                                        </th>
                                        <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                            Data Inquérito
                                        </th>
                                        <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                            Estado
                                        </th>
                                        <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                            Seguimento
                                        </th>
                                        <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                            Ações
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="bg-white divide-y divide-neutral-100">
                                    {leads.data && leads.data.length > 0 ? (
                                        leads.data.map((lead) => (
                                            <tr key={lead.id} className="hover:bg-neutral-50">
                                                <td className="px-6 py-4 whitespace-nowrap">
                                                    <div className="text-sm font-medium text-neutral-900">{lead.name}</div>
                                                </td>
                                                <td className="px-6 py-4 whitespace-nowrap">
                                                    <div className="text-sm text-neutral-900">{lead.email}</div>
                                                    <div className="text-sm text-neutral-600">{lead.phone}</div>
                                                </td>
                                                <td className="px-6 py-4">
                                                    <div className="text-sm text-neutral-900">
                                                        {lead.house?.title || lead.house?.location || 'N/A'}
                                                    </div>
                                                </td>
                                                <td className="px-6 py-4 whitespace-nowrap">
                                                    <div className="text-sm text-neutral-900">{formatDate(lead.inquiry_date)}</div>
                                                </td>
                                                <td className="px-6 py-4 whitespace-nowrap">
                                                    <span className={`px-2 py-1 text-xs font-semibold rounded-full ${statusColors[lead.status] || 'bg-neutral-50 text-neutral-900'}`}>
                                                        {statusLabels[lead.status] || lead.status}
                                                    </span>
                                                </td>
                                                <td className="px-6 py-4 whitespace-nowrap">
                                                    <div className="text-sm text-neutral-900">
                                                        {lead.follow_up_date ? formatDate(lead.follow_up_date) : 'N/A'}
                                                    </div>
                                                </td>
                                                <td className="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                                    {canManageLeads ? (
                                                        <>
                                                            <button
                                                                onClick={() => handleEdit(lead)}
                                                                className="text-primary hover:text-accent-ink mr-3"
                                                            >
                                                                Editar
                                                            </button>
                                                            <button
                                                                onClick={() => handleDelete(lead.id)}
                                                                className="text-red-600 hover:text-red-900"
                                                            >
                                                                Eliminar
                                                            </button>
                                                        </>
                                                    ) : (
                                                        <span className="text-neutral-600">Só leitura</span>
                                                    )}
                                                </td>
                                            </tr>
                                        ))
                                    ) : (
                                        <tr>
                                            <td colSpan="7" className="px-6 py-4 text-center text-neutral-600">
                                                Nenhum lead encontrado
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>

                        {/* Pagination */}
                        {leads.links && leads.links.length > 3 && (
                            <div className="bg-white px-4 py-3 border-t border-neutral-100 sm:px-6">
                                <div className="flex items-center justify-between">
                                    <div className="flex-1 flex justify-between sm:hidden">
                                        {leads.links[0].url && (
                                            <Link
                                                href={leads.links[0].url}
                                                className="relative inline-flex items-center px-4 py-2 border border-neutral-200 text-sm font-medium rounded-full text-neutral-800 bg-white hover:bg-neutral-50"
                                            >
                                                Anterior
                                            </Link>
                                        )}
                                        {leads.links[leads.links.length - 1].url && (
                                            <Link
                                                href={leads.links[leads.links.length - 1].url}
                                                className="ml-3 relative inline-flex items-center px-4 py-2 border border-neutral-200 text-sm font-medium rounded-full text-neutral-800 bg-white hover:bg-neutral-50"
                                            >
                                                Seguinte
                                            </Link>
                                        )}
                                    </div>
                                    <div className="hidden sm:flex-1 sm:flex sm:items-center sm:justify-between">
                                        <div>
                                            <p className="text-sm text-neutral-800">
                                                Mostrando <span className="font-medium">{leads.from || 0}</span> a{' '}
                                                <span className="font-medium">{leads.to || 0}</span> de{' '}
                                                <span className="font-medium">{leads.total || 0}</span> resultados
                                            </p>
                                        </div>
                                        <div>
                                            <nav className="relative z-0 inline-flex rounded-lg shadow-sm -space-x-px" aria-label="Pagination">
                                                {leads.links.map((link, index) => (
                                                    <Link
                                                        key={index}
                                                        href={link.url || '#'}
                                                        className={`relative inline-flex items-center px-4 py-2 border text-sm font-medium ${
                                                            link.active
                                                                ? 'z-10 bg-primary border-primary text-white'
                                                                : 'bg-white border-neutral-200 text-neutral-600 hover:bg-neutral-50'
                                                        } ${!link.url ? 'cursor-not-allowed opacity-50' : ''}`}
                                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                                    />
                                                ))}
                                            </nav>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            </div>

            {/* Create Modal — Modal partilhado (LF-100369 B4); Esc e clique fora = Cancelar */}
            <Modal
                show={showCreateModal}
                onClose={() => {
                    setShowCreateModal(false);
                    resetCreate();
                }}
                closeable={!creating}
                maxWidth="md"
                labelledBy="create-lead-title"
                panelClassName="mb-0 p-6 max-h-[calc(100dvh-3rem)] overflow-y-auto"
            >
                            <h3 id="create-lead-title" className="text-lg font-bold text-primary mb-4">Criar Novo Lead</h3>
                            <form onSubmit={handleCreate}>
                                <div className="mb-4">
                                    <label htmlFor="create-lead-field-1" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Casa *
                                    </label>
                                    <SelectInput
                                        id="create-lead-field-1"
                                        value={createData.house_id}
                                        onChange={(e) => setCreateData('house_id', e.target.value)}
                                        options={houseOptions.filter(h => h.id !== '')}
                                        error={createErrors.house_id}
                                    />
                                </div>
                                <div className="mb-4">
                                    <label htmlFor="create-lead-field-2" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Nome *
                                    </label>
                                    <TextInput
                                        id="create-lead-field-2"
                                        value={createData.name}
                                        onChange={(e) => setCreateData('name', e.target.value)}
                                        error={createErrors.name}
                                    />
                                </div>
                                <div className="mb-4">
                                    <label htmlFor="create-lead-field-3" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Email *
                                    </label>
                                    <TextInput
                                        id="create-lead-field-3"
                                        type="email"
                                        value={createData.email}
                                        onChange={(e) => setCreateData('email', e.target.value)}
                                        error={createErrors.email}
                                    />
                                </div>
                                <div className="mb-4">
                                    <label htmlFor="create-lead-field-4" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Telefone *
                                    </label>
                                    <TextInput
                                        id="create-lead-field-4"
                                        value={createData.phone}
                                        onChange={(e) => setCreateData('phone', e.target.value)}
                                        error={createErrors.phone}
                                    />
                                </div>
                                <div className="mb-4">
                                    <label htmlFor="create-lead-field-5" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Data do Inquérito *
                                    </label>
                                    <TextInput
                                        id="create-lead-field-5"
                                        type="date"
                                        value={createData.inquiry_date}
                                        onChange={(e) => setCreateData('inquiry_date', e.target.value)}
                                        error={createErrors.inquiry_date}
                                    />
                                </div>
                                <div className="mb-4">
                                    <label htmlFor="create-lead-field-6" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Estado
                                    </label>
                                    <SelectInput
                                        id="create-lead-field-6"
                                        value={createData.status}
                                        onChange={(e) => setCreateData('status', e.target.value)}
                                        options={statusOptions.filter(s => s.id !== '')}
                                        error={createErrors.status}
                                    />
                                </div>
                                <div className="mb-4">
                                    <label htmlFor="create-lead-field-7" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Notas
                                    </label>
                                    <TextAreaInput
                                        id="create-lead-field-7"
                                        value={createData.notes}
                                        onChange={(e) => setCreateData('notes', e.target.value)}
                                        error={createErrors.notes}
                                    />
                                </div>
                                <div className="mb-4">
                                    <label htmlFor="create-lead-field-8" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Data de Seguimento
                                    </label>
                                    <TextInput
                                        id="create-lead-field-8"
                                        type="date"
                                        value={createData.follow_up_date}
                                        onChange={(e) => setCreateData('follow_up_date', e.target.value)}
                                        error={createErrors.follow_up_date}
                                    />
                                </div>
                                <div className="flex justify-end gap-3">
                                    <SecondaryButton
                                        type="button"
                                        onClick={() => {
                                            setShowCreateModal(false);
                                            resetCreate();
                                        }}
                                    >
                                        Cancelar
                                    </SecondaryButton>
                                    <PrimaryButton type="submit" disabled={creating}>
                                        Criar
                                    </PrimaryButton>
                                </div>
                            </form>
            </Modal>

            {/* Edit Modal — Modal partilhado (LF-100369 B4); Esc e clique fora = Cancelar */}
            <Modal
                show={!!editingLead}
                onClose={() => {
                    setEditingLead(null);
                    resetEdit();
                }}
                closeable={!updating}
                maxWidth="md"
                labelledBy="edit-lead-title"
                panelClassName="mb-0 p-6 max-h-[calc(100dvh-3rem)] overflow-y-auto"
            >
                            <h3 id="edit-lead-title" className="text-lg font-bold text-primary mb-4">Editar Lead</h3>
                            <form onSubmit={handleUpdate}>
                                <div className="mb-4">
                                    <label htmlFor="edit-lead-field-1" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Nome *
                                    </label>
                                    <TextInput
                                        id="edit-lead-field-1"
                                        value={editData.name}
                                        onChange={(e) => setEditData('name', e.target.value)}
                                        error={editErrors.name}
                                    />
                                </div>
                                <div className="mb-4">
                                    <label htmlFor="edit-lead-field-2" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Email *
                                    </label>
                                    <TextInput
                                        id="edit-lead-field-2"
                                        type="email"
                                        value={editData.email}
                                        onChange={(e) => setEditData('email', e.target.value)}
                                        error={editErrors.email}
                                    />
                                </div>
                                <div className="mb-4">
                                    <label htmlFor="edit-lead-field-3" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Telefone *
                                    </label>
                                    <TextInput
                                        id="edit-lead-field-3"
                                        value={editData.phone}
                                        onChange={(e) => setEditData('phone', e.target.value)}
                                        error={editErrors.phone}
                                    />
                                </div>
                                <div className="mb-4">
                                    <label htmlFor="edit-lead-field-4" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Data do Inquérito *
                                    </label>
                                    <TextInput
                                        id="edit-lead-field-4"
                                        type="date"
                                        value={editData.inquiry_date}
                                        onChange={(e) => setEditData('inquiry_date', e.target.value)}
                                        error={editErrors.inquiry_date}
                                    />
                                </div>
                                <div className="mb-4">
                                    <label htmlFor="edit-lead-field-5" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Estado *
                                    </label>
                                    <SelectInput
                                        id="edit-lead-field-5"
                                        value={editData.status}
                                        onChange={(e) => setEditData('status', e.target.value)}
                                        options={statusOptions.filter(s => s.id !== '')}
                                        error={editErrors.status}
                                    />
                                </div>
                                <div className="mb-4">
                                    <label htmlFor="edit-lead-field-6" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Notas
                                    </label>
                                    <TextAreaInput
                                        id="edit-lead-field-6"
                                        value={editData.notes}
                                        onChange={(e) => setEditData('notes', e.target.value)}
                                        error={editErrors.notes}
                                    />
                                </div>
                                <div className="mb-4">
                                    <label htmlFor="edit-lead-field-7" className="block text-sm font-medium text-neutral-700 mb-2">
                                        Data de Seguimento
                                    </label>
                                    <TextInput
                                        id="edit-lead-field-7"
                                        type="date"
                                        value={editData.follow_up_date}
                                        onChange={(e) => setEditData('follow_up_date', e.target.value)}
                                        error={editErrors.follow_up_date}
                                    />
                                </div>
                                <div className="flex justify-end gap-3">
                                    <SecondaryButton
                                        type="button"
                                        onClick={() => {
                                            setEditingLead(null);
                                            resetEdit();
                                        }}
                                    >
                                        Cancelar
                                    </SecondaryButton>
                                    <PrimaryButton type="submit" disabled={updating}>
                                        Atualizar
                                    </PrimaryButton>
                                </div>
                            </form>
            </Modal>
        </AuthenticatedLayout>
    );
}
