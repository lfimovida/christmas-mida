import { Head, useForm, router } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import NumberInput from "@/Components/NumberInput";
import CheckboxInput from "@/Components/CheckboxInput";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import { useState } from "react";
import { handleToast } from "@/Components/toast";
import { maybeCompressImage } from "@/lib/compressImage";
import { Button } from "@/Components/ui/button";

export default function RealEstateSettings({ auth, settings, statistics }) {
    const { data, setData, put, processing, errors } = useForm({
        is_simplified_mode: settings.is_simplified_mode,
        hero_text: settings.hero_text,
    });

    const [editingStatistic, setEditingStatistic] = useState(null);
    const [newStatistic, setNewStatistic] = useState(null);
    const [draggedIndex, setDraggedIndex] = useState(null);
    const [dragOverIndex, setDragOverIndex] = useState(null);

    // Validate file type
    const validateImageFile = (file) => {
        if (!file) return true; // No file is valid (optional field)

        // Validate file type
        const validTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'];
        if (!validTypes.includes(file.type)) {
            handleToast({
                message: 'Tipo de ficheiro inválido',
                type: 'error',
                description: 'Os formatos permitidos são JPG, JPEG, PNG e WEBP.',
            });
            return false;
        }
        
        return true;
    };

    const submit = (e) => {
        e.preventDefault();
        put(route("admin.real-estate.settings.update"));
    };

    const handleEditStatistic = (stat) => {
        setEditingStatistic({ ...stat });
    };

    const handleSaveStatistic = () => {
        if (!editingStatistic) return;
        // LF-1819 — sem texto o servidor recusa; diz-se logo o que falta.
        if (!String(editingStatistic.text ?? '').trim()) {
            handleToast({ message: 'Falta o texto da estatística', type: 'error', description: 'Escreva o texto antes de guardar.' });
            return;
        }

        const formData = new FormData();
        formData.append('text', editingStatistic.text);
        formData.append('order', editingStatistic.order);
        formData.append('is_active', editingStatistic.is_active ? 1 : 0);
        if (editingStatistic.image) {
            formData.append('image', editingStatistic.image);
        }

        formData.append('_method', 'PUT');
        router.post(
            route("admin.real-estate.statistics.update", editingStatistic.id),
            formData,
            {
                forceFormData: true,
                onSuccess: () => {
                    setEditingStatistic(null);
                    router.reload();
                },
                onError: (errors) => {
                    console.error('Error updating statistic:', Object.keys(errors ?? {}).join(', '));
                    const errorMessage = errors.text || errors.image || errors.order || errors.message || 'Ocorreu um erro ao atualizar a estatística. Por favor, tente novamente.';
                    handleToast({
                        message: 'Erro ao atualizar estatística',
                        type: 'error',
                        description: errorMessage,
                    });
                },
            }
        );
    };

    const handleDeleteStatistic = (id) => {
        if (confirm("Tem a certeza de que pretende eliminar esta estatística?")) {
            router.delete(route("admin.real-estate.statistics.destroy", id), {
                onSuccess: () => router.reload(),
            });
        }
    };

    const handleCreateStatistic = () => {
        setNewStatistic({
            text: "",
            order: statistics.length + 1,
            is_active: true,
            image: null,
        });
    };

    const handleSaveNewStatistic = () => {
        if (!newStatistic) return;
        // LF-1819 — sem texto o servidor recusa; diz-se logo o que falta.
        if (!String(newStatistic.text ?? '').trim()) {
            handleToast({ message: 'Falta o texto da estatística', type: 'error', description: 'Escreva o texto antes de guardar.' });
            return;
        }

        const formData = new FormData();
        formData.append('text', newStatistic.text);
        formData.append('order', newStatistic.order);
        formData.append('is_active', 1); // Always active for new statistics
        if (newStatistic.image) {
            formData.append('image', newStatistic.image);
        }

        router.post(
            route("admin.real-estate.statistics.store"),
            formData,
            {
                forceFormData: true,
                onSuccess: () => {
                    setNewStatistic(null);
                    router.reload();
                },
                onError: (errors) => {
                    console.error('Error creating statistic:', Object.keys(errors ?? {}).join(', '));
                    const errorMessage = errors.text || errors.image || errors.order || errors.message || 'Ocorreu um erro ao criar a estatística. Por favor, tente novamente.';
                    handleToast({
                        message: 'Erro ao criar estatística',
                        type: 'error',
                        description: errorMessage,
                    });
                },
            }
        );
    };

    const handleDragStart = (e, index) => {
        setDraggedIndex(index);
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/html', e.target);
    };

    const handleDragOver = (e, index) => {
        e.preventDefault();
        e.stopPropagation();
        e.dataTransfer.dropEffect = 'move';
        if (draggedIndex !== null && draggedIndex !== index) {
            setDragOverIndex(index);
        }
    };

    const handleDragLeave = (e) => {
        e.preventDefault();
        setDragOverIndex(null);
    };

    const handleDrop = (e, dropIndex) => {
        e.preventDefault();
        e.stopPropagation();
        
        if (draggedIndex === null || draggedIndex === dropIndex) {
            setDraggedIndex(null);
            return;
        }

        const sortedStats = [...statistics].sort((a, b) => a.order - b.order);
        
        // Get the dragged item
        const draggedItem = sortedStats[draggedIndex];
        
        // Create new array with reordered items
        const newStats = [...sortedStats];
        newStats.splice(draggedIndex, 1);
        newStats.splice(dropIndex, 0, draggedItem);

        // Update orders - only update items that actually changed position
        const updates = [];
        newStats.forEach((stat, newIndex) => {
            const originalIndex = sortedStats.findIndex(s => s.id === stat.id);
            const newOrder = newIndex + 1;
            const originalOrder = sortedStats[originalIndex]?.order || stat.order;
            
            if (newOrder !== originalOrder) {
                updates.push({
                    id: stat.id,
                    order: newOrder,
                    stat: sortedStats[originalIndex],
                });
            }
        });

        if (updates.length === 0) {
            setDraggedIndex(null);
            return;
        }

        // Update each statistic that changed order
        const updatePromises = updates.map((update) => {
            const formData = new FormData();
            formData.append('text', update.stat.text);
            formData.append('order', update.order);
            formData.append('is_active', update.stat.is_active ? 1 : 0);
            formData.append('_method', 'PUT');

            return window.axios.post(route("admin.real-estate.statistics.update", update.id), formData);
        });

        Promise.all(updatePromises).then(() => {
            setDraggedIndex(null);
            setDragOverIndex(null);
            router.reload();
        }).catch((error) => {
            console.error('Error updating statistics order:', error?.message, error?.response?.status);
            setDraggedIndex(null);
            setDragOverIndex(null);
        });
    };

    const handleDragEnd = () => {
        setDraggedIndex(null);
        setDragOverIndex(null);
    };

    return (
        <>
            <Head title="Configurações Imobiliário" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Configurações Imobiliário
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-8">
                        {/* Settings Section */}
                        <div className="bg-white rounded-lg shadow-sm p-6">
                            <h2 className="text-2xl font-bold text-primary mb-6">Configurações Gerais</h2>
                            <form onSubmit={submit} className="space-y-6">
                                <div className="flex flex-col">
                                    <div className="mb-2">
                                        <span className="text-primary uppercase font-bold">Modo Simplificado</span>
                                    </div>
                                    <CheckboxInput
                                        name="Modo Simplificado"
                                        checked={data.is_simplified_mode}
                                        onChange={(e) => setData("is_simplified_mode", e.target.checked)}
                                    />
                                    <p className="text-sm text-neutral-700 mt-2">
                                        No modo simplificado, apenas a secção 'Novidades' é exibida, sem pesquisa ou filtros.
                                    </p>
                                </div>

                                <TextAreaInput
                                    title="Texto do Hero"
                                    value={data.hero_text}
                                    onChange={(e) => setData("hero_text", e.target.value)}
                                    errorMessage={errors.hero_text}
                                    rows={3}
                                    description="Este texto será exibido na secção hero da página pública de imobiliário."
                                />

                                <div className="flex gap-4 justify-end pt-4 border-t">
                                    <PrimaryButton type="submit" disabled={processing}>
                                        {processing ? "A guardar..." : "Guardar Configurações"}
                                    </PrimaryButton>
                                </div>
                            </form>
                        </div>

                        {/* Statistics Section */}
                        <div className="bg-white rounded-lg shadow-sm p-6">
                            <div className="flex justify-between items-center mb-6">
                                <h2 className="text-2xl font-bold text-primary">Estatísticas</h2>
                                {statistics.length < 3 && (
                                    <PrimaryButton onClick={handleCreateStatistic}>
                                        Adicionar Estatística
                                    </PrimaryButton>
                                )}
                            </div>

                            {newStatistic && (
                                <div className="border-2 border-primary rounded-lg p-4 mb-4">
                                    <h3 className="font-bold text-lg mb-4">Nova Estatística</h3>
                                    <div className="space-y-4">
                                        <TextInput
                                            title="Texto"
                                            value={newStatistic.text}
                                            onChange={(e) => setNewStatistic({ ...newStatistic, text: e.target.value })}
                                        />
                                        <NumberInput
                                            title="Ordem"
                                            value={newStatistic.order || ""}
                                            onChange={(e) => setNewStatistic({ ...newStatistic, order: parseInt(e.target.value) || 0 })}
                                        />
                                        <div>
                                            <label className="text-primary uppercase font-bold mb-2 block">
                                                Imagem (Opcional)
                                            </label>
                                            <input
                                                type="file"
                                                accept="image/*"
                                                onChange={async (e) => {
                                                    const file = e.target.files?.[0];
                                                    if (file && validateImageFile(file)) {
                                                        try {
                                                            const compressed = await maybeCompressImage(file);
                                                            setNewStatistic({ ...newStatistic, image: compressed });
                                                        } catch (err) {
                                                            if (err?.imageTooLarge) {
                                                                handleToast({
                                                                    message: 'Imagem demasiado grande',
                                                                    type: 'error',
                                                                    description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
                                                                });
                                                                e.target.value = '';
                                                            }
                                                        }
                                                    } else if (file) {
                                                        // Reset file input if validation failed
                                                        e.target.value = '';
                                                    }
                                                }}
                                                className="rounded-full mt-1 block w-full bg-primary-light text-black border-none focus:border-none focus:ring-0"
                                            />
                                            <p className="text-sm text-neutral-700 mt-1">
                                                Formatos: JPG, JPEG, PNG e WEBP
                                            </p>
                                        </div>
                                        <div className="flex gap-2">
                                            <PrimaryButton onClick={handleSaveNewStatistic}>
                                                Guardar
                                            </PrimaryButton>
                                            <SecondaryButton onClick={() => setNewStatistic(null)}>
                                                Cancelar
                                            </SecondaryButton>
                                        </div>
                                    </div>
                                </div>
                            )}

                            <div className="space-y-4">
                                {[...statistics].sort((a, b) => a.order - b.order).map((stat, index) => {
                                    const sortedStats = [...statistics].sort((a, b) => a.order - b.order);
                                    const actualIndex = sortedStats.findIndex(s => s.id === stat.id);
                                    const isEditing = editingStatistic && editingStatistic.id === stat.id;
                                    
                                    return (
                                    <div 
                                        key={stat.id} 
                                        className={`border-2 rounded-lg p-4 transition-all ${
                                            draggedIndex === actualIndex 
                                                ? 'opacity-50 bg-neutral-50 border-neutral-200' 
                                                : dragOverIndex === actualIndex
                                                ? 'border-primary bg-primary-light'
                                                : 'border-neutral-100 bg-white'
                                        } ${isEditing ? 'border-primary' : ''}`}
                                        onDragOver={(e) => {
                                            if (!isEditing) {
                                                handleDragOver(e, actualIndex);
                                            }
                                        }}
                                        onDragLeave={handleDragLeave}
                                        onDrop={(e) => {
                                            if (!isEditing) {
                                                handleDrop(e, actualIndex);
                                            }
                                        }}
                                        onDragEnd={handleDragEnd}
                                    >
                                        {editingStatistic && editingStatistic.id === stat.id ? (
                                            <div className="space-y-4">
                                                <TextInput
                                                    title="Texto"
                                                    value={editingStatistic.text}
                                                    onChange={(e) => setEditingStatistic({ ...editingStatistic, text: e.target.value })}
                                                />
                                                <NumberInput
                                                    title="Ordem"
                                                    value={editingStatistic.order || ""}
                                                    onChange={(e) => setEditingStatistic({ ...editingStatistic, order: parseInt(e.target.value) || 0 })}
                                                />
                                                {stat.image_path && (
                                                    <div>
                                                        <p className="text-sm text-neutral-700 mb-2">Imagem atual:</p>
                                                        <img src={stat.image_path} alt="Current" className="w-32 h-32 object-cover rounded-lg" />
                                                    </div>
                                                )}
                                                <div>
                                                    <label className="text-primary uppercase font-bold mb-2 block">
                                                        Nova Imagem (Opcional)
                                                    </label>
                                                    <input
                                                        type="file"
                                                        accept="image/*"
                                                        onChange={async (e) => {
                                                            const file = e.target.files?.[0];
                                                            if (file && validateImageFile(file)) {
                                                                try {
                                                                    const compressed = await maybeCompressImage(file);
                                                                    setEditingStatistic({ ...editingStatistic, image: compressed });
                                                                } catch (err) {
                                                                    if (err?.imageTooLarge) {
                                                                        handleToast({
                                                                            message: 'Imagem demasiado grande',
                                                                            type: 'error',
                                                                            description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
                                                                        });
                                                                        e.target.value = '';
                                                                    }
                                                                }
                                                            } else if (file) {
                                                                // Reset file input if validation failed
                                                                e.target.value = '';
                                                            }
                                                        }}
                                                        className="rounded-full mt-1 block w-full bg-primary-light text-black border-none focus:border-none focus:ring-0"
                                                    />
                                                    <p className="text-sm text-neutral-700 mt-1">
                                                        Formatos: JPG, JPEG, PNG e WEBP
                                                    </p>
                                                </div>
                                                <div className="flex flex-col">
                                                    <CheckboxInput
                                                        name="Ativa"
                                                        checked={editingStatistic.is_active}
                                                        onChange={(e) => setEditingStatistic({ ...editingStatistic, is_active: e.target.checked })}
                                                    />
                                                </div>
                                                <div className="flex gap-2">
                                                    <PrimaryButton onClick={handleSaveStatistic}>
                                                        Guardar
                                                    </PrimaryButton>
                                                    <SecondaryButton onClick={() => setEditingStatistic(null)}>
                                                        Cancelar
                                                    </SecondaryButton>
                                                </div>
                                            </div>
                                        ) : (
                                            <div className="flex items-center justify-between">
                                                <div className="flex items-center gap-4 flex-1">
                                                    <div 
                                                        className="text-neutral-600 cursor-move hover:text-neutral-700 select-none"
                                                        draggable
                                                        onDragStart={(e) => {
                                                            e.stopPropagation();
                                                            handleDragStart(e, actualIndex);
                                                        }}
                                                        onDragEnd={handleDragEnd}
                                                        onMouseDown={(e) => e.stopPropagation()}
                                                        title="Arraste para reordenar"
                                                    >
                                                        <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M4 8h16M4 16h16" />
                                                        </svg>
                                                    </div>
                                                    {stat.image_path && (
                                                        <img src={stat.image_path} alt={stat.text} className="w-20 h-20 object-cover rounded-lg" />
                                                    )}
                                                    <div>
                                                        <p className="font-bold text-lg">{stat.text}</p>
                                                        <p className="text-sm text-neutral-600">Ordem: {stat.order}</p>
                                                        <span className={`px-2 py-1 rounded-lg text-xs font-semibold ${
                                                            stat.is_active ? "bg-green-100 text-green-800" : "bg-neutral-50 text-neutral-900"
                                                        }`}>
                                                            {stat.is_active ? "Ativa" : "Inativa"}
                                                        </span>
                                                    </div>
                                                </div>
                                                <div className="flex gap-2">
                                                    <Button variant="dark"
                                                        onClick={(e) => {
                                                            e.stopPropagation();
                                                            e.preventDefault();
                                                            handleEditStatistic(stat);
                                                        }}
                                                    >
                                                        Editar
                                                    </Button>
                                                    <Button variant="danger"
                                                        onClick={(e) => {
                                                            e.stopPropagation();
                                                            e.preventDefault();
                                                            handleDeleteStatistic(stat.id);
                                                        }}
                                                    >
                                                        Eliminar
                                                    </Button>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                    );
                                })}
                            </div>
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}

