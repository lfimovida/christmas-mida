import { Head, Link, useForm, router } from "@inertiajs/react";
import { handleToast } from "@/Components/toast";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import SelectInput from "@/Components/SelectInput";
import NumberInput from "@/Components/NumberInput";
import CheckboxInput from "@/Components/CheckboxInput";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import { useState } from "react";

export default function HousesCreate({ auth, agents }) {
    const { data, setData, post, processing, errors } = useForm({
        title: "",
        listing_type: "buy",
        location: "",
        city: "",
        district: "",
        property_type: "",
        price: "",
        bedrooms: "",
        bathrooms: "",
        area: "",
        lot_size: "",
        year_built: "",
        energy_rating: "",
        description: "",
        location_description: "",
        is_active: true,
        is_highlighted: false,
        highlight_message: "",
        agent_id: "",
        agent_photo: null,
        agent_name: "",
        agent_rating: "",
        agent_max_rating: 6,
        latitude: "",
        longitude: "",
        images: [],
    });

    const [imagePreviews, setImagePreviews] = useState([]);
    const [agentPhotoPreview, setAgentPhotoPreview] = useState(null);
    const [draggedImageIndex, setDraggedImageIndex] = useState(null);
    const [dragOverImageIndex, setDragOverImageIndex] = useState(null);

    const submit = (e) => {
        e.preventDefault();
        post(route("admin.houses.store"), {
            forceFormData: true,
            preserveScroll: false,
            onSuccess: () => {
                handleToast({
                    message: 'Casa criada com sucesso!',
                    type: 'success',
                    description: 'A nova casa foi adicionada ao sistema.'
                });
                // Redirect to houses index after a short delay
                setTimeout(() => {
                    router.visit(route("admin.houses.index"));
                }, 1500);
            },
            onError: (errors) => {
                handleToast({
                    message: 'Erro ao criar casa',
                    type: 'error',
                    description: 'Por favor, verifique os campos e tente novamente.'
                });
            },
        });
    };

    const handleImageChange = (e) => {
        const newFiles = Array.from(e.target.files || []);
        if (newFiles.length === 0) return;
        
        // Append new files to existing ones
        const currentFiles = data.images || [];
        const allFiles = [...currentFiles, ...newFiles];
        setData("images", allFiles);
        
        // Create previews for new files and append to existing previews
        const currentPreviews = imagePreviews || [];
        const newPreviews = newFiles.map(file => URL.createObjectURL(file));
        const allPreviews = [...currentPreviews, ...newPreviews];
        setImagePreviews(allPreviews);
        
        // Reset the input so the same file can be selected again if needed
        e.target.value = '';
    };

    const handleImageDragStart = (e, index) => {
        setDraggedImageIndex(index);
        e.dataTransfer.effectAllowed = 'move';
    };

    const handleImageDragOver = (e, index) => {
        e.preventDefault();
        e.stopPropagation();
        if (draggedImageIndex !== null && draggedImageIndex !== index) {
            setDragOverImageIndex(index);
        }
    };

    const handleImageDragLeave = () => {
        setDragOverImageIndex(null);
    };

    const handleImageDrop = (e, dropIndex) => {
        e.preventDefault();
        e.stopPropagation();
        
        if (draggedImageIndex === null || draggedImageIndex === dropIndex) {
            setDraggedImageIndex(null);
            setDragOverImageIndex(null);
            return;
        }

        const newFiles = [...data.images];
        const newPreviews = [...imagePreviews];
        const draggedItem = newFiles[draggedImageIndex];
        const draggedPreview = newPreviews[draggedImageIndex];
        
        newFiles.splice(draggedImageIndex, 1);
        newPreviews.splice(draggedImageIndex, 1);
        newFiles.splice(dropIndex, 0, draggedItem);
        newPreviews.splice(dropIndex, 0, draggedPreview);

        setData("images", newFiles);
        setImagePreviews(newPreviews);
        setDraggedImageIndex(null);
        setDragOverImageIndex(null);
    };

    const handleImageDragEnd = () => {
        setDraggedImageIndex(null);
        setDragOverImageIndex(null);
    };

    const handleRemoveImage = (index) => {
        const newFiles = data.images.filter((_, i) => i !== index);
        const newPreviews = imagePreviews.filter((_, i) => i !== index);
        setData("images", newFiles);
        setImagePreviews(newPreviews);
    };

    const listingTypeOptions = [
        { id: "buy", name: "Para Comprar" },
        { id: "rent", name: "Para Arrendar" },
    ];

    const energyRatingOptions = [
        { id: "A+", name: "A+" },
        { id: "A", name: "A" },
        { id: "B", name: "B" },
        { id: "C", name: "C" },
        { id: "D", name: "D" },
        { id: "E", name: "E" },
        { id: "F", name: "F" },
        { id: "G", name: "G" },
    ];

    const agentOptions = [
        { id: "", name: "Nenhum" },
        ...agents.map((agent) => ({
            id: agent.id,
            name: `${agent.name} (${agent.email})`,
        })),
    ];

    return (
        <>
            <Head title="Criar Casa" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                        Criar Nova Casa
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-4xl mx-auto sm:px-6 lg:px-8">
                        <div className="mb-6">
                            <Link href={route("admin.houses.index")}>
                                <button className="text-primary hover:text-accent font-medium flex items-center gap-2">
                                    <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 19l-7-7 7-7" />
                                    </svg>
                                    Voltar
                                </button>
                            </Link>
                        </div>
                        <form onSubmit={submit} className="bg-white rounded-lg shadow-sm p-6 space-y-6">
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <SelectInput
                                    title="Tipo de Anúncio"
                                    options={listingTypeOptions}
                                    value={data.listing_type}
                                    onChange={(value) => setData("listing_type", value)}
                                    errorMessage={errors.listing_type}
                                />

                                <TextInput
                                    title="Título (Opcional)"
                                    value={data.title}
                                    onChange={(e) => setData("title", e.target.value)}
                                    errorMessage={errors.title}
                                    optional
                                />
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <TextInput
                                    title="Localização Completa"
                                    value={data.location}
                                    onChange={(e) => setData("location", e.target.value)}
                                    errorMessage={errors.location}
                                    placeholder="Ex: Pt - Vila Real, Parada de Cunhos"
                                />

                                <TextInput
                                    title="Cidade"
                                    value={data.city}
                                    onChange={(e) => setData("city", e.target.value)}
                                    errorMessage={errors.city}
                                />
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <TextInput
                                    title="Distrito/Bairro (Opcional)"
                                    value={data.district}
                                    onChange={(e) => setData("district", e.target.value)}
                                    errorMessage={errors.district}
                                    optional
                                />

                                <TextInput
                                    title="Tipologia"
                                    value={data.property_type}
                                    onChange={(e) => setData("property_type", e.target.value)}
                                    errorMessage={errors.property_type}
                                    placeholder="Ex: Moradia T3, Apartamento T2"
                                />
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
                                <NumberInput
                                    title="Preço (€)"
                                    value={data.price || ""}
                                    onChange={(e) => setData("price", e.target.value)}
                                    errorMessage={errors.price}
                                />

                                <NumberInput
                                    title="Quartos"
                                    value={data.bedrooms || ""}
                                    onChange={(e) => setData("bedrooms", e.target.value)}
                                    errorMessage={errors.bedrooms}
                                />

                                <NumberInput
                                    title="Casas de Banho"
                                    value={data.bathrooms || ""}
                                    onChange={(e) => setData("bathrooms", e.target.value)}
                                    errorMessage={errors.bathrooms}
                                />
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
                                <NumberInput
                                    title="Área (m²)"
                                    value={data.area || ""}
                                    onChange={(e) => setData("area", e.target.value)}
                                    errorMessage={errors.area}
                                />

                                <NumberInput
                                    title="Área do Terreno (m²) (Opcional)"
                                    value={data.lot_size || ""}
                                    onChange={(e) => setData("lot_size", e.target.value)}
                                    errorMessage={errors.lot_size}
                                    optional
                                />

                                <NumberInput
                                    title="Ano de Construção (Opcional)"
                                    value={data.year_built || ""}
                                    onChange={(e) => setData("year_built", e.target.value)}
                                    errorMessage={errors.year_built}
                                    optional
                                />
                            </div>

                            <SelectInput
                                title="Certificado Energético (Opcional)"
                                options={energyRatingOptions}
                                value={data.energy_rating}
                                onChange={(value) => setData("energy_rating", value)}
                                errorMessage={errors.energy_rating}
                                optional
                            />

                            <TextAreaInput
                                title="Descrição"
                                value={data.description}
                                onChange={(e) => setData("description", e.target.value)}
                                errorMessage={errors.description}
                                optional
                                rows={5}
                            />

                            <TextAreaInput
                                title="Descrição da Localização"
                                value={data.location_description}
                                onChange={(e) => setData("location_description", e.target.value)}
                                errorMessage={errors.location_description}
                                optional
                                rows={4}
                            />

                            <div className="border-t pt-6">
                                <h3 className="text-lg font-bold text-primary mb-4">Estado</h3>
                                <div className="space-y-4">
                                    <CheckboxInput
                                        name="Propriedade Ativa"
                                        checked={data.is_active !== undefined ? data.is_active : true}
                                        onChange={(e) => setData("is_active", e.target.checked)}
                                    />
                                    <p className="text-sm text-gray-600">
                                        Propriedades inativas não serão exibidas no site público.
                                    </p>
                                </div>
                            </div>

                            <div className="border-t pt-6">
                                <h3 className="text-lg font-bold text-primary mb-4">Destaque</h3>
                                <div className="space-y-4">
                                    <CheckboxInput
                                        name="Destacar esta propriedade"
                                        checked={data.is_highlighted}
                                        onChange={(e) => setData("is_highlighted", e.target.checked)}
                                    />
                                    <p className="text-sm text-gray-600">
                                        Propriedades destacadas aparecem com destaque visual e uma mensagem especial.
                                    </p>

                                    {data.is_highlighted && (
                                        <TextInput
                                            title="Mensagem de Destaque"
                                            value={data.highlight_message}
                                            onChange={(e) => setData("highlight_message", e.target.value)}
                                            errorMessage={errors.highlight_message}
                                            placeholder="Ex: Descida de Preço"
                                            optional
                                        />
                                    )}
                                </div>
                            </div>

                            <div className="border-t pt-6">
                                <h3 className="text-lg font-bold text-primary mb-4">Agente</h3>
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                    <SelectInput
                                        title="Agente"
                                        options={agentOptions}
                                        value={data.agent_id}
                                        onChange={(value) => setData("agent_id", value)}
                                        errorMessage={errors.agent_id}
                                        optional
                                    />

                                    <TextInput
                                        title="Nome do Agente (Opcional)"
                                        value={data.agent_name}
                                        onChange={(e) => setData("agent_name", e.target.value)}
                                        errorMessage={errors.agent_name}
                                        optional
                                    />
                                </div>

                                <div className="grid grid-cols-1 md:grid-cols-3 gap-6 mt-4">
                                    <div className="flex flex-col">
                                        <label className="text-primary uppercase font-bold mb-2">
                                            Foto do Agente (Opcional)
                                        </label>
                                        {agentPhotoPreview && (
                                            <div className="mb-2 relative">
                                                <img src={agentPhotoPreview} alt="Agent preview" className="w-20 h-20 object-cover rounded" />
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setAgentPhotoPreview(null);
                                                        setData("agent_photo", null);
                                                    }}
                                                    className="absolute top-0 right-0 bg-red-500 text-white rounded-full w-6 h-6 flex items-center justify-center text-xs hover:bg-red-600"
                                                >
                                                    ×
                                                </button>
                                            </div>
                                        )}
                                        <input
                                            type="file"
                                            accept="image/*"
                                            onChange={(e) => {
                                                const file = e.target.files[0] || null;
                                                setData("agent_photo", file);
                                                if (file) {
                                                    setAgentPhotoPreview(URL.createObjectURL(file));
                                                } else {
                                                    setAgentPhotoPreview(null);
                                                }
                                            }}
                                            className="rounded-3xl mt-1 block w-full bg-primary-light text-black border-none focus:border-none focus:ring-0"
                                        />
                                        {errors.agent_photo && (
                                            <span className="text-red-500 text-xs mt-1">{errors.agent_photo}</span>
                                        )}
                                        <p className="text-xs text-gray-600 mt-2">
                                            Se não for definida uma foto, será utilizada a foto do perfil do utilizador selecionado.
                                        </p>
                                    </div>

                                    <NumberInput
                                        title="Avaliação do Agente (Opcional)"
                                        value={data.agent_rating || ""}
                                        onChange={(e) => setData("agent_rating", e.target.value)}
                                        errorMessage={errors.agent_rating}
                                        optional
                                    />

                                    <NumberInput
                                        title="Avaliação Máxima (Opcional)"
                                        value={data.agent_max_rating || ""}
                                        onChange={(e) => setData("agent_max_rating", e.target.value)}
                                        errorMessage={errors.agent_max_rating}
                                        optional
                                    />
                                </div>
                            </div>

                            <div className="border-t pt-6">
                                <h3 className="text-lg font-bold text-primary mb-4">Coordenadas (Opcional)</h3>
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                    <NumberInput
                                        title="Latitude"
                                        value={data.latitude || ""}
                                        onChange={(e) => setData("latitude", e.target.value)}
                                        errorMessage={errors.latitude}
                                        optional
                                        allowNegative
                                        min={-90}
                                        max={90}
                                    />

                                    <NumberInput
                                        title="Longitude"
                                        value={data.longitude || ""}
                                        onChange={(e) => setData("longitude", e.target.value)}
                                        errorMessage={errors.longitude}
                                        optional
                                        allowNegative
                                        min={-180}
                                        max={180}
                                    />
                                </div>
                            </div>

                            <div className="border-t pt-6">
                                <h3 className="text-lg font-bold text-primary mb-4">Imagens</h3>
                                <div className="flex flex-col">
                                    <label className="text-primary uppercase font-bold mb-2">
                                        Imagens da Propriedade
                                    </label>
                                    <input
                                        type="file"
                                        accept="image/*"
                                        multiple
                                        onChange={handleImageChange}
                                        className="rounded-3xl mt-1 block w-full bg-primary-light text-black border-none focus:border-none focus:ring-0"
                                    />
                                    {errors.images && (
                                        <span className="text-red-500 text-xs mt-1">{errors.images}</span>
                                    )}
                                    {imagePreviews.length > 0 && (
                                        <div className="mt-4">
                                            <p className="text-sm text-gray-600 mb-2">Pré-visualização (arraste para reordenar):</p>
                                            <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
                                                {imagePreviews.map((preview, index) => (
                                                    <div
                                                        key={index}
                                                        className={`relative transition-all ${
                                                            draggedImageIndex === index ? 'opacity-50' : ''
                                                        } ${dragOverImageIndex === index ? 'ring-2 ring-primary' : ''}`}
                                                        draggable
                                                        onDragStart={(e) => handleImageDragStart(e, index)}
                                                        onDragOver={(e) => handleImageDragOver(e, index)}
                                                        onDragLeave={handleImageDragLeave}
                                                        onDrop={(e) => handleImageDrop(e, index)}
                                                        onDragEnd={handleImageDragEnd}
                                                    >
                                                        <div className="absolute top-2 left-2 bg-primary text-white rounded-full w-6 h-6 flex items-center justify-center text-xs z-10 cursor-move">
                                                            ⋮⋮
                                                        </div>
                                                        <img
                                                            src={preview}
                                                            alt={`Preview ${index + 1}`}
                                                            className="w-full h-32 object-cover rounded cursor-move"
                                                        />
                                                        <button
                                                            type="button"
                                                            onClick={() => handleRemoveImage(index)}
                                                            className="absolute top-2 right-2 bg-red-500 text-white rounded-full w-6 h-6 flex items-center justify-center text-xs hover:bg-red-600 z-10"
                                                        >
                                                            ×
                                                        </button>
                                                    </div>
                                                ))}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            </div>

                            <div className="flex gap-4 justify-end pt-6 border-t">
                                <SecondaryButton
                                    type="button"
                                    onClick={() => router.visit(route("admin.houses.index"))}
                                >
                                    Cancelar
                                </SecondaryButton>
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? "A guardar..." : "Guardar Casa"}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}

