import React, { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import { purgeReasonLabel, needsNewDelivery, academyPurgedDeliveryBadge, contractPurgeReasonLabel, signedContractFootnote } from '@/Utils/idDocumentPurge';

/**
 * LF-100170 — secção "Contrato de Consultor" na página do formando (Academia / CEO).
 *
 * Mostra o estado, abre os três ficheiros (minuta, contrato assinado, BI/CC) e,
 * quando há uma entrega completa, oferece Validar (= converter em consultor e
 * dar acesso) ou Rejeitar com motivo. A decisão fica registada com quem e quando.
 */

const roleLabels = {
    Consultant: 'Consultor(a)',
    TeamDirector: 'Diretor(a) de Equipa',
    JuniorDistrictDirector: 'Diretor(a) de Distrito Júnior',
};

const cargoToRole = {
    'Consultor': 'Consultant',
    'Diretor de Equipa': 'TeamDirector',
    'Diretor Distrito Júnior': 'JuniorDistrictDirector',
};

const STATUS = {
    generated: { label: 'Minuta enviada — aguarda entrega do formando', color: 'bg-blue-100 text-blue-800' },
    submitted: { label: 'Entregue — aguarda validação', color: 'bg-yellow-100 text-yellow-800' },
    rejected: { label: 'Rejeitado — aguarda nova entrega', color: 'bg-red-100 text-red-800' },
    validated: { label: 'Validado — convertido', color: 'bg-green-100 text-green-800' },
};

const formatDate = (value) => {
    if (!value) return '-';
    const d = new Date(value);
    return isNaN(d) ? '-' : d.toLocaleString('pt-PT', { dateStyle: 'short', timeStyle: 'short' });
};

const formatDay = (value) => {
    if (!value) return '-';
    const d = new Date(value);
    return isNaN(d) ? '-' : d.toLocaleDateString('pt-PT', { dateStyle: 'short' });
};

export default function ConsultantContractReview({ trainee, contract, nextAgentCode }) {
    const { errors } = usePage().props;
    const [mode, setMode] = useState(null); // null | 'validate' | 'reject'
    const [targetRole, setTargetRole] = useState(cargoToRole[trainee.candidate?.cargo_pretendido] || 'Consultant');
    const [agentCode, setAgentCode] = useState(trainee.user?.agent_code || nextAgentCode || '');
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    // LF-100652 — o Validar só abre depois de o revisor abrir o contrato assinado
    // e o BI/CC NESTA versão da entrega: se os ficheiros mudarem, o token novo
    // zera isto e é preciso voltar a abri-los.
    const [opened, setOpened] = useState({ token: null, kinds: [] });

    if (!contract) {
        return (
            <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                <h3 className="text-lg font-semibold mb-2">Contrato de Consultor</h3>
                <p className="text-sm text-neutral-600">
                    Ainda não foi gerado. A minuta pré-preenchida é criada automaticamente quando o formando conclui com aproveitamento os testes de avaliação de todos os módulos.
                </p>
            </div>
        );
    }

    const fileUrl = (kind) => route('academy.trainees.contract.file', [trainee.id, kind])
        + (contract.review_token ? `?review_token=${encodeURIComponent(contract.review_token)}` : '');
    const markOpened = (kind) => setOpened((o) => ({
        token: contract.review_token,
        kinds: o.token === contract.review_token ? [...new Set([...o.kinds, kind])] : [kind],
    }));
    const reviewedFiles = opened.token === contract.review_token
        && opened.kinds.includes('assinado') && opened.kinds.includes('identificacao');
    const awaitsDecision = contract.status === 'submitted' && contract.has_signed_contract && contract.has_id_document;
    // A delivery that lost its ID copy before any decision is no longer "aguarda validação".
    const statusBadge = academyPurgedDeliveryBadge(contract.status, contract.id_document_purge_reason, !! contract.contract_purged_at) || STATUS[contract.status];

    const validate = () => {
        if (!targetRole || !agentCode) return;
        setBusy(true);
        router.post(route('academy.trainees.contract.validate', trainee.id), { target_role: targetRole, agent_code: agentCode, review_token: contract.review_token }, {
            preserveScroll: true,
            onSuccess: () => setMode(null),
            onFinish: () => setBusy(false),
        });
    };

    const reject = () => {
        if (!reason.trim()) return;
        setBusy(true);
        router.post(route('academy.trainees.contract.reject', trainee.id), { reason, review_token: contract.review_token }, {
            preserveScroll: true,
            onSuccess: () => { setMode(null); setReason(''); },
            onFinish: () => setBusy(false),
        });
    };

    return (
        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 mb-4">
                <h3 className="text-lg font-semibold">Contrato de Consultor</h3>
                <span className={`px-3 py-1 rounded-full text-xs font-semibold ${statusBadge?.color || 'bg-neutral-100 text-neutral-800'}`}>
                    {statusBadge?.label || contract.status}
                </span>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 text-sm mb-4">
                <div>
                    <p className="text-neutral-500">Minuta gerada</p>
                    <p className="font-medium">{formatDate(contract.generated_at)}</p>
                </div>
                <div>
                    <p className="text-neutral-500">Entrega do formando</p>
                    <p className="font-medium">{formatDate(contract.submitted_at)}</p>
                </div>
                <div>
                    <p className="text-neutral-500">Decisão</p>
                    {contract.status === 'validated' && (
                        <p className="font-medium text-green-800">Validado em {formatDate(contract.validated_at)}{contract.validator?.name ? ` por ${contract.validator.name}` : ''}{contract.target_role ? ` → ${roleLabels[contract.target_role] || contract.target_role}` : ''}</p>
                    )}
                    {contract.status === 'rejected' && (
                        <p className="font-medium text-red-800">Rejeitado em {formatDate(contract.rejected_at)}{contract.rejecter?.name ? ` por ${contract.rejecter.name}` : ''}</p>
                    )}
                    {!['validated', 'rejected'].includes(contract.status) && <p className="font-medium">—</p>}
                </div>
            </div>

            {contract.status === 'rejected' && contract.rejection_reason && (
                <div className="bg-red-50 border border-red-200 rounded-lg p-3 text-sm text-red-800 mb-4">
                    <span className="font-medium">Motivo da rejeição:</span> {contract.rejection_reason}
                </div>
            )}

            <div className="flex flex-wrap gap-2 mb-4">
                {contract.has_contract && (
                    <a href={fileUrl('minuta')} target="_blank" rel="noopener noreferrer">
                        <SecondaryButton type="button">Ver minuta</SecondaryButton>
                    </a>
                )}
                {contract.has_signed_contract ? (
                    <a href={fileUrl('assinado')} onClick={() => markOpened('assinado')} onAuxClick={() => markOpened('assinado')} target="_blank" rel="noopener noreferrer">
                        <SecondaryButton type="button">Ver contrato assinado</SecondaryButton>
                    </a>
                ) : (
                    <span className="text-xs text-neutral-500 self-center">
                        {contract.contract_purged_at ? 'Contrato assinado: eliminado (retenção)' : 'Contrato assinado: ainda não entregue'}
                    </span>
                )}
                {contract.has_id_document && (
                    <a href={fileUrl('identificacao')} onClick={() => markOpened('identificacao')} onAuxClick={() => markOpened('identificacao')} target="_blank" rel="noopener noreferrer">
                        <SecondaryButton type="button">Ver BI/CC</SecondaryButton>
                    </a>
                )}
                {!contract.has_id_document && !contract.id_document_purged_at && (
                    <span className="text-xs text-neutral-500 self-center">BI/CC: ainda não entregue</span>
                )}
            </div>

            {/* LF-1159 — o contrato de quem nunca foi convertido não fica sem prazo. */}
            {contract.contract_purged_at && (
                <div className="bg-neutral-50 border border-neutral-200 rounded-lg p-3 text-sm text-neutral-700 mb-4">
                    <p className="font-medium text-neutral-900">
                        Contrato eliminado em {formatDay(contract.contract_purged_at)}
                        {contractPurgeReasonLabel(contract.contract_purge_reason) ? ` — ${contractPurgeReasonLabel(contract.contract_purge_reason)}` : ''}.
                    </p>
                    <p className="mt-1 text-xs text-neutral-500">
                        A minuta e o contrato assinado guardam NIF, número de CC, morada e IBAN; sem conversão em consultor não há
                        finalidade que justifique guardá-los (RGPD, LF-1159). Para retomar, o formando tem de voltar a ser aprovado num teste da Academia: é essa aprovação que gera a minuta nova.
                    </p>
                </div>
            )}

            {contract.id_document_purged_at && (
                <div className="bg-neutral-50 border border-neutral-200 rounded-lg p-3 text-sm text-neutral-700 mb-4">
                    <p className="font-medium text-neutral-900">
                        Cópia do BI/CC eliminada em {formatDay(contract.id_document_purged_at)}
                        {purgeReasonLabel(contract.id_document_purge_reason) ? ` — ${purgeReasonLabel(contract.id_document_purge_reason)}` : ''}.
                    </p>
                    {contract.validated_at && (
                        <p className="mt-1">
                            Documento conferido por {contract.validator?.name || 'a Academia'} em {formatDate(contract.validated_at)}.
                        </p>
                    )}
                    {!contract.validated_at && contract.rejected_at && (
                        <p className="mt-1">
                            Entrega conferida e rejeitada por {contract.rejecter?.name || 'a Academia'} em {formatDate(contract.rejected_at)}.
                        </p>
                    )}
                    {needsNewDelivery(contract.status, contract.id_document_purge_reason, !! contract.contract_purged_at) && (
                        <p className="mt-1 font-medium text-amber-800">
                            A entrega já não pode ser validada nem rejeitada sem a cópia do BI/CC: peça ao formando uma nova entrega.
                        </p>
                    )}
                    <p className="mt-1 text-xs text-neutral-500">
                        O documento de identificação só é guardado para conferir a assinatura do contrato (RGPD, LF-100185). {signedContractFootnote(!! contract.contract_purged_at)}
                    </p>
                </div>
            )}

            {errors?.error && (
                <div className="bg-red-50 border border-red-200 rounded-lg p-3 text-sm text-red-800 mb-4">{errors.error}</div>
            )}

            {awaitsDecision && mode === null && (
                <div className="flex flex-wrap gap-2">
                    <button
                        type="button"
                        onClick={() => setMode('validate')}
                        className="inline-flex items-center justify-center px-4 py-2 bg-green-600 hover:bg-green-700 border border-transparent rounded-2xl font-semibold text-white text-sm focus:outline-none focus:ring-2 focus:ring-green-500 focus:ring-offset-2 transition"
                    >
                        Validar assinatura e converter
                    </button>
                    <button
                        type="button"
                        onClick={() => setMode('reject')}
                        className="inline-flex items-center justify-center px-4 py-2 bg-red-600 hover:bg-red-700 border border-transparent rounded-2xl font-semibold text-white text-sm focus:outline-none focus:ring-2 focus:ring-red-500 focus:ring-offset-2 transition"
                    >
                        Rejeitar
                    </button>
                </div>
            )}

            {awaitsDecision && mode === 'validate' && (
                <div className="border border-green-200 bg-green-50 rounded-lg p-4">
                    <p className="text-sm text-green-900 mb-3">
                        Confirma que a assinatura no contrato corresponde ao BI/CC entregue. Ao validar, o formando passa ao cargo escolhido, recebe o código de agente e ganha acesso à plataforma. Fica registado quem validou e quando.
                    </p>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label className="block text-sm font-medium text-neutral-700 mb-1">Cargo de destino</label>
                            <select value={targetRole} onChange={(e) => setTargetRole(e.target.value)} className="w-full border-neutral-300 rounded-lg shadow-sm text-sm">
                                {Object.entries(roleLabels).map(([value, label]) => (
                                    <option key={value} value={value}>{label}</option>
                                ))}
                            </select>
                            {errors?.target_role && <p className="text-xs text-red-600 mt-1">{errors.target_role}</p>}
                        </div>
                        <div>
                            <label className="block text-sm font-medium text-neutral-700 mb-1">Código de agente</label>
                            <input type="text" value={agentCode} onChange={(e) => setAgentCode(e.target.value)} className="w-full border-neutral-300 rounded-lg shadow-sm text-sm" maxLength={50} />
                            {errors?.agent_code && <p className="text-xs text-red-600 mt-1">{errors.agent_code}</p>}
                        </div>
                    </div>
                    <div className="mt-4 flex flex-wrap gap-2">
                        <PrimaryButton type="button" onClick={validate} disabled={busy || !targetRole || !agentCode || !reviewedFiles}>
                            {busy ? 'A validar…' : 'Confirmar validação'}
                        </PrimaryButton>
                        {!reviewedFiles && <span className="text-xs text-amber-800 self-center">Abra o contrato assinado e o BI/CC antes de validar.</span>}
                        <SecondaryButton type="button" onClick={() => setMode(null)} disabled={busy}>Cancelar</SecondaryButton>
                    </div>
                </div>
            )}

            {awaitsDecision && mode === 'reject' && (
                <div className="border border-red-200 bg-red-50 rounded-lg p-4">
                    <label className="block text-sm font-medium text-neutral-700 mb-1">Motivo da rejeição (o formando recebe este texto)</label>
                    <textarea value={reason} onChange={(e) => setReason(e.target.value)} rows={3} className="w-full border-neutral-300 rounded-lg shadow-sm text-sm" placeholder="Ex.: a assinatura não corresponde ao BI; falta a última página do contrato; cópia do BI ilegível." />
                    {errors?.reason && <p className="text-xs text-red-600 mt-1">{errors.reason}</p>}
                    <div className="mt-4 flex flex-wrap gap-2">
                        <button
                            type="button"
                            onClick={reject}
                            disabled={busy || reason.trim().length < 5}
                            className="inline-flex items-center justify-center px-4 py-2 bg-red-600 hover:bg-red-700 disabled:opacity-50 border border-transparent rounded-2xl font-semibold text-white text-sm transition"
                        >
                            {busy ? 'A rejeitar…' : 'Confirmar rejeição'}
                        </button>
                        <SecondaryButton type="button" onClick={() => setMode(null)} disabled={busy}>Cancelar</SecondaryButton>
                    </div>
                </div>
            )}

            {contract.status === 'generated' && (
                <p className="text-sm text-neutral-600">À espera de o formando devolver o contrato assinado e a cópia do BI/CC pela sua área.</p>
            )}
        </div>
    );
}
