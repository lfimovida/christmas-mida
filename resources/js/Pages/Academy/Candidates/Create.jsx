import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import SelectInput from '@/Components/SelectInput';
import PhoneInput from '@/Components/PhoneInput';
import { isValidPhoneNumber } from 'libphonenumber-js';

export default function Create({ auth, allUsers = [], teamDirectors = [], juniorDistrictDirectors = [], coordinators = [], isAdmin = false, allowedTargetRoles = [] }) {
    const [validationErrors, setValidationErrors] = useState({});

    const { data, setData, post, processing, errors } = useForm({
        nome_completo: '',
        email: '',
        contacto: '',
        data_nascimento: '',
        morada: '',
        codigo_postal: '',
        nif: '',
        numero_cc: '',
        validade_cc: '',
        telemovel: '',
        // LF-1398: quem só pode recrutar para um cargo (o DE → Consultor) não
        // precisa de o escolher.
        cargo_pretendido: allowedTargetRoles.length === 1 ? allowedTargetRoles[0] : '',
        nome_de: '',
        nome_ddj: '',
        nome_coordenador: '',
        localidade: '',
        referrer_id: '',
    });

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

        post(route('academy.candidates.store'));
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

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Criar Candidato" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">Criar Novo Candidato</h2>
                        <Link href={route('academy.candidates.index')}>
                            <SecondaryButton>Voltar</SecondaryButton>
                        </Link>
                    </div>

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
                                        {/* LF-1398: só os cargos abaixo do nível de quem recruta. */}
                                        {allowedTargetRoles.map((role) => (
                                            <option key={role} value={role}>{role}</option>
                                        ))}
                                    </SelectInput>
                                    <p className="mt-1 text-xs text-neutral-600">
                                        Ao seu nível pode recrutar para: {allowedTargetRoles.length > 0 ? allowedTargetRoles.join(', ') : 'nenhum cargo'}.
                                    </p>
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
                                    </SelectInput>
                                    <InputError message={errors.nome_coordenador} />
                                </div>
                            </div>
                        </div>

                        <div className="flex flex-col sm:flex-row gap-2 sm:gap-4">
                            <PrimaryButton disabled={processing}>
                                {processing ? 'A criar...' : 'Criar Candidato'}
                            </PrimaryButton>
                            <Link href={route('academy.candidates.index')}>
                                <SecondaryButton type="button">Cancelar</SecondaryButton>
                            </Link>
                        </div>
                    </form>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}


