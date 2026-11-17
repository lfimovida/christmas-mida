import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import { FaCamera } from "react-icons/fa";
import { useForm, router, usePage } from "@inertiajs/react";
import { isVisualDesignerRole } from "@/lib/visualDesignerRole";
import { handleToast } from "@/Components/toast";
import TextInput from "@/Components/TextInput";
import DateInput from "@/Components/DateInput";
import PhoneNumberInput from "@/Components/PhoneNumberInput";
import NumberInput from "@/Components/NumberInput";
import DocumentsUploaderInput from "@/Components/DocumentsUploaderInput";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import PersonSelectorInput from "@/Components/PersonSelectorInput";
import CheckboxInput from "@/Components/CheckboxInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import PhotoUpload from "@/Components/PhotoUpload";
import BusinessCardField from "@/Components/BusinessCardField";
import { format } from 'date-fns';
import { useState, useEffect } from 'react';
import { Pencil, Trash2, Check, X, Plus, History } from 'lucide-react';
import * as PopoverPrimitive from '@radix-ui/react-popover';
import Modal from '@/Components/Modal';
import { fieldClass } from '@/lib/fieldStyles';
import { cn } from '@/lib/utils';
import { Button } from "@/Components/ui/button";
import { PAY_FLAGS, payFlagLabel, payFlagStatus, payFlagHistoryLine } from "@/lib/payFlags";

const ChooseRoleContainer = ({ data, roles, handleRoleChoice, errors, onPhotoChange, currentPhoto, roleHistory, userId, readOnly, allowedRoleNames, canEditRole = false, canManageRoleHistory = true, showInlineSubmit = false, processing = false }) => {
    const roleLocked = readOnly && !canEditRole;
    // LF-100429: a recusa de passar a Designer 3D com apólices ativas chega
    // pelo formulário (useForm) ou pelos pedidos do popup/histórico (router).
    const pageErrors = usePage().props.errors ?? {};
    const roleChangeError = errors.role_change ?? pageErrors.role_change;
    return (
        <div className="bg-white rounded-2xl p-6 sm:p-10 flex flex-col gap-y-5">
            {readOnly ? (
                currentPhoto && (
                    <div className="flex flex-col items-center mb-5">
                        <img
                            src={currentPhoto}
                            alt="Foto do utilizador"
                            className="w-32 h-32 rounded-full object-cover border-4 border-primary"
                        />
                    </div>
                )
            ) : (
                <PhotoUpload
                    onPhotoChange={onPhotoChange}
                    currentPhoto={currentPhoto}
                    title="Foto do Utilizador"
                    className="mb-5"
                />
            )}

            <SingleSelectionInput
                title="Cargo a desempenhar"
                options={roles}
                onChange={handleRoleChoice}
                value={data.role}
                eloquent
                errorMessage={errors.role && "Escolha um dos cargos"}
                disabled={roleLocked}
            />

            {roleChangeError && (
                <p className="text-sm text-red-600" role="alert">{roleChangeError}</p>
            )}

            {showInlineSubmit && (
                <div className="flex justify-end">
                    <PrimaryButton disabled={processing}>
                        {processing ? 'A atualizar...' : 'Guardar Cargo'}
                    </PrimaryButton>
                </div>
            )}

            {/* LF-1506 — o Coordenador Nacional muda o cargo mas não edita o histórico (canManageRoleHistory). */}
            <RoleHistorySection roleHistory={roleHistory} userId={userId} readOnly={roleLocked || !canManageRoleHistory} allowedRoleNames={allowedRoleNames} />
        </div>
    );
};

// LF-1411 — «já fez o curso PDEADS». Guarda por conta própria (rota
// staff.pdeads-course.update), não pelo formulário da ficha: quem gere a equipa
// marca o curso sem poder editar o resto. Quem só vê, vê o estado.
const PdeadsCourseSection = ({ userId, course }) => {
    const [done, setDone] = useState(course.done);
    const [on, setOn] = useState(course.on ?? '');
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState({});

    const save = (e) => {
        e?.preventDefault();
        setSaving(true);
        router.put(route('staff.pdeads-course.update', { id: userId }), { done, on: done && on ? on : null }, {
            preserveScroll: true,
            onSuccess: () => { setErrors({}); handleToast({ message: 'Curso PDEADS atualizado com sucesso!', type: 'success' }); },
            onError: (errs) => setErrors(errs),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <form onSubmit={save} className="mt-10 bg-white rounded-2xl p-6 sm:p-10 flex flex-col gap-y-5">
            <span className="text-primary text-lg font-black">Curso PDEADS</span>
            <CheckboxInput
                name="pdeads_course_done"
                labelName="Fez o curso PDEADS"
                checked={done}
                disabled={!course.can_edit}
                onChange={(e) => setDone(e.target.checked)}
            />
            {done && (
                <DateInput
                    title="Data em que fez o curso"
                    optional
                    value={on}
                    maxDate={format(new Date(), 'yyyy-MM-dd')}
                    disabled={!course.can_edit}
                    onChange={(e) => setOn(e.target.value)}
                    errorMessage={errors.on}
                />
            )}
            {course.marked_at && (
                <p className="text-sm text-neutral-700">
                    Última alteração por {course.marked_by_name ?? 'um utilizador entretanto removido'} em {course.marked_at}.
                </p>
            )}
            {course.can_edit && (
                <div>
                    <PrimaryButton type="submit" disabled={saving}>
                        {saving ? 'A guardar...' : 'Guardar curso PDEADS'}
                    </PrimaryButton>
                </div>
            )}
        </form>
    );
};

// LF-1393 — «recebe comissões» / «recebe salário», por pessoa e com histórico.
// Rota própria (staff.pay-flags.update), fora do formulário da ficha: o CEO e a
// Direção Financeira mudam-nos; os outros só veem o estado e o histórico.
const PayFlagRow = ({ userId, flag, state, canEdit, minFrom }) => {
    const [value, setValue] = useState(state.current ? '0' : '1');
    const [from, setFrom] = useState(format(new Date(), 'yyyy-MM'));
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState({});

    const save = (e) => {
        e?.preventDefault();
        setSaving(true);
        router.put(route('staff.pay-flags.update', { id: userId }), { flag, value: value === '1', from }, {
            preserveScroll: true,
            onSuccess: () => { setErrors({}); handleToast({ message: 'Interruptor atualizado com sucesso!', type: 'success' }); },
            onError: (errs) => setErrors(errs),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <form onSubmit={save} className="flex flex-col gap-y-3" data-pay-flag={flag}>
            <p className="text-base">
                <b>{payFlagLabel(flag)}</b>: {payFlagStatus(state)}
            </p>
            {canEdit && (
                <div className="flex flex-wrap items-end gap-3">
                    <label className="flex flex-col text-sm">
                        Passa a
                        <select
                            name={`${flag}_value`}
                            className={cn(fieldClass(), 'w-40')}
                            value={value}
                            onChange={(e) => setValue(e.target.value)}
                        >
                            <option value="1">Ligado</option>
                            <option value="0">Desligado</option>
                        </select>
                    </label>
                    <label className="flex flex-col text-sm">
                        A partir de (mês)
                        <input
                            type="month"
                            name={`${flag}_from`}
                            className={cn(fieldClass(), 'w-48')}
                            min={minFrom}
                            value={from}
                            onChange={(e) => setFrom(e.target.value)}
                        />
                    </label>
                    <PrimaryButton type="submit" disabled={saving}>
                        {saving ? 'A guardar...' : 'Guardar'}
                    </PrimaryButton>
                </div>
            )}
            {(errors.from || errors.value || errors.flag) && (
                <p className="text-sm text-danger">{errors.from || errors.value || errors.flag}</p>
            )}
        </form>
    );
};

const PayFlagsSection = ({ userId, payFlags }) => (
    <div className="mt-10 bg-white rounded-2xl p-6 sm:p-10 flex flex-col gap-y-6" id="pay-flags">
        <span className="text-primary text-lg font-black">Comissões e salário</span>
        <p className="text-sm text-neutral-700">
            Vale ao mês: a geração de comissões só inclui quem tem «Recebe comissões» ligado no mês gerado,
            e os Pagamentos internos só pedem salário a quem tem «Recebe salário» ligado. Desligar não apaga
            comissões nem salários já lançados.
        </p>
        {PAY_FLAGS.map((flag) => (
            <PayFlagRow
                // Remonta depois de gravar: o «Passa a» volta a propor o contrário do novo estado.
                key={`${flag}-${payFlags.history.length}`}
                userId={userId}
                flag={flag}
                state={payFlags.flags[flag]}
                canEdit={payFlags.can_edit}
                minFrom={payFlags.min_from}
            />
        ))}
        <div>
            <span className="text-primary font-bold">Histórico</span>
            {payFlags.history.length === 0 ? (
                <p className="text-sm text-neutral-700 mt-2">Sem alterações registadas: valem os valores iniciais.</p>
            ) : (
                <ul className="mt-2 flex flex-col gap-y-1 text-sm">
                    {payFlags.history.map((entry) => (
                        <li key={entry.id}>{payFlagHistoryLine(entry)}</li>
                    ))}
                </ul>
            )}
        </div>
    </div>
);

// LF-100154 — estado da verificação do email; o CEO/SuperAdmin marca-o à mão.
const EmailVerificationSection = ({ userId, verification }) => {
    const [saving, setSaving] = useState(false);

    const markVerified = () => {
        setSaving(true);
        router.post(route('staff.email-verified', { id: userId }), {}, {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'Email marcado como verificado.', type: 'success' }),
            onFinish: () => setSaving(false),
        });
    };

    const needsAction = !verification.verified_at || verification.pending_email;

    return (
        <div className="mt-10 bg-white rounded-2xl p-6 sm:p-10 flex flex-col gap-y-5">
            <span className="text-primary text-lg font-black">Verificação do email</span>
            <p className="text-sm text-neutral-700">
                {verification.verified_at
                    ? `Email verificado em ${verification.verified_at}.`
                    : 'Email por verificar: as páginas protegidas pedem a verificação a esta pessoa.'}
            </p>
            {verification.pending_email && (
                <p className="text-sm text-neutral-700">
                    Email novo à espera de confirmação: <strong>{verification.pending_email}</strong>. Marcar como verificado descarta-o e mantém o email atual.
                </p>
            )}
            {needsAction && (
                <div>
                    <PrimaryButton type="button" onClick={markVerified} disabled={saving}>
                        {saving ? 'A guardar...' : 'Marcar email como verificado'}
                    </PrimaryButton>
                </div>
            )}
        </div>
    );
};

const PersonalInformationForm = ({ data, setData, errors, possibleSupervisors, possibleResponsiblePersons, canEditAgentCode, readOnly, canViewProfessional = true, showInlineSubmit = false, processing = false, isDesigner = false }) => {
    return (
        <div className="bg-white rounded-2xl p-6 sm:p-10 flex flex-col gap-y-5">
            <div className="flex flex-col">
                <span className="text-primary text-lg font-black">Informações Pessoais</span>
            </div>

            <TextInput
                id="name"
                name="name"
                title="Nome Completo"
                value={data.name}
                className="mt-1 block w-full"
                onChange={(e) => setData("name", e.target.value)}
                errorMessage={errors.name && 'Insira o nome completo'}
                disabled={true}
            />

            <TextInput
                id="email"
                name="email"
                title="Email"
                value={data.email}
                className="mt-1 block w-full"
                onChange={(e) => setData("email", e.target.value)}
                errorMessage={errors.email}
                disabled={readOnly}
            />

            {!isDesigner && (
                <DateInput
                    id="birth_date"
                    name="birth_date"
                    title="Data de Nascimento"
                    value={data.birth_date}
                    className="mt-1 block w-full"
                    onChange={(e) => setData("birth_date", e.target.value)}
                    errorMessage={errors.birth_date && 'Insira a data de nascimento'}
                    disabled={readOnly}
                />
            )}

            <PhoneNumberInput
                id="phone_number"
                name="phone_number"
                title="Número de Telefone"
                value={data.phone_number}
                className="mt-1 block w-full"
                onChange={(e) => setData("phone_number", e.target.value)}
                errorMessage={errors.phone_number && 'Insira o número de telefone'}
                optional={isDesigner}
                disabled={readOnly}
            />

            <TextInput
                id="morada"
                name="morada"
                title="Morada"
                value={data.morada}
                className="mt-1 block w-full"
                onChange={(e) => setData("morada", e.target.value)}
                errorMessage={errors.morada}
                optional={true}
                disabled={readOnly}
            />

            {!isDesigner && (
                <NumberInput
                    id="taxpayer_number"
                    name="taxpayer_number"
                    title="NIF"
                    value={data.taxpayer_number}
                    className="mt-1 block w-full"
                    onChange={(e) =>
                        setData(
                            "taxpayer_number",
                            e.target.value
                        )
                    }
                    errorMessage={errors.taxpayer_number && 'Insira o NIF'}
                    disabled={readOnly}
                />
            )}

            {canEditAgentCode && (
                <TextInput
                    id="agent_code"
                    name="agent_code"
                    title="Código de Agente"
                    value={data.agent_code}
                    className="mt-1 block w-full"
                    onChange={(e) =>
                        setData("agent_code", e.target.value)
                    }
                    errorMessage={errors.agent_code && (errors.agent_code || 'Insira um código de agente válido')}
                    optional={true}
                />
            )}

            {showInlineSubmit && (
                <div className="flex justify-end">
                    <PrimaryButton disabled={processing}>
                        {processing ? 'A atualizar...' : 'Guardar Código de Agente'}
                    </PrimaryButton>
                </div>
            )}

            {canViewProfessional && (
                <>
                    <PersonSelectorInput
                        title="Supervisor"
                        showRole
                        emptyLabel="Sem Supervisor(a) atribuído(a)"
                        value={data.supervisor}
                        onChange={(e) =>
                            setData("supervisor", e.target.value)
                        }
                        people={possibleSupervisors}
                        optional={true}
                        disabled={readOnly}
                    />

                    <PersonSelectorInput
                        title="Responsável pela Entrada"
                        showRole
                        emptyLabel="Sem Responsável pela Entrada atribuído(a)"
                        value={data.responsible_person}
                        onChange={(e) =>
                            setData("responsible_person", e.target.value)
                        }
                        people={possibleResponsiblePersons}
                        optional={true}
                        disabled={readOnly}
                    />
                </>
            )}
        </div>
    );
};

const WalletThresholdHistoryPopover = ({ thresholdHistory = [], userId, canOverrideWallet = false }) => {
    const [isOpen, setIsOpen] = useState(false);
    const [editingId, setEditingId] = useState(null);
    const [editData, setEditData] = useState({});

    if (thresholdHistory.length === 0) {
        return null; // Don't show the icon if there's no history
    }

    const handleEdit = (entry) => {
        setEditingId(entry.id);
        setEditData({
            old_value: entry.old_value || '',
            new_value: entry.new_value || ''
        });
    };

    const handleSave = (entryId) => {
        router.put(route('staff.threshold-history.update', { id: userId, historyId: entryId }), editData, {
            preserveScroll: true,
            onSuccess: () => {
                setEditingId(null);
                setEditData({});
            }
        });
    };

    const handleDelete = (entryId) => {
        if (confirm('Tem certeza que deseja remover esta entrada do histórico?')) {
            router.delete(route('staff.threshold-history.destroy', { id: userId, historyId: entryId }), {
                preserveScroll: true
            });
        }
    };

    const handleCancel = () => {
        setEditingId(null);
        setEditData({});
    };

    return (
        // LF-100369 B4 — popover do Radix em vez da camada de ecrã inteiro feita
        // à mão: Esc e clique fora fecham, o foco entra no painel e volta ao ícone.
        // Sem Portal, de propósito: o painel fica dentro do <form> da página, como antes.
        <PopoverPrimitive.Root open={isOpen} onOpenChange={setIsOpen}>
        <div className="relative inline-block ml-2">
            <PopoverPrimitive.Trigger asChild>
                <button
                    type="button"
                    className="rounded-full text-neutral-600 hover:text-neutral-800 transition-colors motion-reduce:transition-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-800"
                    title="Ver histórico de alterações"
                    aria-label="Ver histórico de alterações"
                >
                    <History size={18} aria-hidden="true" />
                </button>
            </PopoverPrimitive.Trigger>

                    <PopoverPrimitive.Content
                        align="end"
                        sideOffset={8}
                        aria-labelledby="wallet-threshold-history-title"
                        className="w-[90vw] max-w-[450px] bg-white rounded-2xl shadow-lg border border-neutral-200 z-20 p-4 outline-none"
                    >
                        <div className="flex justify-between items-center mb-3 pb-2 border-b border-neutral-200">
                            <h3 id="wallet-threshold-history-title" className="font-semibold text-neutral-900">Histórico de Alterações</h3>
                            <button
                                type="button"
                                onClick={() => setIsOpen(false)}
                                aria-label="Fechar"
                                className="rounded-full text-neutral-600 hover:text-neutral-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-800"
                            >
                                <X size={18} aria-hidden="true" />
                            </button>
                        </div>
                        
                        <div className="max-h-80 overflow-y-auto">
                            {thresholdHistory.length === 0 ? (
                                <p className="text-neutral-600 text-sm">Sem histórico de alterações</p>
                            ) : (
                                <div className="space-y-3">
                                    {thresholdHistory.map((entry, index) => (
                                        <div key={entry.id || index} className={`text-sm border-b border-neutral-100 pb-2 last:border-0 ${editingId === entry.id ? 'bg-accent-light p-2 rounded-lg' : ''}`}>
                                            {editingId === entry.id ? (
                                                <>
                                                    <div className="flex items-center gap-2 mb-2">
                                                        <input
                                                            type="number"
                                                            value={editData.old_value}
                                                            onChange={(e) => setEditData({ ...editData, old_value: e.target.value })}
                                                            placeholder="Valor antigo"
                                                            aria-label="Valor antigo"
                                                            className={cn(fieldClass(), "w-full h-8 px-3 text-sm")}
                                                        />
                                                        <span className="text-neutral-600">→</span>
                                                        <input
                                                            type="number"
                                                            value={editData.new_value}
                                                            onChange={(e) => setEditData({ ...editData, new_value: e.target.value })}
                                                            placeholder="Valor novo"
                                                            aria-label="Valor novo"
                                                            className={cn(fieldClass(), "w-full h-8 px-3 text-sm")}
                                                        />
                                                    </div>
                                                    <div className="flex gap-2 justify-end">
                                                        <button
                                                            type="button"
                                                            onClick={() => handleSave(entry.id)}
                                                            className="rounded-full text-success hover:text-neutral-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-800"
                                                            title="Guardar"
                                                            aria-label="Guardar"
                                                        >
                                                            <Check size={16} />
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={handleCancel}
                                                            className="rounded-full text-danger hover:text-danger-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-800"
                                                            title="Cancelar"
                                                            aria-label="Cancelar"
                                                        >
                                                            <X size={16} />
                                                        </button>
                                                    </div>
                                                </>
                                            ) : (
                                                <>
                                                    <div className="flex items-center justify-between">
                                                        <div className="flex items-center gap-2 mb-1">
                                                            <span className="font-medium text-neutral-700">
                                                                {entry.old_value ? `€${parseFloat(entry.old_value).toLocaleString('pt-PT', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}` : 'Padrão'}
                                                            </span>
                                                            <span className="text-neutral-600">→</span>
                                                            <span className="font-medium text-neutral-700">
                                                                {entry.new_value ? `€${parseFloat(entry.new_value).toLocaleString('pt-PT', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}` : 'Padrão'}
                                                            </span>
                                                        </div>
                                                        {canOverrideWallet && (
                                                            <div className="flex gap-2">
                                                                <button
                                                                    type="button"
                                                                    onClick={() => handleEdit(entry)}
                                                                    className="rounded-full text-info hover:text-neutral-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-800"
                                                                    title="Editar"
                                                                    aria-label="Editar"
                                                                >
                                                                    <Pencil size={14} />
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    onClick={() => handleDelete(entry.id)}
                                                                    className="rounded-full text-danger hover:text-danger-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-800"
                                                                    title="Remover"
                                                                    aria-label="Remover"
                                                                >
                                                                    <Trash2 size={14} />
                                                                </button>
                                                            </div>
                                                        )}
                                                    </div>
                                                    <div className="text-xs text-neutral-600">
                                                        Alterado por <span className="font-medium">{entry.changed_by}</span>
                                                    </div>
                                                    <div className="text-xs text-neutral-600">
                                                        {format(new Date(entry.created_at), "dd/MM/yyyy 'às' HH:mm")}
                                                    </div>
                                                </>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </PopoverPrimitive.Content>
        </div>
        </PopoverPrimitive.Root>
    );
};

const ProfessionalInformationForm = ({ data, setData, errors, roles, thresholdHistory = [], userId, canOverrideWallet = false, creditGcProcessFee = null, canOverrideCreditGcFee = false, possibleCreditManagers = [], readOnly = false, showInlineSubmit = false, processing = false, isDesigner = false }) => {
    return (
        <div className="bg-white rounded-2xl p-6 sm:p-10 flex flex-col gap-y-5">
            <div className="flex flex-col">
                <span className="text-primary text-lg font-black">Informações Profissionais</span>
            </div>

            <DateInput
                id="register_date"
                name="register_date"
                title="Data de Registo na Plataforma"
                value={data.register_date}
                className="mt-1 block w-full"
                onChange={(e) => setData("register_date", e.target.value)}
                errorMessage={errors.register_date && 'Insira a data de registo'}
                disabled={readOnly}
            />

            {canOverrideWallet && (data.role === String(roles.find(r => r.name === 'Consultant')?.id) || data.role === String(roles.find(r => r.name === 'TeamDirector')?.id)) && (
                <div className="relative">
                    <NumberInput
                        id="wallet_personal_unlock_threshold"
                        name="wallet_personal_unlock_threshold"
                        title="Limite Personalizado de API para Desbloqueio"
                        value={data.wallet_personal_unlock_threshold}
                        className="mt-1 block w-full pr-12"
                        onChange={(e) => setData("wallet_personal_unlock_threshold", e.target.value)}
                        errorMessage={errors.wallet_personal_unlock_threshold}
                        optional={true}
                    />
                    <div className="absolute right-2 top-9">
                        <WalletThresholdHistoryPopover thresholdHistory={thresholdHistory} userId={userId} canOverrideWallet={canOverrideWallet} />
                    </div>
                </div>
            )}

            {canOverrideWallet && (data.role === String(roles.find(r => r.name === 'Consultant')?.id) || data.role === String(roles.find(r => r.name === 'TeamDirector')?.id)) && data.wallet_personal_unlock_threshold && (
                <p className="text-xs text-neutral-600 -mt-3">
                    Padrão: €{data.role === String(roles.find(r => r.name === 'Consultant')?.id) ? '20.000' : '55.000'}
                </p>
            )}

            {/* Exceção à comissão por processo atribuído (só Gestoras de Crédito).
                Vazio = sem exceção, aplica-se a taxa geral das Definições de Comissões. */}
            {canOverrideCreditGcFee && creditGcProcessFee && (
                <div>
                    <TextInput
                        id="credit_gc_process_fee"
                        name="credit_gc_process_fee"
                        title="Comissão por Processo Atribuído (%)"
                        value={data.credit_gc_process_fee}
                        className="mt-1 block w-full"
                        onChange={(e) => setData("credit_gc_process_fee", e.target.value)}
                        errorMessage={errors.credit_gc_process_fee}
                        optional={true}
                    />
                    <p className="text-xs text-neutral-600 mt-1">
                        Padrão: {creditGcProcessFee.default}%. Deixar vazio para usar o valor padrão.
                    </p>
                </div>
            )}

            {!isDesigner && (
                <TextInput
                    id="iban"
                    name="iban"
                    title="IBAN"
                    value={data.iban}
                    className="mt-1 block w-full"
                    onChange={(e) => setData("iban", e.target.value)}
                    errorMessage={errors.iban && 'Insira o IBAN'}
                    disabled={readOnly}
                />
            )}

            <CheckboxInput
                id="is_interno"
                name="is_interno"
                labelName="Interno (pagamento de salário)"
                checked={data.is_interno || false}
                onChange={(e) => setData("is_interno", e.target.checked)}
                disabled={readOnly}
            />

            <CheckboxInput
                id="can_access_insurance"
                name="can_access_insurance"
                labelName="Acesso a Seguros"
                checked={data.can_access_insurance ?? true}
                onChange={(e) => setData("can_access_insurance", e.target.checked)}
                disabled={readOnly}
            />

            <div>
                <PersonSelectorInput
                    title="Gestor(a) de Crédito predefinida"
                    showRole
                    emptyLabel="Sem Gestor(a) de Crédito atribuído(a)"
                    value={data.default_credit_manager}
                    onChange={(e) => setData("default_credit_manager", e.target.value)}
                    people={possibleCreditManagers}
                    optional={true}
                    disabled={readOnly}
                    errorMessage={errors.default_credit_manager}
                />
                <p className="text-xs text-neutral-600 mt-1">
                    Os processos de crédito criados por este agente ficam automaticamente atribuídos a esta Gestor(a) de Crédito. Não altera processos já existentes.
                </p>
            </div>

            {canOverrideWallet && (data.role === String(roles.find(r => r.name === 'Consultant')?.id) || data.role === String(roles.find(r => r.name === 'TeamDirector')?.id) || data.role === String(roles.find(r => r.name === 'JuniorDistrictDirector')?.id)) && (
                <div className="border-t pt-4">
                    <CheckboxInput
                        id="wallet_force_unlocked"
                        name="wallet_force_unlocked"
                        labelName="Forçar desbloqueio de carteira (override manual)"
                        checked={data.wallet_force_unlocked || false}
                        onChange={(e) => setData("wallet_force_unlocked", e.target.checked)}
                    />
                    <p className="text-xs text-amber-600 mt-1">
                        Atenção: ativa o acesso à carteira independentemente dos critérios automáticos.
                    </p>
                </div>
            )}

            {showInlineSubmit && (
                <div className="flex justify-end">
                    <PrimaryButton disabled={processing}>
                        {/* Not "de Carteira" anymore: this same button also saves the
                            Gestora de Crédito per-process fee exception. */}
                        {processing ? 'A atualizar...' : 'Guardar Alterações'}
                    </PrimaryButton>
                </div>
            )}
        </div>
    );
};

const RoleHistorySection = ({ roleHistory = [], userId, readOnly = false, allowedRoleNames = null }) => {
    const [editingId, setEditingId] = useState(null);
    const [addingNew, setAddingNew] = useState(false);
    const [editData, setEditData] = useState({});

    const roleDisplayNames = {
        'Consultant': 'Consultor(a)',
        'TeamDirector': 'Diretor(a) de Equipa',
        'JuniorDistrictDirector': 'Diretor(a) de Distrito Júnior',
        'Coordinator': 'Coordenador(a)',
        'NationalCoordinator': 'Coordenador(a) Nacional',
        'FinancialDirector': 'Diretor(a) Financeiro',
        'OperationsDirector': 'Diretor(a) de Operações',
        'AdministrativeCoordinator': 'Coordenador(a) Administrativo(a)',
        'MarketingDirector': 'Diretor(a) de Marketing',
        'CEO': 'CEO',
        'AcademyDirector': 'Director(a) da Academia',
        'Trainer': 'Formador(a)',
        'Trainee': 'Formando(a)',
        'CreditManager': 'Super Gestor(a) de Crédito',
        'CreditTeamManager': 'Gestor(a) de Crédito',
        'Inactive': 'Inativo(a)',
        'NorthCoordinator': 'Coordenador(a) Norte',
        'SouthCoordinator': 'Coordenador(a) Sul',
        'RealEstateManager': 'Gestor(a) de Imobiliário',
        'RealEstateAgent': 'Agente Imobiliário',
        '3D Designer': 'Designer 3D',
    };

    const allowedRoleSet = Array.isArray(allowedRoleNames) ? new Set(allowedRoleNames) : null;
    const roleOptions = Object.keys(roleDisplayNames)
        .map(key => ({
            value: key,
            label: roleDisplayNames[key],
            disabled: allowedRoleSet ? !allowedRoleSet.has(key) : false,
        }));

    const handleEdit = (entry) => {
        setEditingId(entry.id);
        setEditData({
            role_name: entry.role_name,
            start_date: entry.start_date,
            end_date: entry.end_date || '',
            notes: entry.notes || ''
        });
    };

    const handleSave = (entryId) => {
        router.put(route('staff.role-history.update', { id: userId, historyId: entryId }), editData, {
            preserveScroll: true,
            onSuccess: () => {
                setEditingId(null);
                setEditData({});
            }
        });
    };

    const handleDelete = (entryId) => {
        if (confirm('Tem certeza que deseja remover esta entrada do histórico?')) {
            router.delete(route('staff.role-history.destroy', { id: userId, historyId: entryId }), {
                preserveScroll: true
            });
        }
    };

    const handleAdd = () => {
        router.post(route('staff.role-history.store', { id: userId }), editData, {
            preserveScroll: true,
            onSuccess: () => {
                setAddingNew(false);
                setEditData({});
            }
        });
    };

    const handleCancel = () => {
        setEditingId(null);
        setAddingNew(false);
        setEditData({});
    };

    return (
        <div className="flex flex-col gap-y-5 border-t pt-5 mt-5">
            <div className="flex justify-between items-center">
                <span className="text-primary text-lg font-black">Histórico de Cargos</span>
                {!readOnly && (
                    <Button variant="dark" className="flex"
                        type="button"
                        onClick={() => {
                            setAddingNew(true);
                            setEditData({ role_name: '', start_date: '', end_date: '', notes: '' });
                        }}
                    >
                        <Plus size={16} />
                        Adicionar
                    </Button>
                )}
            </div>

            <div className="overflow-x-auto">
                <table className="w-full text-sm text-left">
                    <thead className="text-xs text-neutral-800 uppercase bg-neutral-50">
                        <tr>
                            <th className="px-4 py-3">Cargo</th>
                            <th className="px-4 py-3">Data Início</th>
                            <th className="px-4 py-3">Data Fim</th>
                            <th className="px-4 py-3">Alterado por</th>
                            <th className="px-4 py-3">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        {addingNew && (
                            <tr className="border-b bg-blue-50">
                                <td className="px-4 py-3">
                                    <select
                                        value={editData.role_name || ''}
                                        onChange={(e) => setEditData({ ...editData, role_name: e.target.value })}
                                        className={cn(fieldClass(), "pr-10 w-full")}
                                    >
                                        <option value="">Selecione...</option>
                                        {roleOptions.map(opt => (
                                            <option key={opt.value} value={opt.value} disabled={opt.disabled}>{opt.label}</option>
                                        ))}
                                    </select>
                                </td>
                                <td className="px-4 py-3">
                                    <input
                                        type="date"
                                        value={editData.start_date || ''}
                                        onChange={(e) => setEditData({ ...editData, start_date: e.target.value })}
                                        className={cn(fieldClass(), "w-full")}
                                    />
                                </td>
                                <td className="px-4 py-3">
                                    <input
                                        type="date"
                                        value={editData.end_date || ''}
                                        onChange={(e) => setEditData({ ...editData, end_date: e.target.value })}
                                        className={cn(fieldClass(), "w-full")}
                                        placeholder="Deixe vazio se atual"
                                    />
                                </td>
                                <td className="px-4 py-3">-</td>
                                <td className="px-4 py-3">
                                    <div className="flex gap-2">
                                        <button
                                            type="button"
                                            onClick={handleAdd}
                                            className="text-green-600 hover:text-green-800"
                                            title="Guardar"
                                        >
                                            <Check size={18} />
                                        </button>
                                        <button
                                            type="button"
                                            onClick={handleCancel}
                                            className="text-red-600 hover:text-red-800"
                                            title="Cancelar"
                                        >
                                            <X size={18} />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        )}
                        {roleHistory.map((entry) => (
                            <tr key={entry.id} className={`border-b ${editingId === entry.id ? 'bg-yellow-50' : ''}`}>
                                {editingId === entry.id ? (
                                    <>
                                        <td className="px-4 py-3">
                                            <select
                                                value={editData.role_name || ''}
                                                onChange={(e) => setEditData({ ...editData, role_name: e.target.value })}
                                                className={cn(fieldClass(), "pr-10 w-full")}
                                            >
                                                {roleOptions.map(opt => (
                                                    <option key={opt.value} value={opt.value}>{opt.label}</option>
                                                ))}
                                            </select>
                                        </td>
                                        <td className="px-4 py-3">
                                            <input
                                                type="date"
                                                value={editData.start_date || ''}
                                                onChange={(e) => setEditData({ ...editData, start_date: e.target.value })}
                                                className={cn(fieldClass(), "w-full")}
                                            />
                                        </td>
                                        <td className="px-4 py-3">
                                            <input
                                                type="date"
                                                value={editData.end_date || ''}
                                                onChange={(e) => setEditData({ ...editData, end_date: e.target.value })}
                                                className={cn(fieldClass(), "w-full")}
                                            />
                                        </td>
                                        <td className="px-4 py-3">{entry.changed_by || '-'}</td>
                                        <td className="px-4 py-3">
                                            <div className="flex gap-2">
                                                <button
                                                    type="button"
                                                    onClick={() => handleSave(entry.id)}
                                                    className="text-green-600 hover:text-green-800"
                                                    title="Guardar"
                                                >
                                                    <Check size={18} />
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={handleCancel}
                                                    className="text-red-600 hover:text-red-800"
                                                    title="Cancelar"
                                                >
                                                    <X size={18} />
                                                </button>
                                            </div>
                                        </td>
                                    </>
                                ) : (
                                    <>
                                        <td className="px-4 py-3 font-medium">
                                            {roleDisplayNames[entry.role_name] || entry.role_name}
                                        </td>
                                        <td className="px-4 py-3">{entry.start_date || '-'}</td>
                                        <td className="px-4 py-3">
                                            {entry.end_date || (
                                                <span className="text-green-600 font-medium">Atual</span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3">{entry.changed_by || '-'}</td>
                                        <td className="px-4 py-3">
                                            {!readOnly && (
                                                <div className="flex gap-2">
                                                    <button
                                                        type="button"
                                                        onClick={() => handleEdit(entry)}
                                                        className="text-blue-600 hover:text-blue-800"
                                                        title="Editar"
                                                    >
                                                        <Pencil size={16} />
                                                    </button>
                                                    {entry.end_date && (
                                                        <button
                                                            type="button"
                                                            onClick={() => handleDelete(entry.id)}
                                                            className="text-red-600 hover:text-red-800"
                                                            title="Remover"
                                                        >
                                                            <Trash2 size={16} />
                                                        </button>
                                                    )}
                                                </div>
                                            )}
                                        </td>
                                    </>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
};

export default function Edit({ auth, user, roles, allowedRoleNames = null, possibleSupervisors, possibleResponsiblePersons, possibleCreditManagers = [], roleHistory = [], thresholdHistory = [], supervisionHistory = [], canOverrideWallet = false, canOverrideCreditGcFee = false, creditGcProcessFee = null, canEditAgentCode = false, canViewProfessional = true, canEditRole = false, canManageRoleHistory = true, readOnly = false, teamSize = 0, demotingRoleIds = [], pdeadsCourse = null, payFlags = null, emailVerification = null }) {
    const { data, setData, patch, post, errors, processing } = useForm({
        name: user.name || "",
        email: user.email || "",
        role: user.role ? String(roles.find(r => r.name === user.role)?.id) : "",
        birth_date: user.birth_date ? format(new Date(user.birth_date), 'yyyy-MM-dd') : "",
        phone_number: user.phone_number || "",
        taxpayer_number: user.taxpayer_number || "",
        agent_code: user.agent_code || "",
        supervisor: user.supervisor_id ? String(user.supervisor_id) : "",
        responsible_person: user.entry_responsible_id ? String(user.entry_responsible_id) : "",
        register_date: user.register_date ? format(new Date(user.register_date), 'yyyy-MM-dd') : "",
        iban: user.iban || "",
        is_interno: user.is_interno || false,
        can_access_insurance: user.can_access_insurance ?? true,
        default_credit_manager: user.default_credit_manager_id ? String(user.default_credit_manager_id) : "",
        morada: user.morada || "",
        photo: null,
        remove_photo: false,
        wallet_personal_unlock_threshold: user.wallet_personal_unlock_threshold || "",
        wallet_force_unlocked: user.wallet_force_unlocked || false,
        // Exceção à comissão por processo da Gestora de Crédito. Vazio = sem
        // exceção, usa a taxa geral. Só é enviado quando o campo é visível.
        credit_gc_process_fee: creditGcProcessFee?.exception ?? "",
    });

    // Sync role when it changes from server (e.g. after role history CRUD)
    useEffect(() => {
        const newRoleId = user.role ? String(roles.find(r => r.name === user.role)?.id) : "";
        if (newRoleId && newRoleId !== data.role) {
            setData("role", newRoleId);
        }
    }, [user.role]);

    const selectedRoleIsConsultant = () => {
        const selectedRole = roles.find(role => role.id === data.role);
        return selectedRole?.name === 'Consultant';
    };

    // Supervisor confirmation popup, triggered when the agent's role changes.
    const [supervisorModalOpen, setSupervisorModalOpen] = useState(false);
    const [pendingSupervisor, setPendingSupervisor] = useState("");
    const [pendingRoleName, setPendingRoleName] = useState("");
    const [previousRole, setPreviousRole] = useState("");

    const handleRoleChoice = (roleId) => {
        // Only treat it as a real change when a (different) role is picked.
        // Deselecting the current checkbox sends "" — that must not open the popup.
        const roleChanged = roleId && String(roleId) !== String(data.role);

        // When the role actually changes, ask the manager to confirm the supervisor.
        // Only relevant where the supervisor can be set (professional info visible & editable).
        if (roleChanged && canViewProfessional && !readOnly) {
            setPreviousRole(data.role); // so Cancel can revert the change
            setData("role", roleId);
            setPendingSupervisor(data.supervisor || "");
            const chosenRole = roles.find(r => String(r.id) === String(roleId));
            setPendingRoleName(chosenRole?.display_name ?? chosenRole?.name ?? "");
            setSupervisorModalOpen(true);
        } else {
            setData("role", roleId);
        }
    };

    // LF-336: true when confirming would also dissolve this user's team. The set of
    // demoting roles is computed server-side from the same constants as the hook, so the
    // rank table is never duplicated here.
    const willDetachTeam = teamSize > 0
        && demotingRoleIds.some(id => String(id) === String(data.role));

    const confirmSupervisor = () => {
        setData("supervisor", pendingSupervisor); // keep the form in sync for display
        setSupervisorModalOpen(false);

        // Save only the role + supervisor. This goes through a lightweight backend
        // branch that skips the full-profile validation (IBAN, birth date, ...), so
        // it works even for agents with an incomplete profile.
        router.patch(route('staff.update', user.id), {
            role: data.role,
            supervisor: pendingSupervisor,
            supervisor_confirmation: true,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                handleToast({ message: 'Cargo e supervisor atualizados com sucesso!', type: 'success' });
            },
            onError: (errs) => {
                // Recusado (ex.: Designer 3D com apólices ativas, LF-100429): o
                // cargo no ecrã volta ao que ficou gravado.
                setData("role", previousRole);
                handleToast({ message: errs?.role_change ?? 'Ocorreu um erro ao atualizar o supervisor.', type: 'error' });
            },
        });
    };

    const cancelSupervisor = () => {
        // Abort the role change entirely so the form matches the saved state.
        setData("role", previousRole);
        setSupervisorModalOpen(false);
    };

    const submitForm = () => {
        const submitOptions = {
            preserveScroll: true,
            onSuccess: () => {
                handleToast({ message: 'Utilizador atualizado com sucesso!', type: 'success' });
            },
            onError: (errs) => {
                handleToast({ message: errs?.role_change ?? 'Ocorreu um erro ao atualizar o utilizador.', type: 'error' });
            },
        };

        if (data.photo && data.photo instanceof File) {
            // For photo uploads, use POST with _method=PATCH
            const formData = new FormData();
            formData.append('_method', 'PATCH');
            Object.keys(data).forEach(key => {
                if (data[key] !== null && data[key] !== undefined) {
                    formData.append(key, data[key]);
                }
            });

            // Use post method with FormData
            post(route('staff.update', user.id), {
                data: formData,
                forceFormData: true,
                ...submitOptions,
            });
        } else {
            // For regular updates without photo, use patch
            patch(route('staff.update', user.id), submitOptions);
        }
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        submitForm();
    };

    const handlePhotoChange = (file) => {
        if (file) {
            setData(prev => ({ ...prev, photo: file, remove_photo: false }));
        } else {
            setData(prev => ({ ...prev, photo: null, remove_photo: true }));
        }
    };

    const isCEO = auth.user?.roles?.some(role => role.name === 'CEO' || (typeof role === 'string' && role === 'CEO'));

    const targetRoleName = roles.find(r => String(r.id) === String(data.role))?.name;
    // LF-100429 — sem data de nascimento, NIF nem IBAN para a Designer 3D (RGPD).
    const isDesigner = isVisualDesignerRole(roles, data.role);
    const hasVisibleWalletFields = canOverrideWallet && ['Consultant', 'TeamDirector', 'JuniorDistrictDirector'].includes(targetRoleName);
    // The GC commission field is the only editable field a FinancialDirector sees
    // on a Gestora de Crédito, so it has to bring its own submit button along.
    const hasVisibleCreditGcField = canOverrideCreditGcFee && !!creditGcProcessFee;
    const hasVisibleOverrideFields = hasVisibleWalletFields || hasVisibleCreditGcField;

    const handleArchive = () => {
        if (confirm('Tem a certeza que deseja arquivar este utilizador? Esta ação não pode ser desfeita.')) {
            router.post(route('staff.archive', user.id), {}, {
                onSuccess: () => {
                    router.visit(route('staff'));
                },
                onError: (errors) => {
                    console.error('Error archiving user:', Object.keys(errors ?? {}).join(', '));
                }
            });
        }
    };

    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle={readOnly ? user.name : "Editar Utilizador"}
            title={readOnly ? user.name : `Editar ${user.name}`}
        >
            <form onSubmit={handleSubmit} className="flex flex-col gap-y-10">
                <ChooseRoleContainer
                    data={data}
                    roles={roles}
                    handleRoleChoice={handleRoleChoice}
                    errors={errors}
                    onPhotoChange={handlePhotoChange}
                    currentPhoto={user.photo ? `/storage/${user.photo}` : null}
                    roleHistory={roleHistory}
                    userId={user.id}
                    readOnly={readOnly}
                    allowedRoleNames={allowedRoleNames}
                    canEditRole={canEditRole}
                    canManageRoleHistory={canManageRoleHistory}
                    showInlineSubmit={canEditRole && readOnly}
                    processing={processing}
                />

                <PersonalInformationForm
                    data={data}
                    setData={setData}
                    errors={errors}
                    possibleSupervisors={possibleSupervisors}
                    possibleResponsiblePersons={possibleResponsiblePersons}
                    canEditAgentCode={canEditAgentCode}
                    readOnly={readOnly}
                    canViewProfessional={canViewProfessional}
                    showInlineSubmit={readOnly && canEditAgentCode && !hasVisibleOverrideFields}
                    processing={processing}
                    isDesigner={isDesigner}
                />

                {canViewProfessional && (
                    <ProfessionalInformationForm
                        data={data}
                        setData={setData}
                        errors={errors}
                        roles={roles}
                        thresholdHistory={thresholdHistory}
                        userId={user.id}
                        canOverrideWallet={canOverrideWallet}
                        canOverrideCreditGcFee={canOverrideCreditGcFee}
                        creditGcProcessFee={creditGcProcessFee}
                        possibleCreditManagers={possibleCreditManagers}
                        readOnly={readOnly}
                        showInlineSubmit={readOnly && hasVisibleOverrideFields}
                        processing={processing}
                        isDesigner={isDesigner}
                    />
                )}

                {/* Supervision History */}
                {supervisionHistory.length > 0 && (
                    <div className="bg-white rounded-2xl p-6 sm:p-10">
                        <div className="flex items-center gap-2 mb-4">
                            <History size={20} className="text-primary" />
                            <span className="text-primary text-lg font-black">Histórico de Supervisão</span>
                        </div>
                        <table className="w-full text-sm">
                            <thead className="text-xs text-neutral-600 uppercase bg-neutral-50 border-b">
                                <tr>
                                    <th className="px-4 py-2 text-left">Supervisor</th>
                                    <th className="px-4 py-2 text-left">Data Início</th>
                                    <th className="px-4 py-2 text-left">Data Fim</th>
                                    <th className="px-4 py-2 text-left">Estado</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-neutral-50">
                                {supervisionHistory.map((entry) => (
                                    <tr key={entry.id} className="hover:bg-neutral-50">
                                        <td className="px-4 py-2 font-medium">{entry.supervisor_name}</td>
                                        <td className="px-4 py-2 text-neutral-700">
                                            {entry.start_date ? new Date(entry.start_date).toLocaleDateString('pt-PT') : '—'}
                                        </td>
                                        <td className="px-4 py-2 text-neutral-700">
                                            {entry.end_date ? new Date(entry.end_date).toLocaleDateString('pt-PT') : '—'}
                                        </td>
                                        <td className="px-4 py-2">
                                            {entry.is_current ? (
                                                <span className="px-2 py-1 rounded-full text-xs font-medium bg-green-100 text-green-800">Atual</span>
                                            ) : (
                                                <span className="px-2 py-1 rounded-full text-xs font-medium bg-neutral-50 text-neutral-700">Anterior</span>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                <BusinessCardField
                    userId={user.id}
                    has={!!user.has_business_card}
                    canManage={!!user.can_manage_business_card}
                    errors={errors}
                />

                {!readOnly && (
                    <div className="flex justify-between items-center">
                        {isCEO && (
                            <SecondaryButton
                                type="button"
                                onClick={handleArchive}
                                className="!bg-red-600 !hover:bg-red-700 !text-white"
                            >
                                Arquivar Utilizador
                            </SecondaryButton>
                        )}
                        <div className={isCEO ? "ml-auto" : ""}>
                            <PrimaryButton disabled={processing}>
                                {processing ? 'A atualizar...' : 'Atualizar Utilizador'}
                            </PrimaryButton>
                        </div>
                    </div>
                )}

                {/* Supervisor confirmation popup (shown when the agent's role changes).
                    Modal partilhado (LF-100369 B4): Esc e clique fora = Cancelar (repõe o
                    cargo), nunca a meio do pedido. Os botões são type="button" com onClick,
                    por isso o portal fora do <form> não muda nada. */}
                <Modal
                    show={supervisorModalOpen}
                    onClose={cancelSupervisor}
                    closeable={!processing}
                    maxWidth="md"
                    labelledBy="supervisor-confirm-title"
                    panelClassName="mb-0 p-8 flex flex-col gap-y-5"
                >
                            <div className="flex flex-col gap-y-2">
                                <h2 id="supervisor-confirm-title" className="text-primary text-lg font-black">Confirmar Supervisor</h2>
                                <p className="text-sm text-neutral-600">
                                    Alterou o cargo deste agente
                                    {pendingRoleName ? <> para <span className="font-semibold">{pendingRoleName}</span></> : ''}.
                                    Confirme quem é o seu supervisor — ao confirmar, as alterações são guardadas.
                                </p>
                            </div>

                            {willDetachTeam && (
                                <div className="rounded-2xl bg-red-50 border border-red-200 p-4">
                                    <p className="text-sm text-red-800">
                                        <span className="font-semibold">Esta despromoção desfaz a equipa.</span>{' '}
                                        {teamSize === 1
                                            ? '1 pessoa deixa de ter supervisor'
                                            : `${teamSize} pessoas deixam de ter supervisor`}{' '}
                                        e os registos internos de supervisão são fechados. Não sobem
                                        para o superior acima, e voltar a pôr o cargo anterior não
                                        refaz a equipa — teria de ser pessoa a pessoa.
                                    </p>
                                </div>
                            )}

                            <div className="flex flex-col">
                                <label htmlFor="supervisor-confirm-select" className="text-sm text-neutral-700 mb-1">Supervisor</label>
                                <select
                                    id="supervisor-confirm-select"
                                    value={pendingSupervisor}
                                    onChange={(e) => setPendingSupervisor(e.target.value)}
                                    className={cn(fieldClass(), "mt-1 w-full")}
                                >
                                    {/* Same wording as the Supervisor selector above,
                                        so the confirmation modal and the form do not
                                        name the same state two different ways. */}
                                    <option value="">Sem Supervisor(a) atribuído(a)</option>
                                    {possibleSupervisors.map((person, i) => (
                                        <option key={i} value={person.id}>
                                            {person.name}{person.role ? ` - ${person.role}` : ''}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div className="flex justify-end gap-3 pt-2">
                                <SecondaryButton
                                    type="button"
                                    onClick={cancelSupervisor}
                                >
                                    Cancelar
                                </SecondaryButton>
                                <PrimaryButton type="button" disabled={processing} onClick={confirmSupervisor}>
                                    {processing ? 'A guardar...' : 'Confirmar e Guardar'}
                                </PrimaryButton>
                            </div>
                </Modal>
            </form>

            {/* LF-1411 — fora do <form> da ficha (um <form> dentro de outro não é HTML válido): o Enter na data grava o curso, não a ficha. */}
            {pdeadsCourse && <PdeadsCourseSection userId={user.id} course={pdeadsCourse} />}
            {payFlags && <PayFlagsSection userId={user.id} payFlags={payFlags} />}
            {emailVerification && <EmailVerificationSection userId={user.id} verification={emailVerification} />}
        </GenericResponsibilityLayout>
    );
}
