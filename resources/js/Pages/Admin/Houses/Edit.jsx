import { Head, useForm, router, usePage } from "@inertiajs/react";
import { handleToast } from "@/Components/toast";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import SelectInput from "@/Components/SelectInput";
import NumberInput from "@/Components/NumberInput";
import CheckboxInput from "@/Components/CheckboxInput";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import Modal from "@/Components/Modal";
import { useState } from "react";
import { maybeCompressImage, maybeCompressImages } from "@/lib/compressImage";
import { hasHousingManagementAccess } from "@/Utils/permissions";
import { Button } from "@/Components/ui/button";
import { shiftCertificateIndex, ENERGY_CERTIFICATE_RULE, OVERRIDE_LABEL, overrideSummary } from "@/lib/energyCertificate";

export default function HousesEdit({ auth, house, agents, canManageHouses }) {
    const { errors: pageErrors } = usePage().props;
    const { data, setData, put, processing, errors: formErrors, delete: deleteMethod } = useForm({
        title: house.title || "",
        listing_type: house.listing_type || "buy",
        location: house.location || "",
        city: house.city || "",
        district: house.district || "",
        property_type: house.property_type || "",
        price: house.price || "",
        bedrooms: house.bedrooms || "",
        bathrooms: house.bathrooms || "",
        area: house.area || "",
        lot_size: house.lot_size || "",
        year_built: house.year_built || "",
        energy_rating: house.energy_rating || "",
        description: house.description || "",
        location_description: house.location_description || "",
        is_highlighted: house.is_highlighted || false,
        highlight_message: house.highlight_message || "",
        is_active: house.is_active !== undefined ? house.is_active : true,
        agent_id: house.agent_id || "",
        agent_photo: null, // File upload, not URL
        agent_photo_url: house.agent_photo_url || house.agent_photo || "", // Display current photo URL
        agent_name: house.agent_name || "",
        agent_rating: house.agent_rating || "",
        agent_max_rating: house.agent_max_rating || "",
        latitude: house.latitude || "",
        longitude: house.longitude || "",
        images: [],
        deleted_images: [],
        remove_agent_photo: false,
        image_orders: [],
        documents: [],
        document_names: [],
        document_public: [],
        deleted_documents: [],
        document_updates: [],
        private_notes: house.private_notes || "",
    });

    const [imagePreviews, setImagePreviews] = useState([]);
    const [existingImages, setExistingImages] = useState(house.images || []);
    const [draggedImageIndex, setDraggedImageIndex] = useState(null);
    const [dragOverImageIndex, setDragOverImageIndex] = useState(null);
    const [existingDocuments, setExistingDocuments] = useState(house.documents || []);
    const [documentPreviews, setDocumentPreviews] = useState([]);
    // Store document files separately since Inertia useForm might not handle File arrays well
    const [documentFiles, setDocumentFiles] = useState([]);
    const [showRejectModal, setShowRejectModal] = useState(false);
    // LF-1502 — qual documento é o Certificado Energético: um que a casa já
    // tem ({ existing: id }) ou um dos novos ({ newIndex }). E a exceção da
    // gestão, que depois de registada fica (quem e quando).
    const [energyCertificate, setEnergyCertificate] = useState(
        house.energy_certificate_document_id ? { existing: house.energy_certificate_document_id } : null
    );
    const [energyCertificateOverride, setEnergyCertificateOverride] = useState(false);
    const overrideRecorded = overrideSummary(house.energy_certificate_override);

    // LF-100576: the server's HousePolicy decides who approves and rejects.
    const canApproveReject = canManageHouses === true;

    // LF-100348: o servidor ignora o «Propriedade Ativa» de um agente numa casa
    // ainda não aprovada (pôr no ar é a aprovação, e é da gestão).
    const isRealEstateAgent = auth.user?.roles?.some(role => {
        const roleName = typeof role === 'string' ? role : role?.name;
        return roleName === 'RealEstateAgent';
    });
    const agentCannotActivate = isRealEstateAgent && (house.status ?? 'approved') !== 'approved';

    const { data: rejectData, setData: setRejectData, post: rejectPost, processing: rejecting, reset: resetReject } = useForm({
        rejection_reason: '',
    });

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

        // Prepare form data ensuring all required fields are set
        const formData = new FormData();

        // Append all form fields
        if (data.title) formData.append('title', data.title);
        formData.append('listing_type', data.listing_type || house.listing_type || "buy");
        formData.append('location', data.location || house.location || "");
        formData.append('city', data.city || house.city || "");
        if (data.district) formData.append('district', data.district);
        formData.append('property_type', data.property_type || house.property_type || "");
        formData.append('price', data.price || house.price || "");
        formData.append('bedrooms', data.bedrooms || house.bedrooms || "");
        formData.append('bathrooms', data.bathrooms || house.bathrooms || "");
        formData.append('area', data.area || house.area || "");
        if (data.lot_size) formData.append('lot_size', data.lot_size);
        if (data.year_built) formData.append('year_built', data.year_built);
        if (data.energy_rating) formData.append('energy_rating', data.energy_rating);
        if (data.description) formData.append('description', data.description);
        if (data.location_description) formData.append('location_description', data.location_description);
        if (data.private_notes !== undefined) formData.append('private_notes', data.private_notes || '');
        formData.append('is_active', data.is_active ? '1' : '0');
        formData.append('is_highlighted', data.is_highlighted ? '1' : '0');
        if (data.highlight_message) formData.append('highlight_message', data.highlight_message);
        if (data.agent_id) formData.append('agent_id', data.agent_id);
        if (data.agent_name) formData.append('agent_name', data.agent_name);
        if (data.agent_rating) formData.append('agent_rating', data.agent_rating);
        if (data.agent_max_rating) formData.append('agent_max_rating', data.agent_max_rating);
        if (data.latitude) formData.append('latitude', data.latitude);
        if (data.longitude) formData.append('longitude', data.longitude);
        formData.append('remove_agent_photo', data.remove_agent_photo ? '1' : '0');
        formData.append('_method', 'PUT');

        // Append images
        if (data.images && Array.isArray(data.images)) {
            data.images.forEach((image, index) => {
                if (image instanceof File) {
                    formData.append(`images[${index}]`, image);
                }
            });
        }

        // Append deleted images
        if (data.deleted_images && Array.isArray(data.deleted_images)) {
            data.deleted_images.forEach((id) => {
                formData.append('deleted_images[]', id);
            });
        }

        // Append image orders
        if (data.image_orders && Array.isArray(data.image_orders)) {
            data.image_orders.forEach((order, index) => {
                formData.append(`image_orders[${index}][id]`, order.id);
                formData.append(`image_orders[${index}][order]`, order.order);
            });
        }

        if (data.agent_photo) {
            formData.append('agent_photo', data.agent_photo);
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

        // Append deleted documents
        if (data.deleted_documents && Array.isArray(data.deleted_documents)) {
            data.deleted_documents.forEach((id) => {
                formData.append('deleted_documents[]', id);
            });
        }

        // Append document updates
        if (data.document_updates && Array.isArray(data.document_updates)) {
            data.document_updates.forEach((update, index) => {
                formData.append(`document_updates[${index}][id]`, update.id);
                if (update.hasOwnProperty('is_public')) {
                    formData.append(`document_updates[${index}][is_public]`, update.is_public ? '1' : '0');
                }
                if (update.hasOwnProperty('name') && update.name) {
                    formData.append(`document_updates[${index}][name]`, update.name);
                }
            });
        }

        if (energyCertificate?.existing) {
            formData.append('energy_certificate_document_id', String(energyCertificate.existing));
        } else if (energyCertificate && energyCertificate.newIndex !== undefined && energyCertificate.newIndex < documentFiles.length) {
            formData.append('energy_certificate_index', String(energyCertificate.newIndex));
        }
        if (canManageHouses && energyCertificateOverride && !overrideRecorded) {
            formData.append('energy_certificate_override', '1');
        }

        // Use post with _method=PUT for FormData compatibility
        // Laravel doesn't parse FormData body correctly with PUT method
        router.post(route("admin.houses.update", house.id), formData, {
            forceFormData: true,
            preserveState: false,
            preserveScroll: false,
            onSuccess: (page) => {
                // LF-1502 — «gravada, mas fora do ar» chega como aviso do
                // servidor; o «sucesso» aqui contradizia-o.
                if (page?.props?.flash?.warning) return;
                handleToast({
                    message: 'Casa atualizada com sucesso!',
                    type: 'success',
                    description: 'As alterações foram guardadas.'
                });
            },
            onError: (errors) => {
                handleToast({
                    message: 'Erro ao atualizar casa',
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

    const handleDeleteImage = (imageId) => {
        if (confirm("Tem certeza que deseja eliminar esta imagem?")) {
            setExistingImages(existingImages.filter(img => img.id !== imageId));
            setData("deleted_images", [...data.deleted_images, imageId]);
        }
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

        // Also update form data for names and public flags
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

    const handleDeleteDocument = (documentId) => {
        if (confirm("Tem certeza que deseja eliminar este documento?")) {
            setExistingDocuments(existingDocuments.filter(doc => doc.id !== documentId));
            setData("deleted_documents", [...(data.deleted_documents || []), documentId]);
            if (energyCertificate?.existing === documentId) setEnergyCertificate(null);
        }
    };

    const handleRemoveNewDocument = (index) => {
        const newFiles = documentFiles.filter((_, i) => i !== index);
        const newNames = data.document_names.filter((_, i) => i !== index);
        const newPublic = data.document_public.filter((_, i) => i !== index);
        const newPreviews = documentPreviews.filter((_, i) => i !== index);
        setDocumentFiles(newFiles);
        setData("document_names", newNames);
        setData("document_public", newPublic);
        setDocumentPreviews(newPreviews);
        if (energyCertificate && energyCertificate.newIndex !== undefined) {
            const next = shiftCertificateIndex(energyCertificate.newIndex, index);
            setEnergyCertificate(next === null ? null : { newIndex: next });
        }
    };

    const handleNewDocumentNameChange = (index, value) => {
        const newNames = [...(data.document_names || [])];
        newNames[index] = value;
        setData("document_names", newNames);

        const newPreviews = [...documentPreviews];
        newPreviews[index] = { ...newPreviews[index], name: value };
        setDocumentPreviews(newPreviews);
    };

    const handleDocumentPublicChange = (documentId, checked) => {
        const updates = data.document_updates || [];
        const existingIndex = updates.findIndex(u => u.id === documentId);

        if (existingIndex >= 0) {
            updates[existingIndex].is_public = checked;
        } else {
            updates.push({ id: documentId, is_public: checked });
        }

        setData("document_updates", updates);

        // Update local state for immediate UI feedback
        setExistingDocuments(existingDocuments.map(doc =>
            doc.id === documentId ? { ...doc, is_public: checked } : doc
        ));
    };

    const handleDocumentNameChange = (documentId, newName) => {
        const updates = data.document_updates || [];
        const existingIndex = updates.findIndex(u => u.id === documentId);

        if (existingIndex >= 0) {
            updates[existingIndex].name = newName;
        } else {
            updates.push({ id: documentId, name: newName });
        }

        setData("document_updates", updates);

        // Update local state for immediate UI feedback
        setExistingDocuments(existingDocuments.map(doc =>
            doc.id === documentId ? { ...doc, name: newName } : doc
        ));
    };

    const handleNewDocumentPublicChange = (index, checked) => {
        const newPublic = [...(data.document_public || [])];
        newPublic[index] = checked;
        setData("document_public", newPublic);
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

        // Only allow reordering existing images for now
        if (draggedImageIndex >= existingImages.length || dropIndex >= existingImages.length) {
            setDraggedImageIndex(null);
            setDragOverImageIndex(null);
            return;
        }

        const newImages = [...existingImages];
        const draggedItem = newImages[draggedImageIndex];
        newImages.splice(draggedImageIndex, 1);
        newImages.splice(dropIndex, 0, draggedItem);

        // Update order
        const updatedImages = newImages.map((img, index) => ({
            ...img,
            order: index,
        }));

        setExistingImages(updatedImages);

        // Update order in form data for backend
        const imageOrders = updatedImages.map(img => ({ id: img.id, order: img.order }));
        setData("image_orders", imageOrders);

        setDraggedImageIndex(null);
        setDragOverImageIndex(null);
    };

    const handleImageDragEnd = () => {
        setDraggedImageIndex(null);
        setDragOverImageIndex(null);
    };

    const handleApprove = () => {
        if (confirm('Tem certeza que deseja aprovar esta casa?')) {
            router.post(route('admin.houses.approve', house.id), {}, {
                preserveScroll: false,
                onSuccess: () => {
                    handleToast({
                        message: 'Casa aprovada com sucesso!',
                        type: 'success',
                        description: 'A casa foi aprovada e está agora ativa.'
                    });
                },
            });
        }
    };

    const handleReject = () => {
        setShowRejectModal(true);
    };

    const submitReject = (e) => {
        e.preventDefault();
        rejectPost(route('admin.houses.reject', house.id), {
            onSuccess: () => {
                setShowRejectModal(false);
                resetReject();
                handleToast({
                    message: 'Casa rejeitada',
                    type: 'info',
                    description: 'A casa foi rejeitada e o agente foi notificado.'
                });
            },
        });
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

    const formatFieldName = (field) => {
        const fieldNames = {
            // Basic Information
            'title': 'Título',
            'listing_type': 'Tipo de Anúncio',
            'location': 'Localização',
            'city': 'Cidade',
            'district': 'Distrito/Bairro',
            'property_type': 'Tipologia',

            // Property Details
            'price': 'Preço',
            'bedrooms': 'Quartos',
            'bathrooms': 'Casas de Banho',
            'area': 'Área',
            'lot_size': 'Área do Terreno',
            'year_built': 'Ano de Construção',
            'energy_rating': 'Certificado Energético',

            // Descriptions
            'description': 'Descrição',
            'location_description': 'Descrição da Localização',

            // Highlight & Status
            'is_highlighted': 'Destaque',
            'highlight_message': 'Mensagem de Destaque',
            'is_active': 'Estado Ativo',
            'status': 'Estado',

            // Agent Information
            'agent_id': 'Agente',
            'agent_name': 'Nome do Agente',
            'agent_photo': 'Foto do Agente',
            'agent_rating': 'Avaliação do Agente',
            'agent_max_rating': 'Avaliação Máxima',

            // Location Coordinates
            'latitude': 'Latitude',
            'longitude': 'Longitude',

            // Notes & Changes
            'private_notes': 'Notas Privadas',
            'pending_changes': 'Alterações Pendentes',
            'rejection_reason': 'Motivo da Rejeição',
        };

        // If field name not found, convert snake_case to Title Case with proper spacing
        if (!fieldNames[field]) {
            return field
                .split('_')
                .map(word => word.charAt(0).toUpperCase() + word.slice(1))
                .join(' ');
        }
        return fieldNames[field];
    };

    const formatFieldValue = (value, field) => {
        if (value === null || value === undefined || value === 'null') {
            return 'Não definido';
        }

        // Handle string "1" and "0" as booleans for certain fields
        if (field === 'is_highlighted' || field === 'is_active') {
            if (value === '1' || value === 1 || value === true) return 'Sim';
            if (value === '0' || value === 0 || value === false) return 'Não';
        }

        if (typeof value === 'boolean') {
            return value ? 'Sim' : 'Não';
        }

        if (typeof value === 'string' && value === '') {
            return 'Vazio';
        }

        // Format status values
        if (field === 'status') {
            const statusMap = {
                'pending': 'Pendente',
                'pending_changes': 'Alterações Pendentes',
                'approved': 'Aprovada',
                'rejected': 'Rejeitada',
            };
            return statusMap[value] || value;
        }

        // Format listing_type
        if (field === 'listing_type') {
            if (value === 'buy') return 'Para Comprar';
            if (value === 'rent') return 'Para Arrendar';
        }

        // Format price with currency
        if (field === 'price') {
            const numValue = typeof value === 'number' ? value : parseFloat(value);
            if (!isNaN(numValue)) {
                return `${numValue.toLocaleString('pt-PT')}€`;
            }
        }

        // Format area and lot_size with units
        if (field === 'area' || field === 'lot_size') {
            const numValue = typeof value === 'number' ? value : parseFloat(value);
            if (!isNaN(numValue)) {
                return `${numValue.toLocaleString('pt-PT')} m²`;
            }
        }

        if (typeof value === 'number') {
            return value.toString();
        }

        return value;
    };

    const formatPendingChange = (field, change) => {
        const fieldName = formatFieldName(field);
        const oldValue = change.old !== undefined ? formatFieldValue(change.old, field) : 'Não definido';
        const newValue = change.new !== undefined ? formatFieldValue(change.new, field) : 'Não definido';

        // Special handling for listing_type
        if (field === 'listing_type') {
            const oldFormatted = change.old === 'buy' ? 'Para Comprar' : change.old === 'rent' ? 'Para Arrendar' : oldValue;
            const newFormatted = change.new === 'buy' ? 'Para Comprar' : change.new === 'rent' ? 'Para Arrendar' : newValue;
            return `${fieldName}: ${oldFormatted} → ${newFormatted}`;
        }

        return `${fieldName}: ${oldValue} → ${newValue}`;
    };

    return (
        <>
            <Head title="Editar Casa" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Editar Casa
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-4xl mx-auto sm:px-6 lg:px-8">
                        {/* Status and Pending Changes Display */}
                        {(house.status || house.pending_changes) && (
                            <div className="bg-white rounded-lg shadow-sm p-6 mb-6">
                                <h3 className="text-lg font-bold text-primary mb-4">Estado da Casa</h3>
                                {house.status && (
                                    <div className="mb-4">
                                        <span className={`px-3 py-1 rounded-full text-sm font-semibold ${
                                            house.status === 'pending' ? 'bg-yellow-100 text-yellow-800' :
                                            house.status === 'pending_changes' ? 'bg-orange-100 text-orange-800' :
                                            house.status === 'approved' ? 'bg-green-100 text-green-800' :
                                            house.status === 'rejected' ? 'bg-red-100 text-red-800' :
                                            'bg-neutral-50 text-neutral-900'
                                        }`}>
                                            {house.status === 'pending' ? 'Pendente de Aprovação' :
                                             house.status === 'pending_changes' ? 'Alterações Pendentes' :
                                             house.status === 'approved' ? 'Aprovada' :
                                             house.status === 'rejected' ? 'Rejeitada' : house.status}
                                        </span>
                                    </div>
                                )}
                                {house.rejection_reason && (
                                    <div className="mb-4 p-3 bg-red-50 border border-red-200 rounded-lg">
                                        <p className="text-sm font-semibold text-red-800 mb-1">Motivo da Rejeição:</p>
                                        <p className="text-sm text-red-700">{house.rejection_reason}</p>
                                    </div>
                                )}
                                {house.pending_changes && (
                                    <div className="mb-4 p-3 bg-orange-50 border border-orange-200 rounded-lg">
                                        <p className="text-sm font-semibold text-orange-800 mb-2">Alterações Pendentes:</p>
                                        <ul className="text-sm text-orange-700 list-disc list-inside space-y-1">
                                            {Object.keys(house.pending_changes).map((field) => {
                                                const change = house.pending_changes[field];
                                                return (
                                                    <li key={field}>
                                                        {formatPendingChange(field, change)}
                                                    </li>
                                                );
                                            })}
                                        </ul>
                                    </div>
                                )}
                                {/* Approve/reject: whoever HousePolicy lets manage (LF-100576) */}
                                {canApproveReject && (house.status === 'pending' || house.status === 'pending_changes') && (
                                    <div className="mt-4 pt-4 border-t border-neutral-100">
                                        <p className="text-sm font-semibold text-neutral-800 mb-3">Ações:</p>
                                        <div className="flex gap-3">
                                            <Button variant="primary"
                                                type="button"
                                                onClick={handleApprove}
                                            >
                                                Aprovar
                                            </Button>
                                            <Button variant="danger"
                                                type="button"
                                                onClick={handleReject}
                                            >
                                                Rejeitar
                                            </Button>
                                        </div>
                                    </div>
                                )}
                            </div>
                        )}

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

                            {/* Private Notes - Only visible to agent and managers */}
                            {(hasHousingManagementAccess(auth.user) || (house.agent_id && auth.user?.id === house.agent_id)) && (
                                <div className="border-t pt-6">
                                    <h3 className="text-lg font-bold text-primary mb-4">Notas Privadas</h3>
                                    <p className="text-sm text-neutral-700 mb-4">
                                        Estas notas são visíveis apenas para si e para os gestores. Use-as para comunicar alterações necessárias ou informações importantes.
                                    </p>
                                    <TextAreaInput
                                        title="Notas Privadas"
                                        value={data.private_notes}
                                        onChange={(e) => setData("private_notes", e.target.value)}
                                        errorMessage={errors.private_notes}
                                        optional
                                        rows={5}
                                    />
                                </div>
                            )}

                            <div className="border-t pt-6">
                                <h3 className="text-lg font-bold text-primary mb-4">Estado</h3>
                                <div className="space-y-4">
                                    {agentCannotActivate ? (
                                        <p className="text-sm text-neutral-700">
                                            A casa fica ativa quando um gestor a aprovar.
                                        </p>
                                    ) : (
                                        <>
                                            <CheckboxInput
                                                name="Propriedade Ativa"
                                                checked={data.is_active}
                                                onChange={(e) => setData("is_active", e.target.checked)}
                                            />
                                            <p className="text-sm text-neutral-700">
                                                Propriedades inativas não serão exibidas no site público.
                                            </p>
                                        </>
                                    )}
                                    {!house.has_energy_certificate && !overrideRecorded && (
                                        <p className="text-sm text-neutral-700">{ENERGY_CERTIFICATE_RULE}</p>
                                    )}
                                    {overrideRecorded && (
                                        <p className="text-sm text-neutral-700">{overrideRecorded}</p>
                                    )}
                                    {canManageHouses && !overrideRecorded && !house.has_energy_certificate && (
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

                                {((data.agent_photo_url && data.agent_photo_url !== "") && !data.agent_photo && !data.remove_agent_photo) && (
                                    <div className="mb-4">
                                        <p className="text-sm text-neutral-700 mb-2">Foto Existente:</p>
                                        <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
                                            <div className="relative">
                                                <img
                                                    src={data.agent_photo_url}
                                                    alt="Agent"
                                                    className="w-full h-32 object-cover rounded-lg"
                                                />
                                                <button
                                                    type="button"
                                                    onClick={(e) => {
                                                        e.preventDefault();
                                                        e.stopPropagation();
                                                        if (confirm("Tem certeza que deseja remover a foto do agente? Será utilizada a foto do perfil do utilizador.")) {
                                                            setData("agent_photo_url", "");
                                                            setData("remove_agent_photo", true);
                                                        }
                                                    }}
                                                    className="absolute top-2 right-2 bg-red-500 text-white rounded-full w-6 h-6 flex items-center justify-center text-xs hover:bg-red-600 z-10"
                                                >
                                                    ×
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                )}

                                <div className="flex flex-col">
                                    <label className="text-primary uppercase font-bold mb-2">
                                        {(data.agent_photo_url && data.agent_photo_url !== "" && !data.remove_agent_photo) ? "Alterar Foto" : "Adicionar Foto"}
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
                                                    setData("remove_agent_photo", false);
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
                                                setData("remove_agent_photo", false);
                                            }
                                        }}
                                        className="rounded-full mt-1 block w-full bg-primary-light text-black border-none focus:border-none focus:ring-0"
                                    />
                                    {errors.agent_photo && (
                                        <span className="text-red-500 text-xs mt-1">{errors.agent_photo}</span>
                                    )}
                                    {data.agent_photo && (
                                        <div className="mt-4">
                                            <p className="text-sm text-neutral-700 mb-2">Nova Foto:</p>
                                            <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
                                                <div className="relative">
                                                    <img
                                                        src={URL.createObjectURL(data.agent_photo)}
                                                        alt="Agent preview"
                                                        className="w-full h-32 object-cover rounded-lg"
                                                    />
                                                    <button
                                                        type="button"
                                                        onClick={() => {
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

                                {existingImages.length > 0 && (
                                    <div className="mb-4">
                                        <p className="text-sm text-neutral-700 mb-2">Imagens Existentes (arraste para reordenar):</p>
                                        <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
                                            {existingImages.map((image, index) => (
                                                <div
                                                    key={image.id}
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
                                                        src={image.image_path}
                                                        alt={`Imagem ${image.order + 1}`}
                                                        className="w-full h-32 object-cover rounded-lg cursor-move"
                                                    />
                                                    <button
                                                        type="button"
                                                        onClick={() => handleDeleteImage(image.id)}
                                                        className="absolute top-2 right-2 bg-red-500 text-white rounded-full w-6 h-6 flex items-center justify-center text-xs hover:bg-red-600 z-10"
                                                    >
                                                        ×
                                                    </button>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                <div className="flex flex-col">
                                    <label className="text-primary uppercase font-bold mb-2">
                                        Adicionar Novas Imagens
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
                                            <p className="text-sm text-neutral-700 mb-2">Novas Imagens:</p>
                                            <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
                                                {imagePreviews.map((preview, index) => (
                                                    <div key={index} className="relative">
                                                        <img
                                                            src={preview}
                                                            alt={`Preview ${index + 1}`}
                                                            className="w-full h-32 object-cover rounded-lg"
                                                        />
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                const newFiles = data.images.filter((_, i) => i !== index);
                                                                const newPreviews = imagePreviews.filter((_, i) => i !== index);
                                                                setData("images", newFiles);
                                                                setImagePreviews(newPreviews);
                                                            }}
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

                                {existingDocuments.length > 0 && (
                                    <div className="mb-4">
                                        <p className="text-sm text-neutral-700 mb-2">Documentos Existentes:</p>
                                        <div className="space-y-3">
                                            {existingDocuments.map((document) => (
                                                <div key={document.id} className="border border-neutral-100 rounded-lg p-4 bg-neutral-50">
                                                    <div className="flex items-start justify-between gap-4">
                                                        <div className="flex-1">
                                                            <TextInput
                                                                title="Nome do Documento"
                                                                value={document.name}
                                                                onChange={(e) => handleDocumentNameChange(document.id, e.target.value)}
                                                                className="mb-2"
                                                            />
                                                            <p className="text-xs text-neutral-600 mt-1">
                                                                {(document.size / 1024).toFixed(2)} KB
                                                            </p>
                                                            <a
                                                                href={route('documents.view', document.id)}
                                                                target="_blank"
                                                                rel="noopener noreferrer"
                                                                className="text-primary hover:text-accent-ink text-sm mt-2 inline-block"
                                                            >
                                                                Ver documento
                                                            </a>
                                                        </div>
                                                        <div className="flex items-center gap-4">
                                                            <CheckboxInput
                                                                name="Público"
                                                                checked={document.is_public}
                                                                onChange={(e) => handleDocumentPublicChange(document.id, e.target.checked)}
                                                            />
                                                            <CheckboxInput
                                                                name="Certificado Energético"
                                                                checked={energyCertificate?.existing === document.id}
                                                                onChange={(e) => setEnergyCertificate(e.target.checked ? { existing: document.id } : null)}
                                                            />
                                                            <button
                                                                type="button"
                                                                onClick={() => handleDeleteDocument(document.id)}
                                                                className="bg-red-500 text-white rounded-full w-8 h-8 flex items-center justify-center text-sm hover:bg-red-600"
                                                            >
                                                                ×
                                                            </button>
                                                        </div>
                                                    </div>
                                                    <p className="text-xs text-neutral-700 mt-2">
                                                        {document.is_public
                                                            ? "Este documento será visível no site público"
                                                            : "Este documento será privado (apenas visível no backoffice)"}
                                                    </p>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                <div className="flex flex-col">
                                    <label className="text-primary uppercase font-bold mb-2">
                                        Adicionar Novos Documentos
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
                                                                onChange={(e) => handleNewDocumentNameChange(index, e.target.value)}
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
                                                                onChange={(e) => handleNewDocumentPublicChange(index, e.target.checked)}
                                                            />
                                                            <CheckboxInput
                                                                name="Certificado Energético"
                                                                checked={energyCertificate?.newIndex === index}
                                                                onChange={(e) => setEnergyCertificate(e.target.checked ? { newIndex: index } : null)}
                                                            />
                                                            <button
                                                                type="button"
                                                                onClick={() => handleRemoveNewDocument(index)}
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
                                    {processing ? "A guardar..." : "Guardar Alterações"}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </AuthenticatedLayout>

            {/* Reject Modal — Modal partilhado (LF-100369 B4); Esc e clique fora = Cancelar */}
            <Modal
                show={showRejectModal}
                onClose={() => {
                    setShowRejectModal(false);
                    resetReject();
                }}
                maxWidth="sm"
                closeable={!rejecting}
                labelledBy="reject-house-title"
                panelClassName="mb-0 p-6"
            >
                            <h3 id="reject-house-title" className="text-lg font-bold text-primary mb-4">Rejeitar Casa</h3>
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

