import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { needsNewDelivery, awaitsValidation, traineePurgeNotice, traineePurgedDeliveryBadge, contractPurgeNotice, signedContractFootnote } from '@/Utils/idDocumentPurge';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { FaArrowLeft } from 'react-icons/fa';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';

/**
 * LF-100170 — O Meu Contrato (área do formando).
 *
 * Mostra o estado do contrato de consultor: minuta gerada → entrega do
 * contrato assinado + BI/CC → validação pela Academia. O upload substitui a
 * entrega anterior enquanto ninguém validou.
 *
 * LF-1161 — `readOnly`: quem já foi convertido continua a abrir esta página
 * para ler o histórico do seu contrato e a eliminação da cópia do BI/CC. Nada
 * aqui lhe oferece uma ação que já não se aplica (minuta, BI/CC, entrega).
 */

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

// Convertido por outra via (sem passar pela validação do contrato): o processo
// do contrato fechou-se com a conversão, não ficou à espera de uma entrega.
const CLOSED_BY_CONVERSION = { label: 'Processo encerrado — acesso à plataforma atribuído', color: 'bg-neutral-200 text-neutral-700' };

const STATUS = {
    generated: { label: 'Minuta disponível — falta a sua entrega', color: 'bg-blue-100 text-blue-800' },
    submitted: { label: 'Entregue — aguarda validação da Academia', color: 'bg-yellow-100 text-yellow-800' },
    rejected: { label: 'Entrega rejeitada — volte a submeter', color: 'bg-red-100 text-red-800' },
    validated: { label: 'Validado — acesso à plataforma atribuído', color: 'bg-green-100 text-green-800' },
};

function Step({ number, title, done, active }) {
    const ring = done
        ? 'bg-green-600 text-white'
        : active
            ? 'bg-primary text-white'
            : 'bg-neutral-200 text-neutral-600';
    return (
        <div className="flex items-center gap-3">
            <span className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-sm font-bold ${ring}`}>
                {done ? '✓' : number}
            </span>
            <span className={`text-sm ${active || done ? 'font-semibold text-neutral-900' : 'text-neutral-500'}`}>{title}</span>
        </div>
    );
}

// LF-1509 — tipo do campo no formulário de confirmação.
const INPUT_TYPES = { data_nascimento: 'date', validade_cc: 'date', email: 'email', telemovel: 'tel' };

// LF-1509 — porque é que um campo só se mostra. O email liga a inscrição à
// conta do formando: o servidor ignora-o sempre, mesmo que venha no pedido.
const READ_ONLY_HINTS = {
    email: 'É o email da sua inscrição. Para o alterar, contacte a Academia.',
    iban: 'Para alterar o IBAN, contacte a Academia.',
};

/**
 * LF-1509 (parte 2) — antes de descarregar a minuta, o formando confirma os
 * dados que ela vai levar. Só aparece quando falta algum campo ou algum foi
 * lido da cópia do Cartão de Cidadão que entregou na candidatura; esses vêm
 * marcados para os conferir. O que gravar fica na sua inscrição e a minuta é
 * gerada de novo com esses dados.
 */
export function ConfirmContractData({ confirmation }) {
    const fields = confirmation?.fields || [];
    const form = useForm(Object.fromEntries(fields.map((f) => [f.key, f.value || ''])));
    const anyFromCc = fields.some((f) => f.from_cc);

    const submit = (e) => {
        e.preventDefault();
        const editable = new Set(fields.filter((f) => f.editable).map((f) => f.key));
        form.transform((data) => Object.fromEntries(Object.entries(data).filter(([key]) => editable.has(key))));
        form.post(route('academy.trainee.contract.confirm'), { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6" aria-labelledby="confirm-data-title">
            <h3 id="confirm-data-title" className="text-lg font-semibold mb-1">Confirme os seus dados antes de descarregar a minuta</h3>
            <p className="text-sm text-neutral-700 mb-4">
                A minuta do contrato de consultor é preenchida com estes dados. Complete os que estão em falta e corrija o que não estiver certo.
                {anyFromCc && ' Os campos assinalados foram lidos da cópia do Cartão de Cidadão que entregou na inscrição: confirme-os com atenção.'}
            </p>

            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                {fields.map((f) => (
                    <div key={f.key} data-field={f.key}>
                        <TextInput
                            id={`confirm-${f.key}`}
                            name={f.key}
                            type={INPUT_TYPES[f.key] || 'text'}
                            title={f.label}
                            noUppercase
                            value={form.data[f.key] ?? ''}
                            onChange={(e) => form.setData(f.key, e.target.value)}
                            disabled={!f.editable}
                            required={f.editable}
                            aria-describedby={f.from_cc ? `confirm-${f.key}-cc` : undefined}
                            errorMessage={form.errors[f.key]}
                        />
                        {f.from_cc && (
                            <p id={`confirm-${f.key}-cc`} className="text-xs text-amber-800 mt-1">Lido do Cartão de Cidadão — confirme.</p>
                        )}
                        {!f.editable && READ_ONLY_HINTS[f.key] && (
                            <p className="text-xs text-neutral-500 mt-1">{READ_ONLY_HINTS[f.key]}</p>
                        )}
                    </div>
                ))}
            </div>

            <p className="text-xs text-neutral-500 mt-4">
                Os dados ficam guardados na sua inscrição na Academia e servem para preencher o contrato.
            </p>

            <div className="mt-4">
                <PrimaryButton type="submit" disabled={form.processing}>
                    {form.processing ? 'A gravar…' : 'Confirmar dados e atualizar a minuta'}
                </PrimaryButton>
            </div>
        </form>
    );
}

export default function Contract({ auth, trainee, contract, limits, readOnly = false, confirmation = null }) {
    const { flash, errors: pageErrors } = usePage().props;
    const [showReplace, setShowReplace] = useState(false);

    const form = useForm({
        signed_contract: null,
        id_document: null,
    });

    const status = contract?.status;
    // Espelha AcademyConsultantContract::acceptsSubmission(): um contrato cujos
    // ficheiros já saíram do disco (LF-1159) não aceita entregas — não há minuta.
    const contractPurged = !! contract?.contract_purged_at;
    const acceptsSubmission = !readOnly && contract && !contract.contract_purged_at && ['generated', 'submitted', 'rejected'].includes(status);
    // LF-100185 — quando a cópia do BI/CC expirou sem decisão, a entrega deixou
    // de ser validável: o formulário abre já (não escondido atrás do "Enganei-me
    // — substituir a entrega"), porque a única saída é entregar de novo.
    const mustDeliverAgain = !readOnly && needsNewDelivery(status, contract?.id_document_purge_reason, contractPurged);
    // LF-1509 — sem dados confirmados não há minuta para assinar, logo nada para entregar.
    const showForm = acceptsSubmission && !confirmation && (status !== 'submitted' || showReplace || mustDeliverAgain);
    // A delivery that lost its ID copy is no longer "aguarda validação".
    const statusBadge = readOnly && status !== 'validated'
        ? CLOSED_BY_CONVERSION
        : traineePurgedDeliveryBadge(status, contract?.id_document_purge_reason, contractPurged) || STATUS[status];
    // Em leitura, o percurso e as instruções de entrega só fazem sentido para quem
    // chegou ao fim pela validação; quem foi convertido à mão nunca os percorreu.
    const showJourney = !readOnly || status === 'validated';

    const submit = (e) => {
        e.preventDefault();
        form.post(route('academy.trainee.contract.submit'), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setShowReplace(false);
            },
        });
    };

    const fileUrl = (kind) => route('academy.trainee.contract.file', kind);

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={<h2 className="font-semibold text-xl text-neutral-800 leading-tight">O Meu Contrato</h2>}
        >
            <Head title="O Meu Contrato" />

            <div className="py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                    {/* LF-100255 — navegação de regresso ao início do formando. */}
                    <Link
                        href={route('homepage')}
                        className="inline-flex items-center gap-2 text-sm font-semibold text-neutral-500 hover:text-primary transition-colors"
                    >
                        <FaArrowLeft /> Voltar ao Início
                    </Link>
                    {flash?.success && (
                        <div className="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">
                            {flash.success}
                        </div>
                    )}
                    {pageErrors?.error && (
                        <div className="bg-red-50 border border-red-200 text-red-800 rounded-lg p-4 text-sm">
                            {pageErrors.error}
                        </div>
                    )}

                    {/* Percurso */}
                    {showJourney && (
                    <div className="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6">
                        <h3 className="text-lg font-semibold mb-4">Do teste ao acesso à plataforma</h3>
                        <div className="grid grid-cols-1 sm:grid-cols-4 gap-4">
                            <Step number={1} title="Testes aprovados" done={!!contract} active={!contract} />
                            <Step number={2} title="Descarregar e assinar a minuta" done={['submitted', 'validated'].includes(status) && !mustDeliverAgain} active={status === 'generated' || status === 'rejected' || mustDeliverAgain} />
                            <Step number={3} title="Devolver contrato + BI/CC" done={['submitted', 'validated'].includes(status) && !mustDeliverAgain} active={status === 'generated' || status === 'rejected' || mustDeliverAgain} />
                            <Step number={4} title="Validação pela Academia" done={status === 'validated'} active={status === 'submitted' && !mustDeliverAgain} />
                        </div>
                    </div>
                    )}

                    {!contract && (
                        <div className="bg-blue-50 border border-blue-200 rounded-lg p-4 sm:p-6">
                            <p className="font-semibold text-blue-900 mb-1">Ainda não há contrato disponível.</p>
                            <p className="text-sm text-blue-800">
                                O contrato de consultor é gerado automaticamente, já preenchido com os dados da sua inscrição,
                                assim que concluir com aproveitamento os testes de avaliação da Academia. Receberá um email nessa altura.
                            </p>
                            {trainee?.status === 'completed' && (
                                <p className="text-sm text-blue-800 mt-2">A sua formação já consta como concluída — fale com a Academia se precisar do contrato.</p>
                            )}
                        </div>
                    )}

                    {contract && (
                        <>
                            {/* Estado */}
                            <div className="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6">
                                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                                    <div>
                                        <h3 className="text-lg font-semibold">Contrato de consultor</h3>
                                        <p className="text-xs text-neutral-500 mt-1">Minuta gerada em {formatDate(contract.generated_at)}</p>
                                    </div>
                                    <span className={`px-3 py-1 rounded-full text-xs font-semibold ${statusBadge?.color || 'bg-neutral-100 text-neutral-800'}`}>
                                        {statusBadge?.label || status}
                                    </span>
                                </div>

                                <div className="mt-4 flex flex-wrap gap-2">
                                    {!readOnly && contract.has_contract && !confirmation && (
                                        <a href={fileUrl('minuta')} target="_blank" rel="noopener noreferrer">
                                            <PrimaryButton type="button">Descarregar a minuta (PDF)</PrimaryButton>
                                        </a>
                                    )}
                                    {contract.has_signed_contract && (
                                        <a href={fileUrl('assinado')} target="_blank" rel="noopener noreferrer">
                                            <SecondaryButton type="button">Ver o contrato que enviei</SecondaryButton>
                                        </a>
                                    )}
                                    {!readOnly && contract.has_id_document && (
                                        <a href={fileUrl('identificacao')} target="_blank" rel="noopener noreferrer">
                                            <SecondaryButton type="button">Ver o BI/CC que enviei</SecondaryButton>
                                        </a>
                                    )}
                                </div>

                                {showJourney && status === 'generated' && !confirmation && (
                                    <p className="text-sm text-neutral-700 mt-4">
                                        Confira os seus dados na minuta, assine-a, digitalize-a em PDF e devolva-a abaixo juntamente com uma cópia do seu BI/CC.
                                        A Academia vai conferir a assinatura contra o documento antes de lhe dar acesso à plataforma.
                                    </p>
                                )}

                                {showJourney && status === 'submitted' && (
                                    <div className="mt-4 text-sm text-neutral-700">
                                        {contractPurged ? (
                                            // Não há ninguém à espera de validar: os ficheiros saíram do
                                            // disco. E o botão de substituir a entrega era um beco — abria
                                            // um formulário que o acceptsSubmission() recusa.
                                            <p>Entrega recebida em <strong>{formatDate(contract.submitted_at)}</strong>, mas já não há nada para validar: o contrato foi eliminado.</p>
                                        ) : mustDeliverAgain ? (
                                            <p>Entrega recebida em <strong>{formatDate(contract.submitted_at)}</strong>, mas já não pode ser validada sem a cópia do BI/CC.</p>
                                        ) : (
                                            <p>Entrega recebida em <strong>{formatDate(contract.submitted_at)}</strong>. Aguarda a validação da assinatura pela Academia.</p>
                                        )}
                                        {!showReplace && !mustDeliverAgain && awaitsValidation(status, contractPurged) && (
                                            <button type="button" onClick={() => setShowReplace(true)} className="mt-2 text-primary underline text-sm">
                                                Enganei-me — substituir a entrega
                                            </button>
                                        )}
                                    </div>
                                )}

                                {showJourney && status === 'rejected' && (
                                    <div className="mt-4 bg-red-50 border border-red-200 rounded-lg p-4 text-sm">
                                        <p className="font-semibold text-red-800">A Academia rejeitou a entrega em {formatDate(contract.rejected_at)}{contract.rejecter?.name ? ` (${contract.rejecter.name})` : ''}.</p>
                                        <p className="text-red-800 mt-1"><span className="font-medium">Motivo:</span> {contract.rejection_reason || '-'}</p>
                                        <p className="text-red-700 mt-2">Corrija o que foi indicado e volte a submeter os dois ficheiros.</p>
                                    </div>
                                )}

                                {status === 'validated' && (
                                    <div className="mt-4 bg-green-50 border border-green-200 rounded-lg p-4 text-sm text-green-800">
                                        Assinatura validada em {formatDate(contract.validated_at)}{contract.validator?.name ? ` por ${contract.validator.name}` : ''}. Bem-vindo(a) à L&F.
                                    </div>
                                )}

                                {/* LF-1159 — o contrato de quem não foi convertido também tem prazo. */}
                                {contract.contract_purged_at && (
                                    <p className="mt-4 text-sm text-neutral-600">
                                        O contrato foi <strong>eliminado em {formatDay(contract.contract_purged_at)}</strong>: {contractPurgeNotice(contract.contract_purge_reason)}
                                    </p>
                                )}

                                {/* LF-100185 — a cópia do BI/CC não fica guardada depois de conferida. */}
                                {contract.id_document_purged_at && (
                                    <p className={`mt-4 text-sm ${needsNewDelivery(status, contract.id_document_purge_reason, contractPurged) ? 'text-amber-800' : 'text-neutral-600'}`}>
                                        A cópia do seu BI/CC foi <strong>eliminada em {formatDay(contract.id_document_purged_at)}</strong>: {traineePurgeNotice(contract.id_document_purge_reason, contractPurged)}
                                    </p>
                                )}
                            </div>

                            {/* LF-1509 — confirmação dos dados antes da minuta */}
                            {!readOnly && confirmation && <ConfirmContractData confirmation={confirmation} />}

                            {/* Entrega */}
                            {showForm && (
                                <form onSubmit={submit} className="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6" encType="multipart/form-data">
                                    <h3 className="text-lg font-semibold mb-1">Devolver o contrato assinado</h3>
                                    <p className="text-xs text-neutral-500 mb-4">
                                        Contrato assinado em PDF; BI/CC em PDF, JPG ou PNG. Máximo {limits?.max_mb || 16}MB por ficheiro.
                                        Uma nova entrega substitui a anterior.
                                    </p>

                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                        <div>
                                            <label htmlFor="signed_contract" className="block text-sm font-medium text-neutral-700 mb-1">
                                                Contrato assinado (PDF) <span className="text-red-600">*</span>
                                            </label>
                                            <input
                                                id="signed_contract"
                                                type="file"
                                                accept="application/pdf,.pdf"
                                                onChange={(e) => form.setData('signed_contract', e.target.files?.[0] || null)}
                                                className="block w-full text-sm text-neutral-700 file:mr-3 file:rounded-full file:border-0 file:bg-primary file:px-4 file:py-2 file:text-sm file:font-semibold file:text-white hover:file:opacity-90"
                                            />
                                            {form.errors.signed_contract && <p className="text-xs text-red-600 mt-1">{form.errors.signed_contract}</p>}
                                        </div>
                                        <div>
                                            <label htmlFor="id_document" className="block text-sm font-medium text-neutral-700 mb-1">
                                                Cópia do BI/CC (PDF, JPG ou PNG) <span className="text-red-600">*</span>
                                            </label>
                                            <input
                                                id="id_document"
                                                type="file"
                                                accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png"
                                                onChange={(e) => form.setData('id_document', e.target.files?.[0] || null)}
                                                className="block w-full text-sm text-neutral-700 file:mr-3 file:rounded-full file:border-0 file:bg-primary file:px-4 file:py-2 file:text-sm file:font-semibold file:text-white hover:file:opacity-90"
                                            />
                                            {form.errors.id_document && <p className="text-xs text-red-600 mt-1">{form.errors.id_document}</p>}
                                        </div>
                                    </div>

                                    <p className="text-xs text-neutral-500 mt-4">
                                        A cópia do BI/CC serve apenas para conferir a assinatura do contrato: fica em área privada da plataforma e é eliminada
                                        assim que a Academia decidir (ou ao fim do prazo de retenção, se a entrega nunca chegar a ser decidida). {signedContractFootnote(contractPurged)}
                                    </p>

                                    <div className="mt-4 flex flex-wrap gap-2">
                                        <PrimaryButton type="submit" disabled={form.processing || !form.data.signed_contract || !form.data.id_document}>
                                            {form.processing ? 'A enviar…' : 'Enviar contrato e BI/CC'}
                                        </PrimaryButton>
                                        {/* Cancelling only closes a voluntary replacement; a delivery that must be sent again has nothing to go back to. */}
                                        {status === 'submitted' && !mustDeliverAgain && (
                                            <SecondaryButton type="button" onClick={() => setShowReplace(false)}>Cancelar</SecondaryButton>
                                        )}
                                    </div>
                                </form>
                            )}
                        </>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
