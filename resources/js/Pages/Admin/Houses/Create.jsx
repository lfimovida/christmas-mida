import { Head, Link, useForm, router, usePage } from "@inertiajs/react";
import { handleToast } from "@/Components/toast";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import SelectInput from "@/Components/SelectInput";
import NumberInput from "@/Components/NumberInput";
import CheckboxInput from "@/Components/CheckboxInput";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import { useState, useEffect } from "react";
import { maybeCompressImage, maybeCompressImages } from "@/lib/compressImage";
import { shiftCertificateIndex, ENERGY_CERTIFICATE_RULE, OVERRIDE_LABEL } from "@/lib/energyCertificate";

export default function HousesCreate({ auth, agents, canManageHouses = false }) {
    const { errors: pageErrors } = usePage().props;
    const { data, setData, post, processing, errors: formErrors } = useForm({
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
        agent_max_rating: "",
        latitude: "",
        longitude: "",
        images: [],
        document_names: [],
        document_public: [],
    });

    const [imagePreviews, setImagePreviews] = useState([]);
    const [agentPhotoPreview, setAgentPhotoPreview] = useState(null);
    const [draggedImageIndex, setDraggedImageIndex] = useState(null);
    const [dragOverImageIndex, setDragOverImageIndex] = useState(null);
    const [documentPreviews, setDocumentPreviews] = useState([]);
    // Store document files separately since Inertia useForm might not handle File arrays well
    const [documentFiles, setDocumentFiles] = useState([]);
    // LF-1502 — qual dos documentos novos é o Certificado Energético, e a
    // exceção da gestão (o servidor só a aceita a quem gere imóveis).
    const [energyCertificateIndex, setEnergyCertificateIndex] = useState(null);
    const [energyCertificateOverride, setEnergyCertificateOverride] = useState(false);

    // Merge errors from page props and form errors (pageErrors take precedence)
    const rawErrors = { ...formErrors, ...(pageErrors || {}) };

    // Process errors to remove field names from messages for display
    const errors = Object.entries(rawErrors).reduce((acc, [field, messages]) => {
        const message = Array.isArray(messages) ? messages[0] : messages;
        // Remove quoted field name from Laravel error messages
        // Pattern: "O campo \"field name\" ..." -> "O campo ..."
        const cleanedMessage = message.replace(/O campo\s+"[^"]+"\s+/g, 'O campo ');
        acc[field] = cleanedMessage;
        return acc;
    }, {});

    const submit = (e) => {
        e.preventDefault();

        // Create FormData manually to avoid circular reference issues with file arrays
        const formData = new FormData();

        // Append all form fields
        if (data.title) formData.append('title', data.title);
        formData.append('listing_type', data.listing_type || 'buy');
        formData.append('location', data.location || '');
        formData.append('city', data.city || '');
        if (data.district) formData.append('district', data.district);
        formData.append('property_type', data.property_type || '');
        formData.append('price', data.price || '');
        formData.append('bedrooms', data.bedrooms || '');
        formData.append('bathrooms', data.bathrooms || '');
        formData.append('area', data.area || '');
        if (data.lot_size) formData.append('lot_size', data.lot_size);
        if (data.year_built) formData.append('year_built', data.year_built);
        if (data.energy_rating) formData.append('energy_rating', data.energy_rating);
        if (data.description) formData.append('description', data.description);
        if (data.location_description) formData.append('location_description', data.location_description);
        formData.append('is_active', data.is_active ? '1' : '0');
        formData.append('is_highlighted', data.is_highlighted ? '1' : '0');
        if (data.highlight_message) formData.append('highlight_message', data.highlight_message);
        // Always append agent_id if it's set (required for MarketingDirector/RealEstateManager)
        if (data.agent_id && data.agent_id !== "") {
            formData.append('agent_id', data.agent_id);
        }
        if (data.agent_name) formData.append('agent_name', data.agent_name);
        if (data.agent_rating) formData.append('agent_rating', data.agent_rating);
        if (data.agent_max_rating) formData.append('agent_max_rating', data.agent_max_rating);
        if (data.latitude) formData.append('latitude', data.latitude);
        if (data.longitude) formData.append('longitude', data.longitude);

        if (data.agent_photo) {
            formData.append('agent_photo', data.agent_photo);
        }

        // Append images array
        if (data.images && Array.isArray(data.images)) {
            data.images.forEach((image, index) => {
                if (image instanceof File) {
                    formData.append(`images[${index}]`, image);
                }
            });
        }

        // Append documents - use documentFiles state instead of data.documents
        if (documentFiles && Array.isArray(documentFiles) && documentFiles.length > 0) {
            documentFiles.forEach((document, index) => {
                if (document instanceof File) {
                    formData.append(`documents[${index}]`, document);
                    if (data.document_names && data.document_names[index]) {
                        formData.append(`document_names[${index}]`, data.document_names[index]);
                    }
                    formData.append(`document_public[${index}]`, data.document_public && data.document_public[index] ? '1' : '0');
                }
            });
        }

        if (energyCertificateIndex !== null && energyCertificateIndex < documentFiles.length) {
            formData.append('energy_certificate_index', String(energyCertificateIndex));
        }
        if (canManageHouses && energyCertificateOverride) {
            formData.append('energy_certificate_override', '1');
        }

        // Use router.post instead of useForm's post method to avoid circular reference issues
        router.post(route("admin.houses.store"), formData, {
            forceFormData: true,
            preserveScroll: false,
            onSuccess: (page) => {
                // LF-1502 — «criada, mas fora do ar» chega como aviso do servidor.
                if (page?.props?.flash?.warning) return;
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

    const handleImageChange = async (e) => {
        let newFiles = Array.from(e.target.files || []);
        if (newFiles.length === 0) return;

        let compressedFiles;
        try {
            compressedFiles = await maybeCompressImages(newFiles);
        } catch (err) {
            if (err?.imageTooLarge) {
                handleToast({
                    message: 'Imagem demasiado grande',
                    type: 'error',
                    description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
                });
                e.target.value = '';
                return;
            }
            compressedFiles = newFiles;
        }

        // Append new files to existing ones
        const currentFiles = data.images || [];
        const allFiles = [...currentFiles, ...compressedFiles];
        setData("images", allFiles);

        // Create previews for new files and append to existing previews
        const currentPreviews = imagePreviews || [];
        const newPreviews = compressedFiles.map(file => URL.createObjectURL(file));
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

    const handleDocumentChange = async (e) => {
        let newFiles = Array.from(e.target.files || []);
        if (newFiles.length === 0) return;

        // Validate file sizes (16MB max) for non-image files only.
        // Images are compressed before upload so any size is acceptable here.
        const maxSize = 16 * 1024 * 1024; // 16MB in bytes
        const invalidFiles = newFiles.filter(file => !file.type.startsWith('image/') && file.size > maxSize);

        if (invalidFiles.length > 0) {
            const fileNames = invalidFiles.map(f => f.name).join(', ');
            handleToast({
                message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
                type: 'error',
            });
            // Only process valid non-image files + all images
            newFiles = newFiles.filter(file => file.type.startsWith('image/') || file.size <= maxSize);
            if (newFiles.length === 0) {
                e.target.value = '';
                return;
            }
        }

        let processedFiles;
        try {
            processedFiles = await maybeCompressImages(newFiles);
        } catch (err) {
            if (err?.imageTooLarge) {
                handleToast({
                    message: 'Imagem demasiado grande',
                    type: 'error',
                    description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
                });
                e.target.value = '';
                return;
            }
            processedFiles = newFiles;
        }

        // Store files in separate state
        const currentFiles = documentFiles || [];
        const allFiles = [...currentFiles, ...processedFiles];
        setDocumentFiles(allFiles);

        const currentNames = data.document_names || [];
        const newNames = processedFiles.map(file => file.name);
        const allNames = [...currentNames, ...newNames];
        setData("document_names", allNames);

        const currentPublic = data.document_public || [];
        const newPublic = processedFiles.map(() => false);
        const allPublic = [...currentPublic, ...newPublic];
        setData("document_public", allPublic);

        const currentPreviews = documentPreviews || [];
        const newPreviews = processedFiles.map(file => ({
            name: file.name,
            size: file.size,
        }));
        const allPreviews = [...currentPreviews, ...newPreviews];
        setDocumentPreviews(allPreviews);

        e.target.value = '';
    };

    const handleRemoveDocument = (index) => {
        const newFiles = documentFiles.filter((_, i) => i !== index);
        const newNames = data.document_names.filter((_, i) => i !== index);
        const newPublic = data.document_public.filter((_, i) => i !== index);
        const newPreviews = documentPreviews.filter((_, i) => i !== index);
        setDocumentFiles(newFiles);
        setData("document_names", newNames);
        setData("document_public", newPublic);
        setDocumentPreviews(newPreviews);
        setEnergyCertificateIndex(shiftCertificateIndex(energyCertificateIndex, index));
    };

    const handleDocumentNameChange = (index, value) => {
        const newNames = [...(data.document_names || [])];
        newNames[index] = value;
        setData("document_names", newNames);

        const newPreviews = [...documentPreviews];
        newPreviews[index] = { ...newPreviews[index], name: value };
        setDocumentPreviews(newPreviews);
    };

    const handleDocumentPublicChange = (index, checked) => {
        const newPublic = [...(data.document_public || [])];
        newPublic[index] = checked;
        setData("document_public", newPublic);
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

    const agentOptions = agents.map((agent) => ({
        id: agent.id,
        name: `${agent.name} (${agent.email})`,
    }));

    // Check if user is RealEstateAgent
    const isRealEstateAgent = auth.user?.roles?.some(role => {
        const roleName = typeof role === 'string' ? role : role?.name;
        return roleName === 'RealEstateAgent';
    });

    // Set default agent_id to first agent if available and user is not RealEstateAgent
    useEffect(() => {
        const shouldSetDefault = !isRealEstateAgent &&
                                 agents &&
                                 agents.length > 0 &&
                                 (!data.agent_id || data.agent_id === "");

        if (shouldSetDefault) {
            setData("agent_id", agents[0].id.toString());
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [agents, isRealEstateAgent]); // Run when agents or user role changes

    return (
        <>
            <Head title="Criar Casa" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Criar Nova Casa
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-4xl mx-auto sm:px-6 lg:px-8">
                        <div className="mb-6">
                            <Link href={route("admin.houses.index")}>
                                <button className="text-primary hover:text-accent-ink font-medium flex items-center gap-2">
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
                                    onChange={(e) => setData("listing_type", e.target.value)}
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
                                onChange={(e) => setData("energy_rating", e.target.value)}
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
                                    <p className="text-sm text-neutral-700">
                                        Propriedades inativas não serão exibidas no site público.
                                    </p>
                                    <p className="text-sm text-neutral-700">{ENERGY_CERTIFICATE_RULE}</p>
                                    {canManageHouses && (
                                        <CheckboxInput
                                            name={OVERRIDE_LABEL}
                                            checked={energyCertificateOverride}
                                            onChange={(e) => setEnergyCertificateOverride(e.target.checked)}
                                        />
                                    )}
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
                                    <p className="text-sm text-neutral-700">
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

                            {/* Hide Agente field for RealEstateAgent - it's always assigned to them */}
                            {!(auth.user?.roles?.some(role => {
                                const roleName = typeof role === 'string' ? role : role?.name;
                                return roleName === 'RealEstateAgent';
                            })) && (
                                <>
                                <div className="border-t pt-6">
                                    <h3 className="text-lg font-bold text-primary mb-4">Agente</h3>
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                        <SelectInput
                                            title="Agente"
                                            options={agentOptions}
                                            value={data.agent_id}
                                            onChange={(e) => setData("agent_id", e.target.value)}
                                            errorMessage={errors.agent_id}
                                        />

                                    <TextInput
                                        title="Nome do Agente (Opcional)"
                                        value={data.agent_name}
                                        onChange={(e) => setData("agent_name", e.target.value)}
                                        errorMessage={errors.agent_name}
                                        optional
                                    />
                                </div>

                                <div className="grid grid-cols-1 md:grid-cols-2 gap-6 mt-4">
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
                                <h3 className="text-lg font-bold text-primary mb-4">Foto do Agente (Opcional)</h3>
                                <p className="text-sm text-neutral-700 mb-4">
                                    Se não for adicionada uma foto, será utilizada automaticamente a foto do perfil do utilizador selecionado.
                                </p>

                                <div className="flex flex-col">
                                    <label className="text-primary uppercase font-bold mb-2">
                                        Adicionar Foto
                                    </label>
                                    <input
                                        type="file"
                                        name="agent_photo"
                                        accept=".jpg,.jpeg,.png,.webp"
                                        onChange={async (e) => {
                                            const file = e.target.files[0] || null;
                                            if (file) {
                                                try {
                                                    const compressed = await maybeCompressImage(file);
                                                    setData("agent_photo", compressed);
                                                    setAgentPhotoPreview(URL.createObjectURL(compressed));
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
                                            } else {
                                                setData("agent_photo", null);
                                                setAgentPhotoPreview(null);
                                            }
                                        }}
                                        className="rounded-full mt-1 block w-full bg-primary-light text-black border-none focus:border-none focus:ring-0"
                                    />
                                    {errors.agent_photo && (
                                        <span className="text-red-500 text-xs mt-1">{errors.agent_photo}</span>
                                    )}
                                    {agentPhotoPreview && (
                                        <div className="mt-4">
                                            <p className="text-sm text-neutral-700 mb-2">Nova Foto:</p>
                                            <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
                                                <div className="relative">
                                                    <img
                                                        src={agentPhotoPreview}
                                                        alt="Agent preview"
                                                        className="w-full h-32 object-cover rounded-lg"
                                                    />
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setAgentPhotoPreview(null);
                                                            setData("agent_photo", null);
                                                        }}
                                                        className="absolute top-2 right-2 bg-red-500 text-white rounded-full w-6 h-6 flex items-center justify-center text-xs hover:bg-red-600 z-10"
                                                    >
                                                        ×
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            </div>
                                </>
                            )}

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
                                        accept=".jpg,.jpeg,.png,.webp"
                                        multiple
                                        onChange={handleImageChange}
                                        className="rounded-full mt-1 block w-full bg-primary-light text-black border-none focus:border-none focus:ring-0"
                                    />
                                    {errors.images && (
                                        <span className="text-red-500 text-xs mt-1">{errors.images}</span>
                                    )}
                                    {imagePreviews.length > 0 && (
                                        <div className="mt-4">
                                            <p className="text-sm text-neutral-700 mb-2">Pré-visualização (arraste para reordenar):</p>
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
                                                            className="w-full h-32 object-cover rounded-lg cursor-move"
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

                            <div className="border-t pt-6">
                                <h3 className="text-lg font-bold text-primary mb-4">Documentos</h3>
                                <div className="flex flex-col">
                                    <label className="text-primary uppercase font-bold mb-2">
                                        Documentos da Propriedade
                                    </label>
                                    <input
                                        type="file"
                                        accept=".pdf,.doc,.docx,.jpg,.jpeg,.png"
                                        multiple
                                        onChange={handleDocumentChange}
                                        className="rounded-full mt-1 block w-full bg-primary-light text-black border-none focus:border-none focus:ring-0"
                                    />
                                    <p className="text-xs text-neutral-700 mt-2">
                                        Formatos aceites: PDF, DOC, DOCX, JPG, JPEG, PNG
                                    </p>
                                    {errors.documents && (
                                        <span className="text-red-500 text-xs mt-1">{errors.documents}</span>
                                    )}
                                    {documentPreviews.length > 0 && (
                                        <div className="mt-4 space-y-3">
                                            {documentPreviews.map((preview, index) => (
                                                <div key={index} className="border border-neutral-100 rounded-lg p-4 bg-neutral-50">
                                                    <div className="flex items-start justify-between gap-4">
                                                        <div className="flex-1">
                                                            <TextInput
                                                                title="Nome do Documento"
                                                                value={data.document_names && data.document_names[index] ? data.document_names[index] : preview.name}
                                                                onChange={(e) => handleDocumentNameChange(index, e.target.value)}
                                                                placeholder={preview.name}
                                                            />
                                                            <p className="text-xs text-neutral-600 mt-1">
                                                                {(preview.size / 1024).toFixed(2)} KB
                                                            </p>
                                                        </div>
                                                        <div className="flex items-center gap-4">
                                                            <CheckboxInput
                                                                name="Público"
                                                                checked={data.document_public && data.document_public[index] ? true : false}
                                                                onChange={(e) => handleDocumentPublicChange(index, e.target.checked)}
                                                            />
                                                            <CheckboxInput
                                                                name="Certificado Energético"
                                                                checked={energyCertificateIndex === index}
                                                                onChange={(e) => setEnergyCertificateIndex(e.target.checked ? index : null)}
                                                            />
                                                            <button
                                                                type="button"
                                                                onClick={() => handleRemoveDocument(index)}
                                                                className="bg-red-500 text-white rounded-full w-8 h-8 flex items-center justify-center text-sm hover:bg-red-600"
                                                            >
                                                                ×
                                                            </button>
                                                        </div>
                                                    </div>
                                                    <p className="text-xs text-neutral-700 mt-2">
                                                        {data.document_public && data.document_public[index]
                                                            ? "Este documento será visível no site público"
                                                            : "Este documento será privado (apenas visível no backoffice)"}
                                                    </p>
                                                </div>
                                            ))}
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

