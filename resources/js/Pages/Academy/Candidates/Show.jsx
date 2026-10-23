import React, { useState, useEffect } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import TextInput from '@/Components/TextInput';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import SelectInput from '@/Components/SelectInput';
import Modal from '@/Components/Modal';
import { MdOutlineFileUpload, MdClose, MdCheckCircle, MdDelete } from 'react-icons/md';
import { handleToast } from '@/Components/toast';
import { maybeCompressImage } from '@/lib/compressImage';
import { isValidPhoneNumber } from 'libphonenumber-js';
import PhoneInput from '@/Components/PhoneInput';
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

const DOCUMENT_TYPES = [
    { key: 'cc_frente', label: 'CC Frente', required: true },
    { key: 'cc_verso', label: 'CC Verso', required: true },
    { key: 'certidao_criminal', label: 'Certidão Criminal', required: true },
    { key: 'certidao_habilitacoes', label: 'Certidão de Habilitações', required: true },
    { key: 'foto_3x4', label: 'Foto 3x4', required: true },
    { key: 'comprovativo_iban', label: 'Comprovativo IBAN', required: true },
    { key: 'contrato', label: 'Contrato Assinado', required: true },
    { key: 'comprovativo_pagamento', label: 'Comprovativo Pagamento', required: true },
];

const RECRUITMENT_STAGE_LABELS = {
    novo: 'Novo',
    entrevista: 'Entrevista',
    documentacao: 'Documentação',
    pronto: 'Pronto',
};

export default function Show({ auth, candidate, notes: initialNotes = [], teamDirectors = [], juniorDistrictDirectors = [], coordinators = [], allUsers = [], isAdmin = false, isReadOnly = false, recruitmentStage = null, recruitmentStages = [], canAdvanceStage = false, allowedTargetRoles = [], canViewDocuments = false }) {
    const [isEditing, setIsEditing] = useState(false);
    const [uploadingDoc, setUploadingDoc] = useState(null);
    const [uploadProgress, setUploadProgress] = useState({});
    const [notes, setNotes] = useState(initialNotes || []);
    const [newNote, setNewNote] = useState("");
    const [isSavingNote, setIsSavingNote] = useState(false);
    const [validationErrors, setValidationErrors] = useState({});
    // Confirmation modal state (replaces native confirm()): { title, message, confirmText, danger, onConfirm }
    const [confirmState, setConfirmState] = useState(null);

    // Update notes when initialNotes changes (after reload)
    useEffect(() => {
        setNotes(initialNotes || []);
    }, [initialNotes]);

    const { data, setData, patch, processing, errors, reset } = useForm({
        nome_completo: candidate.nome_completo || '',
        email: candidate.email || '',
        contacto: candidate.contacto || '',
        data_nascimento: candidate.data_nascimento || '',
        morada: candidate.morada || '',
        codigo_postal: candidate.codigo_postal || '',
        nif: candidate.nif || '',
        numero_cc: candidate.numero_cc || '',
        validade_cc: candidate.validade_cc || '',
        telemovel: candidate.telemovel || '',
        cargo_pretendido: candidate.cargo_pretendido || '',
        nome_de: candidate.nome_de || '',
        nome_ddj: candidate.nome_ddj || '',
        nome_coordenador: candidate.nome_coordenador || '',
        localidade: candidate.localidade || '',
        status: candidate.status || 'pending',
        referrer_id: candidate.referrer_id || '',
    });

    const handleRegister = () => {
        setConfirmState({
            title: 'Inscrever candidato',
            message: 'Tem a certeza que deseja inscrever este candidato? Será criada uma conta de acesso e o candidato passará ao estado Inscrito.',
            confirmText: 'Inscrever',
            danger: false,
            onConfirm: () => {
                router.post(route('academy.candidates.register', candidate.id), {}, {
                    onSuccess: () => {
                        handleToast({ message: 'Candidato inscrito com sucesso!', type: 'success' });
                    },
                    onError: (errors) => {
                        console.error('Registration error:', Object.keys(errors ?? {}).join(', '));
                        handleToast({
                            message: 'Erro ao registar candidato',
                            type: 'error',
                            description: errors.error || 'Por favor, tente novamente.'
                        });
                    },
                });
            },
        });
    };

    const handleReject = () => {
        setConfirmState({
            title: 'Recusar candidato',
            message: 'Tem a certeza que deseja recusar este candidato?',
            confirmText: 'Recusar',
            danger: true,
            onConfirm: () => {
                router.post(route('academy.candidates.reject', candidate.id), {}, {
                    onSuccess: () => {
                        handleToast({ message: 'Candidato recusado com sucesso.', type: 'success' });
                    },
                    onError: (errors) => {
                        console.error('Rejection error:', Object.keys(errors ?? {}).join(', '));
                        handleToast({
                            message: 'Erro ao recusar candidato',
                            type: 'error',
                            description: errors.error || 'Por favor, tente novamente.'
                        });
                    },
                });
            },
        });
    };

    const handleDelete = () => {
        setConfirmState({
            title: 'Eliminar candidato',
            message: 'Tem a certeza que deseja eliminar permanentemente este candidato? Esta ação é irreversível.',
            confirmText: 'Eliminar',
            danger: true,
            onConfirm: () => {
                router.delete(route('academy.candidates.destroy', candidate.id), {
                    onSuccess: () => {
                        handleToast({ message: 'Candidato eliminado com sucesso.', type: 'success' });
                        router.visit(route('academy.candidates.index'));
                    },
                    onError: (errors) => {
                        console.error('Delete error:', Object.keys(errors ?? {}).join(', '));
                        handleToast({
                            message: 'Erro ao eliminar candidato',
                            type: 'error',
                            description: errors.error || 'Por favor, tente novamente.'
                        });
                    },
                });
            },
        });
    };

    // Validate phone number using libphonenumber-js
    const validatePhone = (phone) => {
        if (!phone || !phone.trim()) {
            return false;
        }
        try {
            return isValidPhoneNumber(phone);
        } catch (error) {
            return false;
        }
    };

    // Validate email format
    const validateEmail = (email) => {
        const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
        return emailRegex.test(email);
    };

    // Validate Portuguese postal code format (1234-567 or 1234567)
    const validatePostalCode = (code) => {
        if (!code || !code.trim()) return true; // Optional field
        const postalCodeRegex = /^[0-9]{4}-?[0-9]{3}$/;
        return postalCodeRegex.test(code);
    };

    // Validate NIF (9 digits)
    const validateNIF = (nif) => {
        if (!nif || !nif.trim()) return true; // Optional field
        const nifRegex = /^[0-9]{9}$/;
        return nifRegex.test(nif);
    };

    // Validate CC number (must start with 8 digits)
    const validateCCNumber = (cc) => {
        if (!cc || !cc.trim()) return true; // Optional field
        const ccRegex = /^[0-9]{8}/;
        return ccRegex.test(cc);
    };

    // Validate date is in the past
    const validatePastDate = (dateString) => {
        if (!dateString || !dateString.trim()) return true; // Optional field
        const date = new Date(dateString);
        const today = new Date();
        today.setHours(23, 59, 59, 999); // End of today
        return date <= today;
    };

    // Validate date is in the future
    const validateFutureDate = (dateString) => {
        if (!dateString || !dateString.trim()) return true; // Optional field
        const date = new Date(dateString);
        const today = new Date();
        today.setHours(0, 0, 0, 0); // Start of today
        return date > today;
    };

    const handleSubmit = (e) => {
        e.preventDefault();

        // Clear previous validation errors
        const newErrors = {};

        // Validate nome completo (required, min 2 characters)
        if (!data.nome_completo || !data.nome_completo.trim()) {
            newErrors.nome_completo = 'O nome completo é obrigatório.';
        } else if (data.nome_completo.trim().length < 2) {
            newErrors.nome_completo = 'O nome completo deve ter pelo menos 2 caracteres.';
        }

        // Validate email (required, valid format)
        if (!data.email || !data.email.trim()) {
            newErrors.email = 'O email é obrigatório.';
        } else if (!validateEmail(data.email)) {
            newErrors.email = 'Por favor, introduza um endereço de email válido.';
        }

        // Validate phone number (required)
        if (!data.contacto || !data.contacto.trim()) {
            newErrors.contacto = 'O contacto telefónico é obrigatório.';
        } else if (!validatePhone(data.contacto)) {
            newErrors.contacto = 'Por favor, introduza um número de telefone válido.';
        }

        // Validate data de nascimento (must be in the past)
        if (data.data_nascimento && !validatePastDate(data.data_nascimento)) {
            newErrors.data_nascimento = 'A data de nascimento deve ser no passado ou hoje.';
        }

        // Validate código postal (Portuguese format)
        if (data.codigo_postal && !validatePostalCode(data.codigo_postal)) {
            newErrors.codigo_postal = 'O código postal deve estar no formato 1234-567 ou 1234567.';
        }

        // Validate NIF (9 digits)
        if (data.nif && !validateNIF(data.nif)) {
            newErrors.nif = 'O NIF deve ter exatamente 9 dígitos.';
        }

        // Validate número CC (must start with 8 digits)
        if (data.numero_cc && !validateCCNumber(data.numero_cc)) {
            newErrors.numero_cc = 'O número do CC deve começar com 8 dígitos.';
        }

        // Validate validade CC (must be in the future)
        if (data.validade_cc && !validateFutureDate(data.validade_cc)) {
            newErrors.validade_cc = 'A validade do CC deve ser uma data futura.';
        }

        setValidationErrors(newErrors);

        // If there are validation errors, don't submit
        if (Object.keys(newErrors).length > 0) {
            return;
        }

        patch(route('academy.candidates.update', candidate.id), {
            onSuccess: () => {
                setIsEditing(false);
                setValidationErrors({});
            },
        });
    };

    // Clear validation error when user changes phone number
    const handlePhoneChange = (value) => {
        setData('contacto', value || '');
        if (validationErrors.contacto) {
            setValidationErrors(prev => {
                const newErrors = { ...prev };
                delete newErrors.contacto;
                return newErrors;
            });
        }
    };

    const handleFileUpload = async (e, docType) => {
        const file = e.target.files[0];
        if (!file) return;

        // Validate file size (max 16MB) for non-image files only.
        // Images are compressed before upload so any size is acceptable here.
        const maxSizeInBytes = 16 * 1024 * 1024;
        if (!file.type.startsWith('image/') && file.size > maxSizeInBytes) {
            handleToast({
                message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
                type: 'error',
            });
            e.target.value = ''; // Reset input
            return;
        }

        // Validate file type
        const allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'application/pdf'];
        if (!allowedTypes.includes(file.type)) {
            handleToast({
                message: 'Tipo de ficheiro não permitido.',
                type: 'error',
                description: 'Use imagens (JPG, PNG, GIF) ou PDF.',
            });
            e.target.value = ''; // Reset input
            return;
        }

        let fileToUpload;
        try {
            fileToUpload = await maybeCompressImage(file);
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
            fileToUpload = file;
        }

        setUploadingDoc(docType);

        const formData = new FormData();
        formData.append('file', fileToUpload);
        formData.append('document_type', docType);

        router.post(route('academy.candidates.upload-document', candidate.id), formData, {
            forceFormData: true,
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => {
                setUploadingDoc(null);
                handleToast({
                    message: 'Documento carregado com sucesso!',
                    type: 'success',
                });
                e.target.value = ''; // Reset input
            },
            onError: (errors) => {
                setUploadingDoc(null);
                console.error('Upload error:', Object.keys(errors ?? {}).join(', '));

                // Extract error message
                let errorMessage = 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.';

                if (errors.file) {
                    errorMessage = Array.isArray(errors.file) ? errors.file[0] : errors.file;
                } else if (errors.message) {
                    errorMessage = errors.message;
                } else if (typeof errors === 'string') {
                    errorMessage = errors;
                }

                handleToast({
                    message: errorMessage,
                    type: 'error',
                });
                e.target.value = ''; // Reset input
            },
        });
    };

    const handleDeleteDocument = (docId) => {
        setConfirmState({
            title: 'Eliminar documento',
            message: 'Tem a certeza que deseja eliminar este documento?',
            confirmText: 'Eliminar',
            danger: true,
            onConfirm: () => {
                router.delete(route('academy.documents.destroy', docId), {
                    preserveScroll: true,
                });
            },
        });
    };

    const handleAdvanceStage = (stage) => {
        router.post(route('academy.candidates.advance-stage', candidate.id), { recruitment_stage: stage }, {
            preserveScroll: true,
            onSuccess: () => {
                handleToast({ message: 'Etapa de recrutamento atualizada.', type: 'success' });
            },
            onError: () => {
                handleToast({ message: 'Erro ao atualizar a etapa de recrutamento.', type: 'error' });
            },
        });
    };

    const handleAddNote = async () => {
        if (!candidate?.id || !newNote.trim()) return;

        setIsSavingNote(true);
        try {
            await router.post(route('academy.candidates.add-note', { id: candidate.id }), {
                note: newNote
            }, {
                preserveScroll: true,
                preserveState: false, // Reload the page data
                onSuccess: () => {
                    setNewNote("");
                    handleToast({ message: 'Nota adicionada com sucesso!', type: 'success' });
                },
                onError: (errors) => {
                    console.error('Error adding note:', Object.keys(errors ?? {}).join(', '));
                    handleToast({ message: 'Erro ao adicionar nota', type: 'error' });
                },
                onFinish: () => {
                    setIsSavingNote(false);
                }
            });
        } catch (error) {
            console.error('Error adding note:', error?.message);
            handleToast({ message: 'Erro ao adicionar nota', type: 'error' });
            setIsSavingNote(false);
        }
    };

    const formatNoteDate = (dateString) => {
        const date = new Date(dateString);
        const day = String(date.getDate()).padStart(2, '0');
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const year = date.getFullYear();
        const hours = String(date.getHours()).padStart(2, '0');
        const minutes = String(date.getMinutes()).padStart(2, '0');
        return `${day}-${month}-${year} ${hours}:${minutes}`;
    };

    const getStatusLabel = (status) => {
        const labels = {
            pending: 'Candidato pendente',
            registered: 'Inscrito',
            rejected: 'Recusado',
            in_training: 'Formando',
            completed: 'Fim da formação',
        };
        return labels[status] || status;
    };

    const getDocumentByType = (docType) => {
        return candidate.documents?.find(doc => doc.document_type === docType);
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Detalhes do Candidato" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 mb-6">
                        <h2 className="font-semibold text-2xl text-neutral-900 leading-tight">Detalhes do Candidato</h2>
                        <div className="flex gap-2">
                            {!isEditing && !isReadOnly && (
                                <PrimaryButton onClick={() => setIsEditing(true)}>Editar</PrimaryButton>
                            )}
                            <SecondaryButton href={(() => {
                                const params = new URLSearchParams(window.location.search);
                                if (params.get('from') === 'trainee' && params.get('trainee_id')) {
                                    return route('academy.trainees.show', params.get('trainee_id'));
                                }
                                return route('academy.candidates.index');
                            })()}>Voltar</SecondaryButton>
                        </div>
                    </div>
                    {isEditing ? (
                        /* Edit Form */
                        <form onSubmit={handleSubmit}>
                            <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                                <h3 className="text-lg font-semibold mb-4">Informações Básicas</h3>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <div>
                                        <InputLabel htmlFor="nome_completo" value="Nome Completo *" />
                                        <TextInput
                                            id="nome_completo"
                                            value={data.nome_completo}
                                            onChange={(e) => {
                                                setData('nome_completo', e.target.value);
                                                if (validationErrors.nome_completo) {
                                                    setValidationErrors(prev => {
                                                        const newErrors = { ...prev };
                                                        delete newErrors.nome_completo;
                                                        return newErrors;
                                                    });
                                                }
                                            }}
                                            className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${(errors.nome_completo || validationErrors.nome_completo) ? 'ring-2 ring-red-500' : ''}`}
                                        />
                                        <InputError message={errors.nome_completo || validationErrors.nome_completo} />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor="email" value="Email *" />
                                        <TextInput
                                            id="email"
                                            type="text"
                                            value={data.email}
                                            onChange={(e) => {
                                                setData('email', e.target.value);
                                                if (validationErrors.email) {
                                                    setValidationErrors(prev => {
                                                        const newErrors = { ...prev };
                                                        delete newErrors.email;
                                                        return newErrors;
                                                    });
                                                }
                                            }}
                                            className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${(errors.email || validationErrors.email) ? 'ring-2 ring-red-500' : ''}`}
                                        />
                                        <InputError message={errors.email || validationErrors.email} />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor="contacto" value="Contacto Telefónico *" />
                                        <PhoneInput
                                            value={data.contacto}
                                            onChange={handlePhoneChange}
                                            error={errors.contacto || validationErrors.contacto}
                                            placeholder="Contacto telefónico"
                                        />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor="data_nascimento" value="Data de Nascimento" />
                                        <TextInput
                                            id="data_nascimento"
                                            type="date"
                                            value={data.data_nascimento}
                                            onChange={(e) => {
                                                setData('data_nascimento', e.target.value);
                                                if (validationErrors.data_nascimento) {
                                                    setValidationErrors(prev => {
                                                        const newErrors = { ...prev };
                                                        delete newErrors.data_nascimento;
                                                        return newErrors;
                                                    });
                                                }
                                            }}
                                            className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${(errors.data_nascimento || validationErrors.data_nascimento) ? 'ring-2 ring-red-500' : ''}`}
                                        />
                                        <InputError message={errors.data_nascimento || validationErrors.data_nascimento} />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor="nif" value="NIF" />
                                        <TextInput
                                            id="nif"
                                            value={data.nif}
                                            onChange={(e) => {
                                                setData('nif', e.target.value);
                                                if (validationErrors.nif) {
                                                    setValidationErrors(prev => {
                                                        const newErrors = { ...prev };
                                                        delete newErrors.nif;
                                                        return newErrors;
                                                    });
                                                }
                                            }}
                                            className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${(errors.nif || validationErrors.nif) ? 'ring-2 ring-red-500' : ''}`}
                                            placeholder="123456789"
                                        />
                                        <InputError message={errors.nif || validationErrors.nif} />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor="numero_cc" value="Número CC" />
                                        <TextInput
                                            id="numero_cc"
                                            value={data.numero_cc}
                                            onChange={(e) => {
                                                setData('numero_cc', e.target.value);
                                                if (validationErrors.numero_cc) {
                                                    setValidationErrors(prev => {
                                                        const newErrors = { ...prev };
                                                        delete newErrors.numero_cc;
                                                        return newErrors;
                                                    });
                                                }
                                            }}
                                            className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${(errors.numero_cc || validationErrors.numero_cc) ? 'ring-2 ring-red-500' : ''}`}
                                            placeholder="12345678AB"
                                        />
                                        <InputError message={errors.numero_cc || validationErrors.numero_cc} />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor="validade_cc" value="Validade CC" />
                                        <TextInput
                                            id="validade_cc"
                                            type="date"
                                            value={data.validade_cc}
                                            onChange={(e) => {
                                                setData('validade_cc', e.target.value);
                                                if (validationErrors.validade_cc) {
                                                    setValidationErrors(prev => {
                                                        const newErrors = { ...prev };
                                                        delete newErrors.validade_cc;
                                                        return newErrors;
                                                    });
                                                }
                                            }}
                                            className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${(errors.validade_cc || validationErrors.validade_cc) ? 'ring-2 ring-red-500' : ''}`}
                                        />
                                        <InputError message={errors.validade_cc || validationErrors.validade_cc} />
                                    </div>
                                    {isAdmin && (
                                        <div>
                                            <InputLabel htmlFor="referrer_id" value="Referenciador (Agente)" />
                                            <SelectInput
                                                id="referrer_id"
                                                value={data.referrer_id}
                                                onChange={(e) => setData('referrer_id', e.target.value)}
                                                className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${errors.referrer_id ? 'ring-2 ring-red-500' : ''}`}
                                            >
                                                <option value="">Nenhum</option>
                                                {allUsers.map((user) => (
                                                    <option key={user.id} value={user.id}>
                                                        {user.name}
                                                    </option>
                                                ))}
                                            </SelectInput>
                                            <InputError message={errors.referrer_id} />
                                        </div>
                                    )}
                                </div>
                            </div>

                            <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                                <h3 className="text-lg font-semibold mb-4">Morada</h3>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <div className="sm:col-span-2">
                                        <InputLabel htmlFor="morada" value="Morada" />
                                        <TextInput
                                            id="morada"
                                            value={data.morada}
                                            onChange={(e) => setData('morada', e.target.value)}
                                            className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${errors.morada ? 'ring-2 ring-red-500' : ''}`}
                                        />
                                        <InputError message={errors.morada} />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor="codigo_postal" value="Código Postal" />
                                        <TextInput
                                            id="codigo_postal"
                                            value={data.codigo_postal}
                                            onChange={(e) => {
                                                setData('codigo_postal', e.target.value);
                                                if (validationErrors.codigo_postal) {
                                                    setValidationErrors(prev => {
                                                        const newErrors = { ...prev };
                                                        delete newErrors.codigo_postal;
                                                        return newErrors;
                                                    });
                                                }
                                            }}
                                            className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${(errors.codigo_postal || validationErrors.codigo_postal) ? 'ring-2 ring-red-500' : ''}`}
                                            placeholder="0000-000"
                                        />
                                        <InputError message={errors.codigo_postal || validationErrors.codigo_postal} />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor="localidade" value="Localidade" />
                                        <TextInput
                                            id="localidade"
                                            value={data.localidade}
                                            onChange={(e) => setData('localidade', e.target.value)}
                                            className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${errors.localidade ? 'ring-2 ring-red-500' : ''}`}
                                        />
                                        <InputError message={errors.localidade} />
                                    </div>
                                </div>
                            </div>

                            <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                                <h3 className="text-lg font-semibold mb-4">Informações Profissionais</h3>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <div>
                                        <InputLabel htmlFor="cargo_pretendido" value="Cargo Pretendido" />
                                        <SelectInput
                                            id="cargo_pretendido"
                                            value={data.cargo_pretendido}
                                            onChange={(e) => setData('cargo_pretendido', e.target.value)}
                                            className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${errors.cargo_pretendido ? 'ring-2 ring-red-500' : ''}`}
                                        >
                                            <option value="">Selecionar...</option>
                                            {/* LF-1398: só os cargos abaixo do nível de quem edita
                                                (o servidor inclui sempre o cargo já guardado). */}
                                            {allowedTargetRoles.map((role) => (
                                                <option key={role} value={role}>{role}</option>
                                            ))}
                                        </SelectInput>
                                        <InputError message={errors.cargo_pretendido} />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor="nome_de" value="DE (Diretor de Equipa)" />
                                        <SelectInput
                                            id="nome_de"
                                            value={data.nome_de}
                                            onChange={(e) => setData('nome_de', e.target.value)}
                                            className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${errors.nome_de ? 'ring-2 ring-red-500' : ''}`}
                                        >
                                            <option value="">Selecionar DE...</option>
                                            {teamDirectors.map((user) => (
                                                <option key={user.id} value={user.name}>
                                                    {user.name}
                                                </option>
                                            ))}
                                            {/* Show current value if it's not in the list (for existing data) */}
                                            {data.nome_de && !teamDirectors.find(u => u.name === data.nome_de) && (
                                                <option value={data.nome_de}>{data.nome_de}</option>
                                            )}
                                        </SelectInput>
                                        <InputError message={errors.nome_de} />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor="nome_ddj" value="DDJ (Diretor Distrito Júnior)" />
                                        <SelectInput
                                            id="nome_ddj"
                                            value={data.nome_ddj}
                                            onChange={(e) => setData('nome_ddj', e.target.value)}
                                            className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${errors.nome_ddj ? 'ring-2 ring-red-500' : ''}`}
                                        >
                                            <option value="">Selecionar DDJ...</option>
                                            {juniorDistrictDirectors.map((user) => (
                                                <option key={user.id} value={user.name}>
                                                    {user.name}
                                                </option>
                                            ))}
                                            {/* Show current value if it's not in the list (for existing data) */}
                                            {data.nome_ddj && !juniorDistrictDirectors.find(u => u.name === data.nome_ddj) && (
                                                <option value={data.nome_ddj}>{data.nome_ddj}</option>
                                            )}
                                        </SelectInput>
                                        <InputError message={errors.nome_ddj} />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor="nome_coordenador" value="Coordenador" />
                                        <SelectInput
                                            id="nome_coordenador"
                                            value={data.nome_coordenador}
                                            onChange={(e) => setData('nome_coordenador', e.target.value)}
                                            className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${errors.nome_coordenador ? 'ring-2 ring-red-500' : ''}`}
                                        >
                                            <option value="">Selecionar Coordenador...</option>
                                            {coordinators.map((user) => (
                                                <option key={user.id} value={user.name}>
                                                    {user.name}
                                                </option>
                                            ))}
                                            {/* Show current value if it's not in the list (for existing data) */}
                                            {data.nome_coordenador && !coordinators.find(u => u.name === data.nome_coordenador) && (
                                                <option value={data.nome_coordenador}>{data.nome_coordenador}</option>
                                            )}
                                        </SelectInput>
                                        <InputError message={errors.nome_coordenador} />
                                    </div>
                                </div>
                            </div>

                            <div className="flex flex-col sm:flex-row gap-2 sm:gap-4">
                                <PrimaryButton disabled={processing}>
                                    {processing ? 'A guardar...' : 'Guardar Alterações'}
                                </PrimaryButton>
                                <SecondaryButton type="button" onClick={() => { reset(); setIsEditing(false); }}>
                                    Cancelar
                                </SecondaryButton>
                            </div>
                        </form>
                    ) : (
                        /* View Mode */
                        <>
                            <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                                <h3 className="text-lg font-semibold mb-4">Informações Básicas</h3>
                                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                                    <div>
                                        <p className="text-sm text-neutral-600">Nome Completo</p>
                                        <p className="font-medium">{candidate.nome_completo}</p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-neutral-600">Email</p>
                                        <p className="font-medium">{candidate.email}</p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-neutral-600">Contacto Telefónico</p>
                                        <p className="font-medium">{candidate.contacto || '-'}</p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-neutral-600">Data de Nascimento</p>
                                        <p className="font-medium">
                                            {candidate.data_nascimento
                                                ? new Date(candidate.data_nascimento).toLocaleDateString('pt-PT')
                                                : '-'}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-neutral-600">NIF</p>
                                        <p className="font-medium">{candidate.nif || '-'}</p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-neutral-600">Número CC</p>
                                        <p className="font-medium">{candidate.numero_cc || '-'}</p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-neutral-600">Validade CC</p>
                                        <p className="font-medium">
                                            {candidate.validade_cc
                                                ? new Date(candidate.validade_cc).toLocaleDateString('pt-PT')
                                                : '-'}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-neutral-600">Estado</p>
                                        <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ${
                                            candidate.status === 'pending' ? 'bg-yellow-100 text-yellow-800' :
                                            candidate.status === 'registered' ? 'bg-blue-100 text-blue-800' :
                                            candidate.status === 'rejected' ? 'bg-red-100 text-red-800' :
                                            candidate.status === 'in_training' ? 'bg-purple-100 text-purple-800' :
                                            candidate.status === 'completed' ? 'bg-green-100 text-green-800' :
                                            'bg-neutral-50 text-neutral-900'
                                        }`}>
                                            {getStatusLabel(candidate.status)}
                                        </span>
                                    </div>
                                    <div>
                                        <p className="text-sm text-neutral-600">Referenciador (Agente)</p>
                                        <p className="font-medium">{candidate.referrer?.name || '-'}</p>
                                    </div>
                                </div>
                            </div>

                            <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                                <h3 className="text-lg font-semibold mb-4">Morada</h3>
                                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                                    <div className="sm:col-span-2 lg:col-span-3">
                                        <p className="text-sm text-neutral-600">Morada</p>
                                        <p className="font-medium">{candidate.morada || '-'}</p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-neutral-600">Código Postal</p>
                                        <p className="font-medium">{candidate.codigo_postal || '-'}</p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-neutral-600">Localidade</p>
                                        <p className="font-medium">{candidate.localidade || '-'}</p>
                                    </div>
                                </div>
                            </div>

                            <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                                <h3 className="text-lg font-semibold mb-4">Informações Profissionais</h3>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <div>
                                        <p className="text-sm text-neutral-600">Cargo Pretendido</p>
                                        <p className="font-medium">{candidate.cargo_pretendido || '-'}</p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-neutral-600">Nome do DE</p>
                                        <p className="font-medium">{candidate.nome_de || '-'}</p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-neutral-600">Nome do DDJ</p>
                                        <p className="font-medium">{candidate.nome_ddj || '-'}</p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-neutral-600">Nome do Coordenador</p>
                                        <p className="font-medium">{candidate.nome_coordenador || '-'}</p>
                                    </div>
                                </div>
                            </div>

                            {/* Actions - Only for admin users */}
                            {isAdmin && candidate.status === 'pending' && (
                                <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                                    <h3 className="text-lg font-semibold mb-4">Ações</h3>

                                    {/* Flow tip */}
                                    <div className="bg-blue-50 border border-blue-200 rounded-lg p-4 mb-5">
                                        <p className="text-sm font-semibold text-blue-800 mb-2">ℹ️ Percurso do candidato</p>
                                        <div className="flex flex-col sm:flex-row items-start sm:items-center gap-2 text-xs text-blue-700">
                                            <span className="font-medium px-2 py-1 bg-blue-100 rounded-full">1. Candidato pendente</span>
                                            <span className="hidden sm:block text-blue-400">→</span>
                                            <span className="font-medium px-2 py-1 bg-blue-100 rounded-full">2. Inscrito</span>
                                            <span className="hidden sm:block text-blue-400">→</span>
                                            <span className="font-medium px-2 py-1 bg-blue-100 rounded-full">3. Formando</span>
                                            <span className="hidden sm:block text-blue-400">→</span>
                                            <span className="font-medium px-2 py-1 bg-blue-100 rounded-full">4. Fim da formação</span>
                                        </div>
                                        <p className="text-xs text-blue-600 mt-3">
                                            Ao clicar em <strong>Inscrever Candidato</strong>, será criada uma conta de acesso e o candidato passará ao estado <strong>Inscrito</strong>. Após ser adicionado a uma turma, o estado avança automaticamente para <strong>Formando</strong>. No final da formação, o diretor da academia conclui o percurso e atribui o cargo definitivo.
                                        </p>
                                    </div>

                                    <div className="flex flex-col sm:flex-row gap-2 sm:gap-4">
                                        <PrimaryButton onClick={handleRegister}>Inscrever Candidato</PrimaryButton>
                                        <button
                                            onClick={handleReject}
                                            className="inline-flex items-center justify-center px-4 py-2 bg-orange-600 hover:bg-orange-500 hover:scale-105 border border-transparent rounded-full font-semibold text-white focus:outline-none focus:ring-2 focus:ring-orange-500 focus:ring-offset-2 transition-all duration-500 ease-in-out"
                                        >
                                            Recusar
                                        </button>
                                        {!candidate.trainee && (
                                            <DangerButton onClick={handleDelete}>Eliminar</DangerButton>
                                        )}
                                    </div>
                                </div>
                            )}

                            {/* Recruitment stage (pre-formando funnel) */}
                            {candidate.status === 'pending' && recruitmentStages.length > 0 && (
                                <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                                    <h3 className="text-lg font-semibold mb-1">Etapa de recrutamento</h3>
                                    <p className="text-sm text-neutral-600 mb-4">
                                        Percurso do candidato até passar a formando (a inscrição final é feita pela Academia).
                                    </p>
                                    <div className="flex flex-wrap items-center gap-2">
                                        {recruitmentStages.map((stage, index) => {
                                            const isCurrent = (recruitmentStage || 'novo') === stage;
                                            return (
                                                <React.Fragment key={stage}>
                                                    {canAdvanceStage ? (
                                                        <button
                                                            type="button"
                                                            onClick={() => handleAdvanceStage(stage)}
                                                            className={`px-3 py-1.5 rounded-full text-xs font-semibold transition-colors ${
                                                                isCurrent
                                                                    ? 'bg-primary text-white'
                                                                    : 'bg-neutral-50 text-neutral-800 hover:bg-neutral-100'
                                                            }`}
                                                        >
                                                            {index + 1}. {RECRUITMENT_STAGE_LABELS[stage] || stage}
                                                        </button>
                                                    ) : (
                                                        <span
                                                            className={`px-3 py-1.5 rounded-full text-xs font-semibold ${
                                                                isCurrent ? 'bg-primary text-white' : 'bg-neutral-50 text-neutral-600'
                                                            }`}
                                                        >
                                                            {index + 1}. {RECRUITMENT_STAGE_LABELS[stage] || stage}
                                                        </span>
                                                    )}
                                                    {index < recruitmentStages.length - 1 && (
                                                        <span className="text-neutral-600">→</span>
                                                    )}
                                                </React.Fragment>
                                            );
                                        })}
                                    </div>
                                </div>
                            )}

                            {/* Documents Upload Section — só para quem pode ver os documentos (LF-100436) */}
                            {canViewDocuments && (
                            <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6">
                                <h3 className="text-lg font-semibold mb-4">Documentos</h3>
                                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                                    {DOCUMENT_TYPES.map((docType) => {
                                        const existingDoc = getDocumentByType(docType.key);
                                        const isUploading = uploadingDoc === docType.key;
                                        const isMissingRequired = docType.required && !existingDoc;

                                        return (
                                            <div
                                                key={docType.key}
                                                className={`border-2 rounded-lg p-4 transition-colors ${
                                                    existingDoc
                                                        ? 'border-green-300 bg-green-50'
                                                        : isMissingRequired && !isReadOnly
                                                            ? 'border-red-300 bg-red-50 hover:border-red-400'
                                                            : 'border-neutral-100'
                                                }`}
                                            >
                                                <div className="flex items-center justify-between mb-2">
                                                    <div className="flex items-center gap-1">
                                                        <span className="text-sm font-medium text-neutral-800">{docType.label}</span>
                                                        {docType.required && !existingDoc && !isReadOnly && (
                                                            <span className="text-red-500 text-xs font-bold">*</span>
                                                        )}
                                                    </div>
                                                    {existingDoc && (
                                                        <MdCheckCircle className="text-green-500" size={20} />
                                                    )}
                                                </div>

                                                {existingDoc ? (
                                                    <div className="flex flex-col gap-2">
                                                        <a
                                                            href={route('documents.view', existingDoc.id)}
                                                            target="_blank"
                                                            className="text-xs text-blue-600 hover:underline truncate"
                                                        >
                                                            Ver documento
                                                        </a>
                                                        {!isReadOnly && (
                                                            <div className="flex gap-2">
                                                                <label className="cursor-pointer text-xs bg-neutral-50 hover:bg-neutral-100 px-2 py-1 rounded-lg inline-flex items-center">
                                                                    <input
                                                                        type="file"
                                                                        className="hidden"
                                                                        accept="image/*,.pdf"
                                                                        onChange={(e) => handleFileUpload(e, docType.key)}
                                                                        disabled={isUploading}
                                                                    />
                                                                    Substituir
                                                                </label>
                                                            </div>
                                                        )}
                                                    </div>
                                                ) : isReadOnly ? (
                                                    <span className="text-xs text-neutral-600 italic">Sem documento</span>
                                                ) : (
                                                    <label className="cursor-pointer flex flex-col items-center justify-center p-4 border-2 border-dashed border-neutral-200 rounded-lg hover:border-primary transition-colors">
                                                        <input
                                                            type="file"
                                                            className="hidden"
                                                            accept="image/*,.pdf"
                                                            onChange={(e) => handleFileUpload(e, docType.key)}
                                                            disabled={isUploading}
                                                        />
                                                        {isUploading ? (
                                                            <span className="text-xs text-neutral-600">A carregar...</span>
                                                        ) : (
                                                            <>
                                                                <MdOutlineFileUpload className="text-neutral-600 mb-1" size={24} />
                                                                <span className="text-xs text-neutral-600">Carregar</span>
                                                            </>
                                                        )}
                                                    </label>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>

                                {!isReadOnly && DOCUMENT_TYPES.some(dt => dt.required && !getDocumentByType(dt.key)) && (
                                    <p className="text-xs text-red-500 mt-3">* Documentos obrigatórios</p>
                                )}

                                {/* Other documents */}
                                {candidate.documents?.filter(doc => !DOCUMENT_TYPES.find(dt => dt.key === doc.document_type)).length > 0 && (
                                    <div className="mt-6">
                                        <h4 className="text-sm font-semibold text-neutral-800 mb-2">Outros Documentos</h4>
                                        <ul className="space-y-2">
                                            {candidate.documents
                                                .filter(doc => !DOCUMENT_TYPES.find(dt => dt.key === doc.document_type))
                                                .map((doc) => (
                                                    <li key={doc.id} className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 p-2 bg-neutral-50 rounded-lg">
                                                        <span className="text-sm">{doc.name || doc.document_type}</span>
                                                        <a
                                                            href={route('documents.download', doc.id)}
                                                            target="_blank"
                                                            className="text-blue-600 hover:underline text-sm"
                                                        >
                                                            Descarregar
                                                        </a>
                                                    </li>
                                                ))}
                                        </ul>
                                    </div>
                                )}
                            </div>
                            )}

                            {/* Notes Section */}
                            <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mt-6">
                                <h3 className="text-lg font-semibold mb-4">Notas</h3>

                                {/* Add Note Form - hidden for read-only users */}
                                {!isReadOnly && (
                                    <div className="mb-6">
                                        <div className="flex flex-col gap-3">
                                            <textarea
                                                value={newNote}
                                                onChange={(e) => setNewNote(e.target.value)}
                                                placeholder="Escreva uma nota sobre este candidato..."
                                                className={cn(fieldClass({ multiline: true }), "w-full resize-none")}
                                                rows={3}
                                            />
                                            <div className="flex justify-end">
                                                <PrimaryButton
                                                    onClick={handleAddNote}
                                                    disabled={isSavingNote || !newNote.trim()}
                                                >
                                                    {isSavingNote ? 'A adicionar...' : 'Adicionar Nota'}
                                                </PrimaryButton>
                                            </div>
                                        </div>
                                    </div>
                                )}

                                {/* Notes List */}
                                <div className="space-y-4 max-h-96 overflow-y-auto">
                                    {notes.length === 0 ? (
                                        <p className="text-sm text-neutral-600 text-center py-4">
                                            Ainda não existem notas para este candidato.
                                        </p>
                                    ) : (
                                        notes.map((note) => (
                                            <div
                                                key={note.id}
                                                className="bg-neutral-50 rounded-lg p-4 border border-neutral-100"
                                            >
                                                <div className="flex justify-between items-start mb-2">
                                                    <span className="text-sm font-semibold text-primary">
                                                        {note.user?.name || 'Utilizador'}
                                                    </span>
                                                    <span className="text-xs text-neutral-600">
                                                        {note.created_at_formatted || formatNoteDate(note.created_at)}
                                                    </span>
                                                </div>
                                                <p className="text-sm text-neutral-800 whitespace-pre-wrap">
                                                    {note.note}
                                                </p>
                                            </div>
                                        ))
                                    )}
                                </div>
                            </div>
                        </>
                    )}
                </div>
            </div>

            {/* Confirmation modal (replaces native confirm()) */}
            <Modal show={!!confirmState} onClose={() => setConfirmState(null)} maxWidth="md">
                {confirmState && (
                    <div className="p-6">
                        <h3 className="text-lg font-semibold text-neutral-900 mb-4">{confirmState.title}</h3>
                        <p className="text-neutral-700 mb-6">{confirmState.message}</p>
                        <div className="flex justify-end gap-4">
                            <SecondaryButton onClick={() => setConfirmState(null)}>Cancelar</SecondaryButton>
                            {confirmState.danger ? (
                                <DangerButton
                                    onClick={() => {
                                        const cb = confirmState.onConfirm;
                                        setConfirmState(null);
                                        cb && cb();
                                    }}
                                >
                                    {confirmState.confirmText || 'Continuar'}
                                </DangerButton>
                            ) : (
                                <PrimaryButton
                                    onClick={() => {
                                        const cb = confirmState.onConfirm;
                                        setConfirmState(null);
                                        cb && cb();
                                    }}
                                >
                                    {confirmState.confirmText || 'Continuar'}
                                </PrimaryButton>
                            )}
                        </div>
                    </div>
                )}
            </Modal>
        </AuthenticatedLayout>
    );
}
