import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router, usePage } from "@inertiajs/react";
import { PersonIcon } from "@/Components/Icons";
import { useCallback, useState, useEffect, useRef, useMemo } from "react";
import { FaCheck, FaBars, FaFile, FaPlus, FaSpinner, FaArrowLeft, FaTimes, FaEye, FaGlobe, FaChevronDown, FaEnvelope } from "react-icons/fa";
import { Trash2 } from "lucide-react";
import ProcessManagementSideMenu from "@/Components/ProcessManagement/ProcessManagementSideMenu";
import { useSimulationMapPdfGenerator } from "@/Components/ProcessManagement/SimulationMapPdfGenerator";
import { handleToast } from "@/Components/toast";
import DeleteConfirmationDialog from "@/Components/DeleteConfirmationDialog";
import Modal from "@/Components/Modal";
import { Button } from "@/Components/ui/button";
// LF-100369 F6 — separadores do detalhe (lógica pura, testada em tests/js).
import { availableDetailTabs, tabFromSearch, tabFromHash, effectiveTab, tabForSection, urlWithTab, DETAIL_TABS } from "@/lib/processDetailTabs";
import { replaceUrlKeepingInertia } from "@/lib/inertiaUrl";
import { normaliseCcInput } from "@/lib/bankCc";
import { Tabs, TabsList, TabsTrigger, TabsContent } from "@/Components/ui/tabs";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import { maybeCompressImage } from "@/lib/compressImage";
import { csrfHeaders } from "@/lib/csrfToken";
import { CollapseMemoryProvider, useCollapseMemory } from "@/lib/collapseMemory";
import { loadCollapsed, saveCollapsed, unseenInbound } from "@/lib/whatsappPanel";
import CancelReasonModal from "@/Components/ProcessManagement/CancelReasonModal";
import ClientSubmittedDocsCard, { OtherDocumentsCard } from "@/Components/ProcessManagement/ClientSubmittedDocsCard";
import ExtraDocumentRequestsCard from "@/Components/ProcessManagement/ExtraDocumentRequestsCard";
import ResendDocsRequestModal from "@/Components/ProcessManagement/ResendDocsRequestModal";
import SendToBanksModal from "@/Components/ProcessManagement/SendToBanksModal";
import PropertyDocsCard from "@/Components/ProcessManagement/PropertyDocsCard";
import SendWithoutFineDialog from "@/Components/ProcessManagement/SendWithoutFineDialog";
import BanksCommunicationCard from "@/Components/ProcessManagement/BanksCommunicationCard";
import ProcessEmailCard from "@/Components/ProcessManagement/ProcessEmailCard";
import ProcessTimeline from "@/Components/ProcessManagement/ProcessTimeline";
import ClientEmailPanel from "@/Components/ProcessManagement/ClientEmailPanel";
import MessageTextarea, { MessagePreview } from "@/Components/ProcessManagement/MessageTextarea";
import FileInput from "@/Components/FileInput";
import WhatsAppMedia, { whatsappAttachmentProblem, whatsappSaveCategoryOptions, WHATSAPP_ATTACHMENT_ACCEPT } from "@/Components/ProcessManagement/WhatsAppMedia";
import AssignmentCard from "@/Components/AssignmentCard";
import NotificationChannelCard from "@/Components/ProcessManagement/NotificationChannelCard";
import { financingTypesFor, financingTypeLabel, isCompanyFinancingType } from "@/lib/financingTypes";
import { holdersIntegrityBanner, holderDocsStatusLine, docsBannerAction, DOCS_LINE_PENDING } from "@/lib/processHolderIntegrity";
import axios from "axios";
import { citizenCardFirst } from "@/lib/citizenCardOcr";
import {
    SIM_DEFAULT_BANKS,
    SIM_EXPENSE_ROWS,
    SIM_EXPENSE_KEYS,
    SIM_TOTAL_KEYS,
    SIM_ONETIME_KEYS,
    SIM_RATE_ROWS,
    SIM_VIEWS,
    simRowsForView,
    simParseNum,
    simFmtMoney,
    simFmtPct,
    simSyncRateStructure,
    simCellValueOrNull,
    simRecurringTotalOrNull,
    simOnetimeTotalOrNull,
    simTotalValueOrNull,
    simMissingLabels,
    simTotalKeysForView,
    SIM_RECURRING_FINAL_KEYS,
    SIM_ESCRITURA_TOTAL_KEYS,
    simBuildView,
    simScenarioFromBackend,
    simBlankScenario,
    SIM_SCENARIO_TYPES,
    simFineScenarioLabel,
    simFineScenarioOptions,
    simScenarioLabel,
    simScenarioLabels,
    simScenarioIsFilled,
    simColumnIsFilled,
    simScenarioLike,
    simFilledScenarioCount,
    // LF-1150 — impostos da escritura (IMT + Selo) como valor do CENÁRIO.
    SIM_TAX_KEY,
    simTaxSetCell,
    simTaxCopyToOthers,
    // LF-1163 — IMT + Imposto do Selo calculados por coluna (simulador de crédito).
    SIM_TAX_SOURCE_KEY,
    SIM_TAX_SOURCE_CALCULATED,
    simFinancingTypeHasDeed,
    simDeedTaxAutoTargets,
    simDeedTaxApply,
    simFineApplyCell,
    simDeedTaxLedger,
    SIM_TAB_UID,
    simMatchingScenarioIndex,
    simTokenAfterServerTab,
    simMergeReturnedColumns,
    simScenarioTypeLabel,
    simAppendBankColumn,
    simBankCanonical,
    simBankMatches,
    simBankNormalize,
    simBankIsCurrentLoan,
    simChosenBankColumn,
    simAcquisitionDrift,
    simApplyAcquisition,
    simOrphanedBankNames,
    simRemapSourceFineIds,
    simDraftFineNotice,
    simSendFineWarnings,
    simDpaCompositionFor,
    simDpaPartsToText,
} from '@/lib/simulationMap';
import { useHolderNouns, holderNounsFor } from "@/lib/holderNouns";
import FineSourceWarning from '@/Components/ProcessManagement/FineSourceWarning';
import FineCoverageWarning from '@/Components/ProcessManagement/FineCoverageWarning';
import { fineProcessLoanAmount, fineColumnAmountWarning, fineLoanAmountMismatch, fineAcquisitionConflict, fineBankOptions, fineGroupTargets, fineClampActiveIdx, fineNewScenario, fineOfferColumnName, fineSlotConflicts, fineConflictLabel, fineDefaultOfferLabel, fineTargetColumnIndex, fineColumnHasFine, fineColumnOfferCaption, fineDefaultScenarioName, fineTargetScenarioOptions } from '@/lib/fineReview';
import { filterPartnerOptions, partnerOptionLabel } from '@/lib/businessPartnerSearch';
import { flushSimMapSave } from '@/lib/simMapFlush';
import { buildInsurancePdfBlob, insurancePdfFilename } from "@/Components/ProcessManagement/InsurancePdfGenerator";
// LF-1374 — a navegação da área de crédito leva consigo o estreitamento do URL atual.
import { creditRoute } from "@/lib/creditListScope";
import { BANK_STAGE_LOCKED_TITLE, canSelectStage, isBankStageLocked } from "@/lib/processStageRights";
import { isLeavingFinalStage, leaveFinalStageMessage } from '@/Utils/finalStages';
import { rgpdRejectionHeadline } from "@/lib/rgpdConsentLabels";
import { holderSavedToast } from "@/lib/holderSaveToast";
import { formatEuros } from "@/lib/realEstateProcess";

// RGPD per-holder status pill shown next to each holder card.
// Data-driven: the consent prop is null when no record exists yet (legacy case
// for a 2nd holder of an old proposal — we never backfill those).
function RgpdHolderStatusPill({ consent, onResend, resending, onShowProof, delivery = null }) {
    const nouns = useHolderNouns();
    if (!consent || consent.status === 'missing') {
        return (
            <div className="flex items-center gap-2 px-3 py-2 rounded-lg bg-neutral-100 text-neutral-700 text-xs sm:text-sm">
                <span>⚠️</span>
                <span>Sem pedido de RGPD registado para este {nouns.one} — ver o aviso no topo da página.</span>
            </div>
        );
    }

    if (consent.status === 'signed') {
        // Clickable when proof is available so the gestor can see exactly which
        // data the client consented to (RGPD Art. 7.1 — burden of proof on us).
        const canOpenProof = !!(consent.proof && onShowProof);
        return (
            <button
                type="button"
                onClick={canOpenProof ? onShowProof : undefined}
                disabled={!canOpenProof}
                title={canOpenProof ? 'Ver dados consentidos' : undefined}
                className={`flex w-full items-center justify-between gap-2 px-3 py-2 rounded-lg bg-green-50 text-success text-xs sm:text-sm text-left ${
                    canOpenProof ? 'hover:bg-green-100 cursor-pointer' : 'cursor-default'
                }`}
            >
                <span className="flex items-center gap-2">
                    <span>✅</span>
                    <span>RGPD aceite em <strong>{consent.signed_at_formatted}</strong></span>
                </span>
                {canOpenProof && (
                    <span className="text-success font-semibold whitespace-nowrap">
                        Ver prova →
                    </span>
                )}
            </button>
        );
    }

    if (consent.status === 'rejected') {
        // The proof stays reachable after a withdrawal: the burden of proving
        // what was consented to is still ours (RGPD Art. 7.1), and the gestor
        // may need to see exactly what the client had agreed to before
        // changing their mind. Only offered when a signature actually happened
        // — an expired request never produced one.
        const canOpenProof = !!(consent.proof && onShowProof);
        const Wrapper = canOpenProof ? 'button' : 'div';
        return (
            <Wrapper
                {...(canOpenProof
                    ? { type: 'button', onClick: onShowProof, title: 'Ver dados consentidos' }
                    : {})}
                className={`flex w-full items-center justify-between gap-2 px-3 py-2 rounded-lg bg-red-50 text-danger text-xs sm:text-sm text-left ${
                    canOpenProof ? 'hover:bg-red-100 cursor-pointer' : ''
                }`}
            >
                <span className="flex items-center gap-2">
                    <span>🔴</span>
                    <span>
                        RGPD {consent.rejected_explicit ? 'recusado' : 'expirado'} em
                        {' '}<strong>{consent.rejected_at_formatted}</strong>
                    </span>
                </span>
                {canOpenProof && (
                    <span className="text-danger font-semibold whitespace-nowrap">
                        Ver prova →
                    </span>
                )}
            </Wrapper>
        );
    }

    const isEmailInvalid = consent.status === 'email_invalid';
    const isSuperseded = consent.status === 'superseded';

    return (
        <div className={`flex flex-col sm:flex-row sm:items-center justify-between gap-2 px-3 py-2 rounded-lg text-xs sm:text-sm ${
            isEmailInvalid || isSuperseded ? 'bg-amber-50 text-amber-800' : 'bg-yellow-50 text-yellow-800'
        }`}>
            <div className="flex items-center gap-2">
                <span>{isEmailInvalid || isSuperseded ? '⚠️' : '🟡'}</span>
                {isEmailInvalid ? (
                    // O pedido pode não ter saído por o endereço ser inválido
                    // ou por avaria de envio (LF-100145) — a cópia não culpa o
                    // email, porque nem sempre é ele o responsável.
                    <span>O pedido não foi enviado — confirma o email acima e reenvia.</span>
                ) : isSuperseded ? (
                    <span>Email alterado — pedido anterior obsoleto.</span>
                ) : (
                    <span>Aguarda assinatura desde <strong>{consent.sent_at_formatted}</strong></span>
                )}
            </div>
            {onResend && (
                <div className="flex flex-col items-start sm:items-end gap-0.5">
                    <Button variant="dark" className="whitespace-nowrap" size="sm"
                        type="button"
                        onClick={onResend}
                        disabled={resending}

                    >
                        {resending ? 'A enviar…' : (isSuperseded || isEmailInvalid ? 'Enviar novo pedido' : 'Reenviar pedido')}
                    </Button>
                    {/* Uma linha, não um modal: reenviar é barato e reversível, e
                        um diálogo numa ação de rotina é atrito que se aprende a
                        despachar sem ler. */}
                    {deliveryNote(delivery, true) && (
                        <span className="text-xs font-normal opacity-80 whitespace-nowrap">
                            {deliveryNote(delivery, true)}
                        </span>
                    )}
                </div>
            )}
        </div>
    );
}

// Proof-of-consent modal. Opens when the gestor clicks the green "RGPD aceite"
// pill. Restyled (LF-225) to the "DESIGN DE DOCUMENTOS" XD (RGPD páginas 1–2):
// a branded, print-ready A4 document that stands in as the client's consent
// proof (RGPD Art. 7.1 — burden of proof on us). "Imprimir" uses the browser's
// native print dialog so the gestor can save a PDF locally without server-side
// generation.
//
// Data notes: the "Histórico de Consentimento Granular" table renders two
// finalidades. "Intermediação de Crédito e Seguros" is Autorizado once the
// consent is signed (the mandatory act the client accepted). "Comunicações de
// Marketing" reflects the client's REAL granular answer, read from
// proof.marketing_consent: true → Autorizado, false → Não Autorizado, null →
// Não recolhido (consents that predate the granular-marketing feature). The
// document inventory is a flat list because required documents carry no category
// metadata yet — the XD's Pessoal/Financeira/Patrimonial grouping needs that
// field before it can render.
function RgpdConsentProofModal({ consent, onClose }) {
    // Declaração legal a partir da fonte única (LF-100167): a entidade e o número
    // de registo no Banco de Portugal vinham escritos à mão aqui, e nomeavam a
    // entidade do grupo — a que está registada na ASF como agente de seguros —
    // em vez da que detém o registo de intermediário de crédito. Sem cópia de
    // recurso, de propósito: se a prop não chegar, a declaração fica visivelmente
    // ausente em vez de silenciosamente desatualizada.
    const ci = usePage().props.creditIntermediary;

    if (!consent?.proof) return null;
    const { proof, holder_name, is_first_holder, holder_label, rejected_at_formatted, rejected_explicit } = consent;
    // LF-1494: «Sócio-gerente N» on a company process; the server numbers them.
    const holderTab = holder_label || (is_first_holder ? '1º Titular' : '2º Titular');
    // A prova continua acessível depois de o titular retirar o consentimento — a
    // prova do Art. 7.º continua a ser nossa. Mas então tem de DIZER que foi
    // retirado: sem isto o documento afirmava, no presente, uma autorização que
    // já não existe.
    const withdrawn = !!rejected_at_formatted;

    const handlePrint = () => {
        window.print();
    };

    // Locator stamped in the printed footer so a paper/PDF copy can be traced back
    // to the live process page. Sem o ?tab= do separador (LF-100369 F6): o
    // endereço impresso é o do processo, não o da vista em que se estava.
    const processUrl = (() => {
        if (typeof window === 'undefined') return '';
        const u = new URL(window.location.href);
        u.hash = '';
        u.searchParams.delete('tab');
        return u.toString();
    })();

    const ConsentRow = ({ label, value }) => (
        <div className="flex items-center justify-between gap-4 px-5 py-3.5 border-b border-neutral-100 last:border-0">
            <dt className="font-bold text-neutral-900 text-sm">{label}</dt>
            <dd className="text-right text-neutral-600 text-sm break-all">{value || '—'}</dd>
        </div>
    );

    // Full-bleed footer pinned to the bottom of every printed page (XD RGPD 1–2).
    // Screen-hidden; the print stylesheet reveals and absolute-positions it.
    // A secção, não «Página X de N»: o total estava escrito à mão como 2, mas o
    // inventário de documentos da §5 cresce com o tipo de financiamento e pode
    // empurrar para uma terceira folha — e aí a folha 3 dizia «Página 2 de 2».
    // A etiqueta da secção continua verdadeira em qualquer paginação.
    const ProofFooter = ({ section }) => (
        <div className="rgpd-proof-footer hidden bg-primary text-white text-center px-8 py-3 rounded-b-2xl">
            <p className="text-xs">
                Este registo serve como prova do consentimento dado pelo cliente ao abrigo do RGPD
            </p>
            <p className="mt-1 text-xs text-neutral-300 break-all">
                {processUrl ? `${processUrl} · ` : ''}Processo N° GC {proof.process_gc ?? '—'} · {section}
            </p>
        </div>
    );

    // O Modal partilhado (Headless UI) desenha-se num portal no <body>, irmão do
    // #app do Inertia, e é isso que deixa a folha de impressão esconder a app
    // inteira e ficar só com as páginas da prova. O painel leva a classe
    // `rgpd-print-panel` e o diálogo é apanhado por `:has()` para a impressão
    // lhe tirar o posicionamento fixo, o fundo escuro e o bloqueio de scroll.
    return (
        <Modal
            show
            onClose={onClose}
            maxWidth="3xl"
            labelledBy="rgpd-proof-title"
            panelClassName="rgpd-print-panel my-auto"
        >
            {/* Print-only CSS: hide the app behind the modal, neutralise the
                overlay, force A4 and honour the section page-break. */}
            <style>{`
                @media print {
                    @page { size: A4; margin: 0; }
                    #app { display: none !important; }
                    /* O Headless UI bloqueia o scroll da página (overflow: hidden
                       no <html>) enquanto o diálogo está aberto; na impressão isso
                       podia cortar a segunda folha. */
                    html, body { overflow: visible !important; height: auto !important; }
                    [role="dialog"]:has(.rgpd-print-panel) {
                        position: static !important;
                        display: block !important;
                        overflow: visible !important;
                        padding: 0 !important;
                    }
                    [role="dialog"]:has(.rgpd-print-panel) > [aria-hidden="true"] {
                        display: none !important;
                    }
                    .rgpd-print-panel {
                        box-shadow: none !important;
                        border-radius: 0 !important;
                        max-width: none !important;
                        width: 100% !important;
                        margin: 0 !important;
                        overflow: visible !important;
                        transform: none !important;
                    }
                    /* Browsers default "Background graphics" OFF when printing, which
                       would drop the gold band, table headers and black footer and
                       render the white text near-invisible. Force colour fidelity. */
                    #rgpd-proof-printable,
                    #rgpd-proof-printable * {
                        -webkit-print-color-adjust: exact;
                        print-color-adjust: exact;
                    }
                    #rgpd-proof-printable {
                        box-shadow: none !important;
                        border-radius: 0 !important;
                        max-width: none !important;
                        width: 100% !important;
                        margin: 0 !important;
                    }
                    .rgpd-page-break { break-before: page; page-break-before: always; }
                    /* Each page section fills a full A4 sheet so its footer can pin to
                       the bottom of every printed page (XD full-bleed footer). */
                    .rgpd-proof-page {
                        position: relative;
                        min-height: 297mm;
                        padding-bottom: 26mm;
                        box-sizing: border-box;
                    }
                    .rgpd-proof-footer {
                        display: block !important;
                        position: absolute;
                        bottom: 0;
                        left: 0;
                        right: 0;
                    }
                }
            `}</style>
            <div
                className="bg-white w-full"
                id="rgpd-proof-printable"
            >
                {/* Toolbar — screen only */}
                <div className="flex justify-end gap-2 p-4 border-b border-neutral-100 print:hidden">
                    <Button
                        type="button"
                        onClick={handlePrint}
                        variant="dark" size="md"
                    >
                        Imprimir / Guardar PDF
                    </Button>
                    <button
                        type="button"
                        onClick={onClose}
                        className="ml-1 text-neutral-600 hover:text-neutral-700"
                        aria-label="Fechar"
                    >
                        <FaTimes className="w-4 h-4" />
                    </button>
                </div>

                {/* ============ PÁGINA 1 ============ */}
                <div className="rgpd-proof-page px-8 sm:px-12 pt-10 pb-8 text-neutral-900">
                    {/* Cabeçalho institucional + logótipo */}
                    <div className="flex items-start justify-between gap-6">
                        <p className="text-lg font-bold leading-snug max-w-[80%]">
                            {ci ? (
                                <>
                                    {ci.entity}{' '}
                                    <span className="font-normal">
                                        (Intermediário de Crédito registado no Banco de Portugal sob o n.º{' '}
                                        {ci.bdpRegistrationNumber})
                                    </span>
                                </>
                            ) : null}
                        </p>
                        <img src="/img/logo-black.png" alt="Grupo L&F" className="w-20 h-auto flex-shrink-0" />
                    </div>

                    {/* Faixa-título */}
                    <div id="rgpd-proof-title" className="mt-6 inline-block rounded-full bg-accent px-6 py-2.5">
                        <span className="text-accent-foreground text-xl font-extrabold">
                            Prova de consentimento –{' '}
                        </span>
                        <span className="text-accent-foreground text-xl font-medium">
                            Processo N° GC {proof.process_gc ?? '—'}
                        </span>
                    </div>

                    <p className="mt-4 text-sm text-neutral-600">
                        Aceite em{' '}
                        <span className="font-bold text-accent-ink">{proof.signed_at_formatted}</span>
                        {proof.financing_type ? (
                            <>
                                {' · '}Tipo de financiamento:{' '}
                                <span className="font-bold text-neutral-700">{financingTypeLabel(proof.financing_type)}</span>
                            </>
                        ) : null}
                    </p>

                    {/* Carimbo da revogação. Sem isto o documento ficava a afirmar
                        uma autorização em vigor para quem já a tinha retirado. */}
                    {withdrawn && (
                        <p className="mt-3 rounded-lg border border-red-200 bg-red-50 px-4 py-2.5 text-sm font-bold text-danger">
                            Consentimento {rejected_explicit ? 'retirado' : 'expirado'} em{' '}
                            {rejected_at_formatted}. Este registo documenta a autorização que existiu e
                            deixou de vigorar nessa data.
                        </p>
                    )}

                    {/* 1. Intermediário de Crédito (LF-1476): a prova vai para os
                        bancos; o consultor não é intermediário de crédito e não
                        aparece aqui. */}
                    <p className="mt-6 text-base">
                        <span className="font-bold">1. Intermediário de Crédito:</span>{' '}
                        <span className="text-neutral-700">
                            Liberdade Financeira, Lda
                            {proof.credit_manager_name ? ` · Gestora responsável: ${proof.credit_manager_name}` : ''}
                        </span>
                    </p>

                    {/* 2. Identificação do Titular */}
                    <h4 className="mt-5 text-base font-bold">
                        2. Identificação do Titular dos Dados Consentidos:
                    </h4>
                    <div className="mt-3 rounded-2xl border border-neutral-100 shadow-sm overflow-hidden">
                        <div className="inline-block rounded-t-2xl bg-accent px-5 py-2 text-accent-foreground font-bold text-sm">
                            {holderTab}
                        </div>
                        <dl>
                            <ConsentRow label="Nome" value={proof.client_name} />
                            <ConsentRow label="NIF" value={proof.client_nif} />
                            <ConsentRow label="Email" value={proof.client_email} />
                            <ConsentRow label="Contacto telefónico" value={proof.client_phone} />
                        </dl>
                    </div>

                    {/* LF-1494: company credit — the managing partner signs in their
                        own name, representing the company as it was at signing. */}
                    {proof.company?.name && (
                        <div className="mt-3 rounded-xl border border-gray-100 shadow-sm overflow-hidden">
                            <div className="inline-block rounded-t-xl bg-accent px-5 py-2 text-white font-bold text-sm">
                                Empresa representada
                            </div>
                            <dl>
                                <ConsentRow label="Empresa" value={proof.company.name} />
                                <ConsentRow label="NIF da empresa" value={proof.company.nif} />
                                <ConsentRow label="Email da empresa" value={proof.company.email} />
                            </dl>
                        </div>
                    )}

                    {/* 3. Histórico de Consentimento Granular */}
                    <h4 className="mt-6 text-base font-bold">3. Histórico de Consentimento Granular</h4>
                    <div className="mt-3 overflow-hidden rounded-2xl border border-neutral-100">
                        <div className="flex bg-accent text-accent-foreground text-sm font-bold">
                            <div className="w-1/2 px-4 py-3">Finalidade do Tratamento</div>
                            <div className="w-1/4 px-4 py-3">Estado do Consentimento</div>
                            <div className="w-1/4 px-4 py-3">Artigo Legal do Fundamento</div>
                        </div>
                        {/* Two finalidades, each with a single source of truth:
                            • Intermediação — Autorizado once the consent is signed
                              (the mandatory act the client accepted), and RETIRADO
                              once he withdrew. It used to be a static "[ X ]
                              Autorizado" that survived the withdrawal untouched.
                            • Comunicações de Marketing — the REAL granular answer
                              read from proof.marketing_consent (true → Autorizado,
                              false → Não Autorizado, null → Não recolhido for
                              consents that predate this feature), plus what the
                              marketing register says today. Never a fabricated
                              static value. */}
                        <div className="flex text-sm">
                            <div className="w-1/2 px-4 py-4 text-neutral-700">
                                Intermediação de Crédito e Seguros: Autorização para recolha, tratamento
                                e transmissão dos dados e documentos às instituições financeiras e
                                seguradoras mutuantes parceiras.
                            </div>
                            <div className="w-1/4 px-4 py-4 space-y-2">
                                <p className="font-bold">[ X ] Autorizado</p>
                                <p>[&nbsp;&nbsp;] Não Autorizado</p>
                                {withdrawn && (
                                    <p className="text-xs font-bold text-danger">
                                        Retirado em {rejected_at_formatted}
                                    </p>
                                )}
                            </div>
                            <div className="w-1/4 px-4 py-4 text-neutral-700">
                                Regulamento Geral sobre a Proteção de Dados
                            </div>
                        </div>
                        <div className="flex text-sm border-t border-neutral-100">
                            <div className="w-1/2 px-4 py-4 text-neutral-700">
                                Comunicações de Marketing: Autorização, opcional e independente, para
                                utilização dos contactos no envio de novidades, campanhas e ofertas do
                                Grupo L&F.
                            </div>
                            <div className="w-1/4 px-4 py-4 space-y-2">
                                {proof.marketing_consent === true ? (
                                    <>
                                        <p className="font-bold">[ X ] Autorizado</p>
                                        <p>[&nbsp;&nbsp;] Não Autorizado</p>
                                    </>
                                ) : proof.marketing_consent === false ? (
                                    <>
                                        <p>[&nbsp;&nbsp;] Autorizado</p>
                                        <p className="font-bold">[ X ] Não Autorizado</p>
                                    </>
                                ) : (
                                    <p className="text-neutral-600">Não recolhido</p>
                                )}
                                {/* O que o registo operacional diz HOJE, ao lado do
                                    que foi respondido na assinatura. Vence sempre o
                                    mais recente: uma anulação de subscrição
                                    posterior não deixa este documento a afirmar o
                                    contrário do que o registo já sabe. */}
                                {proof.marketing_registry?.withdrawn_at_formatted ? (
                                    <p className="text-xs font-bold text-danger">
                                        Subscrição anulada em{' '}
                                        {proof.marketing_registry.withdrawn_at_formatted}
                                    </p>
                                ) : proof.marketing_registry && !proof.marketing_registry.confirmed_at_formatted ? (
                                    <p className="text-xs text-neutral-600">
                                        Por confirmar pelo titular
                                    </p>
                                ) : null}
                            </div>
                            <div className="w-1/4 px-4 py-4 text-neutral-700">
                                Consentimento (Art. 6.º, n.º 1, al. a) do RGPD)
                            </div>
                        </div>
                    </div>

                    {/* 4. Declaração de Vinculação */}
                    {/* CGU = the existing public page /condicoes-gerais (route
                        'terms-of-use') — L&F hold-closing decision, Francisco 28/08.
                        The public signing page (RgpdConsent.jsx) links both the
                        Política de Privacidade and the CGU, so this declaration is
                        collected at signing time. */}
                    <h4 className="mt-6 text-base font-bold">
                        4. Declaração de Vinculação à Política de Privacidade
                    </h4>
                    <p className="mt-2 text-sm text-neutral-700 leading-relaxed">
                        O titular acima identificado declara que tomou conhecimento, leu e aceitou
                        expressamente as{' '}
                        <a
                            href={route('terms-of-use')}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="font-bold text-accent-ink underline"
                        >
                            Condições Gerais de Utilização
                        </a>{' '}
                        e a{' '}
                        <a
                            href={route('privacy-policy')}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="font-bold text-accent-ink underline"
                        >
                            Política de Privacidade
                        </a>{' '}
                        do Grupo L&F vigentes. Mais se declara que o consentimento para o tratamento
                        dos dados foi obtido de forma livre, específica e informada no momento da
                        submissão digital do pedido, de acordo com o Artigo 7.º, n.º 1 do RGPD.
                    </p>

                    <ProofFooter section="Consentimento" />
                </div>

                {/* ============ PÁGINA 2 ============ */}
                <div className="rgpd-proof-page rgpd-page-break px-8 sm:px-12 pt-10 pb-8 text-neutral-900">
                    {/* 5. Inventário de Documentos Abrangidos */}
                    {Array.isArray(proof.documents) && proof.documents.length > 0 && (
                        <>
                            <h4 className="text-base font-bold">5. Inventário de Documentos Abrangidos</h4>
                            <div className="mt-3 rounded-2xl border border-neutral-100 shadow-sm overflow-hidden">
                                <div className="inline-block rounded-t-2xl bg-accent px-5 py-2 text-accent-foreground font-bold text-sm">
                                    Documentos Abrangidos
                                </div>
                                <ul>
                                    {proof.documents.map((doc, i) => (
                                        <li
                                            key={i}
                                            className="flex items-center justify-between gap-4 px-5 py-3.5 border-b border-neutral-100 last:border-0"
                                        >
                                            <span className="font-bold text-neutral-900 text-sm">{doc.title}</span>
                                            <span className="text-right text-neutral-600 text-sm">
                                                {doc.satisfied
                                                    ? (doc.files && doc.files.length > 0
                                                        ? `Entregue — ${doc.files.join(', ')}`
                                                        : 'Entregue')
                                                    : 'A submeter (ainda não entregue)'}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                            {proof.docs_submitted && proof.docs_submitted_at_formatted && (
                                <p className="mt-2 text-xs text-neutral-600">
                                    Documentos submetidos em{' '}
                                    <strong>{proof.docs_submitted_at_formatted}</strong>
                                </p>
                            )}
                        </>
                    )}
                    {/* LF-1494: a type whose documents are paused has no list yet;
                        the section stays so the proof keeps its numbering. */}
                    {!(Array.isArray(proof.documents) && proof.documents.length > 0) && proof.documents_paused && (
                        <>
                            <h4 className="text-base font-bold">5. Inventário de Documentos Abrangidos</h4>
                            <div className="mt-3 rounded-xl border border-gray-100 shadow-sm overflow-hidden">
                                <div className="inline-block rounded-t-xl bg-accent px-5 py-2 text-white font-bold text-sm">
                                    Documentos Abrangidos
                                </div>
                                <p className="px-5 py-3.5 text-sm text-gray-500">
                                    A lista de documentos será indicada pela gestora de crédito quando o banco a enviar.
                                </p>
                            </div>
                        </>
                    )}

                    {/* 6. Salvaguarda Legal e Direitos */}
                    {/* Retention is stated as POLICY (per the Política de
                        Privacidade), never as an operational guarantee — automated
                        enforcement of the retention schedule does not exist yet and
                        is tracked as LF-100135 (L&F hold-closing decision,
                        Francisco 28/08). Do not reword this into an assertion that
                        deletion happens. */}
                    <h4 className="mt-6 text-base font-bold">6. Salvaguarda Legal e Direitos</h4>
                    <p className="mt-3 text-sm text-neutral-700 leading-relaxed">
                        <span className="font-bold">Prazo de Conservação:</span> Os dados recolhidos para
                        efeitos de intermediação estão sujeitos aos prazos de conservação previstos na{' '}
                        <a
                            href={route('privacy-policy')}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="font-bold text-accent-ink underline"
                        >
                            Política de Privacidade
                        </a>{' '}
                        do Grupo L&F (secção «Conservação dos Dados»): o período necessário às
                        finalidades para que foram recolhidos e os prazos legais aplicáveis. A
                        eliminação dos dados e os efeitos da revogação do consentimento pelo titular
                        regem-se pela mesma política.
                    </p>
                    <p className="mt-3 text-sm text-neutral-700 leading-relaxed">
                        <span className="font-bold">Exercício de Direitos:</span> É garantido ao titular o
                        direito de acesso, retificação, limitação ou apagamento ("direito ao esquecimento")
                        dos seus dados pessoais. Para exercer estes direitos ou retirar este consentimento,
                        o titular deverá enviar um pedido por escrito para o e-mail:
                        financiamento@lfimovida.pt ou clicar no link de retirada de consentimento
                        disponível no email.
                    </p>
                    <p className="mt-3 text-sm text-neutral-700 leading-relaxed">
                        <span className="font-bold">Autoridade de Controlo:</span> O titular tem o direito de
                        apresentar reclamação diretamente junto da Comissão Nacional de Proteção de Dados
                        (CNPD) através do endereço{' '}
                        <a href="https://www.cnpd.pt/" className="font-bold text-accent-ink underline">
                            https://www.cnpd.pt/
                        </a>
                        .
                    </p>

                    <ProofFooter section="Documentos e direitos" />
                </div>

                {/* Rodapé — screen only (each printed page carries its own pinned
                    footer via <ProofFooter> above). */}
                <div className="bg-primary text-white text-center text-xs px-8 py-4 rounded-b-2xl print:hidden">
                    <p>Este registo serve como prova do consentimento dado pelo cliente ao abrigo do RGPD</p>
                </div>
            </div>
        </Modal>
    );
}

// Contact Card Component
function ContactCard({ title, name, phone, email, emissionDate, extraPeople = [] }) {
    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm w-full lg:w-auto lg:min-w-[200px] xl:min-w-[240px]">
            <h3 className="text-base font-bold text-neutral-900 mb-4">{title}</h3>
            <div className="flex items-start gap-3">
                <div className="bg-accent rounded-full w-10 h-10 sm:w-12 sm:h-12 flex items-center justify-center flex-shrink-0">
                    <PersonIcon className="w-6 h-6 text-neutral-900" />
                </div>
                <div className="flex flex-col gap-1">
                    <p className="text-neutral-900 font-medium text-sm sm:text-base">{name}</p>
                    <p className="text-neutral-700 text-xs sm:text-sm">{phone}</p>
                    <p className="text-neutral-700 text-xs sm:text-sm">{email}</p>
                    {emissionDate && (
                        <p className="text-neutral-600 text-xs mt-1">
                            Emitido em: {emissionDate}
                        </p>
                    )}
                </div>
            </div>
            {extraPeople.map((person) => (
                <div key={person.label} className="mt-4 pt-3 border-t border-neutral-200" data-testid={`contact-extra-${person.label}`}>
                    <p className="text-neutral-600 text-xs font-semibold uppercase">{person.label}</p>
                    <p className="text-neutral-900 font-medium text-sm">{person.name}</p>
                    {person.phone && <p className="text-neutral-700 text-xs sm:text-sm">{person.phone}</p>}
                    {person.email && <p className="text-neutral-700 text-xs sm:text-sm">{person.email}</p>}
                </div>
            ))}
        </div>
    );
}

// Website Submission Card Component
function WebsiteSubmissionCard() {
    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm w-full lg:w-auto lg:min-w-[200px] xl:min-w-[240px]">
            <h3 className="text-base font-bold text-neutral-900 mb-4">Origem do pedido</h3>
            <div className="flex items-start gap-3">
                <div className="bg-accent rounded-full w-10 h-10 sm:w-12 sm:h-12 flex items-center justify-center flex-shrink-0">
                    <FaGlobe className="w-5 h-5 text-neutral-900" />
                </div>
                <div className="flex flex-col gap-1">
                    <p className="text-neutral-900 font-medium text-sm sm:text-base">Formulário público do website</p>
                    <p className="text-neutral-600 text-xs">Pedido submetido pelo próprio cliente — sem consultor associado.</p>
                </div>
            </div>
        </div>
    );
}

// Responsible Person Card Component
// When isAlsoSubmitter is true, combines "Responsável" and "Submetido por" into one card
function ResponsibleCard({ responsible, isAlsoSubmitter = false, emissionDate }) {
    if (!responsible) return null;
    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm w-full lg:w-auto lg:min-w-[200px] xl:min-w-[240px]">
            <h3 className="text-base font-bold text-neutral-900 mb-4">
                {isAlsoSubmitter ? 'Responsável / Submetido por' : 'Responsável pelo Processo'}
            </h3>
            <div className="flex items-start gap-3">
                <div className="bg-accent rounded-full w-10 h-10 sm:w-12 sm:h-12 flex items-center justify-center flex-shrink-0">
                    <PersonIcon className="w-6 h-6 text-neutral-900" />
                </div>
                <div className="flex flex-col gap-1">
                    <p className="text-neutral-900 font-medium text-sm sm:text-base">{responsible.name || 'N/A'}</p>
                    <p className="text-neutral-700 text-xs sm:text-sm">{responsible.phone || 'N/A'}</p>
                    <p className="text-neutral-700 text-xs sm:text-sm">{responsible.email || 'N/A'}</p>
                    {responsible.assigned_at && (
                        <p className="text-neutral-600 text-xs mt-1">
                            Responsável desde: {responsible.assigned_at}
                        </p>
                    )}
                    {isAlsoSubmitter && emissionDate && (
                        <p className="text-neutral-600 text-xs mt-1">
                            Emitido em: {emissionDate}
                        </p>
                    )}
                </div>
            </div>
        </div>
    );
}

// Gestor(a) de Crédito Card (LF-148 — assignment-based model)
// Shows the GC assigned to this process; unassigned ones render "Por atribuir"
// and sit in the triage queue. Assigner roles (CEO/CreditManager anywhere, DDJ
// in his structure — permissions.canAssignGc) get a select to (re)assign;
// everyone else sees the name read-only. The assignment history (who changed
// what, when) is collapsible under the card.
function GcManagerCard({ gcManager, canAssign = false, gcOptions = [], proposalId, history = [], hasResponsible = true, canReassign = false }) {
    const [isEditing, setIsEditing] = useState(false);
    const [isSaving, setIsSaving] = useState(false);
    const [historyExpanded, setHistoryExpanded] = useState(false);
    const [selectedId, setSelectedId] = useState(gcManager?.id ? String(gcManager.id) : "");
    // Offer to make the freshly assigned GC the process responsible too — only
    // when nobody holds that role yet and the current user may actually set it.
    const [offerResponsible, setOfferResponsible] = useState(null);
    const [savingResponsible, setSavingResponsible] = useState(false);

    const handleSave = () => {
        // Bail out when nothing is picked: an empty credit_manager_id is read by
        // the backend as "hand it back to the Super Gestor(a)", so saving the
        // untouched placeholder would silently reassign the process instead of
        // leaving it in the "Por atribuir" queue.
        if (!proposalId || !selectedId) return;
        setIsSaving(true);
        const assignedGc = gcOptions.find((gc) => String(gc.id) === String(selectedId)) || null;
        router.post(route('process.update-credit-manager', { id: proposalId }), {
            credit_manager_id: selectedId ? Number(selectedId) : null,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setIsEditing(false);
                handleToast({ message: 'Gestor(a) de Crédito atualizada', type: 'success' });
                if (assignedGc && !hasResponsible && canReassign) {
                    setOfferResponsible(assignedGc);
                }
            },
            onError: (errors) => {
                const firstError = Object.values(errors)[0];
                handleToast({
                    type: 'error',
                    message: 'Não foi possível atribuir',
                    description: firstError || 'Tente novamente.',
                });
            },
            onFinish: () => setIsSaving(false),
        });
    };

    const confirmResponsible = () => {
        if (!proposalId || !offerResponsible) return;
        setSavingResponsible(true);
        router.patch(route('process.update-assignment', { id: proposalId }), {
            assigned_id: offerResponsible.id,
        }, {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'Responsável definido', type: 'success' }),
            onError: () => handleToast({ type: 'error', message: 'Não foi possível definir o responsável' }),
            onFinish: () => {
                setSavingResponsible(false);
                setOfferResponsible(null);
            },
        });
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm w-full lg:w-auto lg:min-w-[200px] xl:min-w-[240px]">
            <Modal
                show={!!offerResponsible}
                onClose={() => setOfferResponsible(null)}
                closeable={!savingResponsible}
                maxWidth="md"
                labelledBy="gc-offer-responsible-title"
            >
                {offerResponsible && (
                    <div className="p-5 sm:p-6">
                        <h2 id="gc-offer-responsible-title" className="text-xl font-bold text-neutral-900 mb-2">Definir também como responsável?</h2>
                        <p className="text-neutral-700 text-sm sm:text-base">
                            Este processo ainda não tem responsável atribuído. Queres que <strong>{offerResponsible.name}</strong> fique também como responsável pelo acompanhamento?
                        </p>
                        <div className="flex justify-end gap-2 mt-5">
                            <Button variant="ghost"
                                type="button"
                                onClick={() => setOfferResponsible(null)}
                                disabled={savingResponsible}

                            >
                                Agora não
                            </Button>
                            <Button
                                type="button"
                                onClick={confirmResponsible}
                                disabled={savingResponsible}
                                variant="dark" size="md"
                            >
                                {savingResponsible ? 'A guardar…' : 'Sim, definir'}
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>
            <div className="flex items-center justify-between gap-2 mb-4">
                <h3 className="text-base font-bold text-neutral-900">Gestor(a) de Crédito</h3>
                {canAssign && !isEditing && (
                    <button
                        type="button"
                        onClick={() => {
                            setSelectedId(gcManager?.id ? String(gcManager.id) : "");
                            setIsEditing(true);
                        }}
                        className="text-xs font-bold text-accent-ink hover:underline whitespace-nowrap"
                    >
                        {gcManager ? 'Alterar' : 'Atribuir'}
                    </button>
                )}
            </div>
            {isEditing ? (
                <div className="flex flex-col gap-2">
                    <select
                        value={selectedId}
                        onChange={(e) => setSelectedId(e.target.value)}
                        className={cn(fieldClass(), "w-full")}
                    >
                        {/* No "unassign" option: assigning is a one-way triage step, so
                            handing a process back means picking the Super Gestor(a)
                            explicitly — she heads the list. The placeholder is disabled
                            and gates the save button, because posting an empty value
                            would reassign to her silently. */}
                        <option value="" disabled>Selecionar…</option>
                        {gcOptions.map((gc) => (
                            <option key={gc.id} value={String(gc.id)}>{gc.name}</option>
                        ))}
                    </select>
                    <div className="flex gap-2">
                        <Button
                            type="button"
                            onClick={handleSave}
                            disabled={isSaving || !selectedId}
                            variant="primary" size="sm"
                        >
                            {isSaving ? 'A guardar...' : 'Guardar'}
                        </Button>
                        <Button variant="secondary" size="sm"
                            type="button"
                            onClick={() => setIsEditing(false)}
                            disabled={isSaving}

                        >
                            Cancelar
                        </Button>
                    </div>
                </div>
            ) : (
                <div className="flex items-start gap-3">
                    <div className="bg-accent rounded-full w-10 h-10 sm:w-12 sm:h-12 flex items-center justify-center flex-shrink-0">
                        <PersonIcon className="w-6 h-6 text-neutral-900" />
                    </div>
                    {/* min-w-0 lets the long email wrap instead of forcing the card wider */}
                    <div className="flex flex-col gap-1 min-w-0">
                        {gcManager ? (
                            <>
                                <p className="text-neutral-900 font-medium text-sm sm:text-base break-words">{gcManager.name}</p>
                                <p className="text-neutral-700 text-xs sm:text-sm">{gcManager.phone}</p>
                                <p className="text-neutral-700 text-xs sm:text-sm break-words">{gcManager.email}</p>
                            </>
                        ) : (
                            /* Empty means "not triaged yet" — website submissions, plus
                               any legacy process created before assignment-on-create. */
                            <p className="text-neutral-900 font-medium text-sm sm:text-base">Por atribuir</p>
                        )}
                    </div>
                </div>
            )}
            {history.length > 0 && (
                <div className="mt-4 pt-3 border-t border-neutral-100">
                    <button
                        type="button"
                        onClick={() => setHistoryExpanded((v) => !v)}
                        aria-expanded={historyExpanded}
                        className="w-full flex items-center justify-between text-left text-xs font-bold text-neutral-700 hover:text-neutral-900"
                    >
                        <span>Histórico de atribuições ({history.length})</span>
                        <FaChevronDown className={`w-3 h-3 text-neutral-600 transition-transform ${historyExpanded ? 'rotate-180' : ''}`} />
                    </button>
                    {historyExpanded && (
                        // Timeline rather than a flat list: the entries are a sequence,
                        // and the rule keeps them readable once there are several.
                        //
                        // The card is shrink-to-fit, so whatever is widest inside it
                        // sets its width. The "de X → para Y" lines are far longer than
                        // the contact block, so before this cap opening the history
                        // stretched the card and re-flowed the whole row. Capping the
                        // list (not the card) keeps the collapsed card at its natural
                        // width and wraps the history inside it. max-h scrolls a long
                        // history instead of growing past the sibling cards.
                        //
                        // The cap is lg-only: below that the card is w-full and the
                        // history should use all of it, not sit in a narrow strip.
                        <ul className="mt-3 space-y-3 w-full lg:max-w-[240px] max-h-52 overflow-y-auto pr-1">
                            {history.map((h, i) => (
                                <li key={i} className="border-l-2 border-neutral-200 pl-3">
                                    {/* An automatic row is labelled "Automático" rather
                                        than carrying a name: nobody chose this GC, so
                                        putting a person there would read as a decision
                                        they never made. The reason it fired is not
                                        repeated here — an agent's default names the
                                        creator, and a website submission names the
                                        origin, both already on the adjacent cards. The
                                        full sentence stays on the status-history record. */}
                                    <p className="text-xs text-neutral-600 leading-tight break-words">
                                        {h.at_formatted}
                                        {!h.automatic && h.by_name ? ` · ${h.by_name}` : ''}
                                    </p>
                                    {/* "Automático" was a grey suffix on the timestamp,
                                        the same weight as the "de" line right below it.
                                        Stacked, the eye read the origin as the label of
                                        the entry and the badge went unnoticed — client
                                        feedback 2026-07-29: "aparece Por atribuir, mas
                                        devia aparecer Automático". A badge makes it a
                                        property of the entry rather than more grey text.
                                        Same green pill the pending-side card uses, so
                                        "Automático" looks the same wherever it appears. */}
                                    {h.automatic && (
                                        <span className="inline-block mt-1 text-xs font-semibold px-2 py-0.5 rounded-full bg-green-100 text-success">
                                            Automático
                                        </span>
                                    )}
                                    {/* Origin and destination on their own lines: the
                                        column is narrow, and an inline arrow ends up
                                        stranded mid-wrap. Both are now labelled — the
                                        bare arrow left the first line looking like a
                                        state rather than where the process came from.
                                        The destination carries the weight, it is the
                                        part being read.

                                        An empty origin says "Sem gestor(a) atribuído(a)"
                                        and no longer "Por atribuir": that phrase is what
                                        the card prints for the *current* state, and
                                        seeing it inside the history is what made the
                                        entry ambiguous in the first place. */}
                                    <p className="mt-1 text-xs text-neutral-600 leading-snug break-words">
                                        <span className="text-neutral-600">De: </span>
                                        {h.from || 'Sem gestor(a) atribuído(a)'}
                                    </p>
                                    <p className="text-xs font-semibold text-neutral-900 leading-snug break-words">
                                        <span className="font-normal text-neutral-600">Para: </span>
                                        {h.to || 'Sem gestor(a) atribuído(a)'}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}

// Parceiro(a) de Negócio Card (LF-242 / decisão de 13/08)
// The partner is a reusable CONTACT (memória de contactos, como os bancos) —
// not a platform user. When none is associated the card shows a quiet empty
// state (LF-100111) and only renders at all for users who can assign one. The
// credit team (permissions.canAssignPartner) can pick an existing contact from
// the memory OR add a new one inline (nome/email/telefone); everyone else sees
// the current partner read-only. The channel note composer can then direct a
// note (email) to this partner.
function BusinessPartnerCard({ partner, canAssign = false, partnerOptions = [], proposalId }) {
    const [isEditing, setIsEditing] = useState(false);
    const [isSaving, setIsSaving] = useState(false);
    const [selectedId, setSelectedId] = useState(partner?.id ? String(partner.id) : "");
    // "Novo contacto" inline mode — mirrors the bank contacts flow: the new
    // partner is persisted in the contacts memory (updateOrCreate by email) so
    // it can be reused on other processes.
    const [isNew, setIsNew] = useState(false);
    const [newPartner, setNewPartner] = useState({ name: "", email: "", phone: "", nif: "" });
    // Pesquisa client-side na memória de contactos (LF-1105) — a lista vem
    // completa do controller (sem paginação), por isso filtramos aqui por
    // nome/email/telefone, sem sensibilidade a acentos.
    const [partnerSearch, setPartnerSearch] = useState("");

    const startEditing = () => {
        setSelectedId(partner?.id ? String(partner.id) : "");
        setIsNew(false);
        setNewPartner({ name: "", email: "", phone: "", nif: "" });
        setPartnerSearch("");
        setIsEditing(true);
    };

    // Matching rules (accents, phone digits, the kept selection) live in
    // @/lib/businessPartnerSearch. matchCount excludes the selected partner the
    // list keeps, so the "no results" message still shows while one is selected.
    const {
        options: filteredPartnerOptions,
        matchCount: partnerMatchCount,
        query: partnerQuery,
    } = filterPartnerOptions(partnerOptions, partnerSearch, selectedId);

    const handleSave = () => {
        if (!proposalId) return;
        const payload = isNew
            ? { new_partner: { name: newPartner.name.trim(), email: newPartner.email.trim(), phone: newPartner.phone.trim() || null, nif: newPartner.nif.trim() || null } }
            // Empty string clears the association (allowed — a process may have
            // no partner).
            : { business_partner_id: selectedId ? Number(selectedId) : null };
        setIsSaving(true);
        router.post(route('process.update-business-partner', { id: proposalId }), payload, {
            preserveScroll: true,
            onSuccess: () => {
                setIsEditing(false);
                handleToast({ message: 'Parceiro de Negócio atualizado', type: 'success' });
            },
            onError: (errors) => {
                const firstError = Object.values(errors)[0];
                handleToast({
                    type: 'error',
                    message: 'Não foi possível associar',
                    description: firstError || 'Tente novamente.',
                });
            },
            onFinish: () => setIsSaving(false),
        });
    };

    const newInvalid = isNew && (!newPartner.name.trim() || !newPartner.email.trim());

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm w-full lg:w-auto lg:min-w-[200px] xl:min-w-[240px]">
            <div className="flex items-center justify-between gap-2 mb-4">
                <h3 className="text-base font-bold text-neutral-900">Parceiro de Negócio</h3>
                {canAssign && !isEditing && (
                    <button
                        type="button"
                        onClick={startEditing}
                        className="text-xs font-bold text-accent-ink hover:underline whitespace-nowrap"
                    >
                        {partner ? 'Alterar' : 'Associar'}
                    </button>
                )}
            </div>
            {isEditing ? (
                <div className="flex flex-col gap-2">
                    {isNew ? (
                        <>
                            <input
                                type="text"
                                value={newPartner.name}
                                onChange={(e) => setNewPartner((p) => ({ ...p, name: e.target.value }))}
                                placeholder="Nome"
                                className={cn(fieldClass(), "w-full")}
                            />
                            <input
                                type="email"
                                value={newPartner.email}
                                onChange={(e) => setNewPartner((p) => ({ ...p, email: e.target.value }))}
                                placeholder="Email"
                                className={cn(fieldClass(), "w-full")}
                            />
                            <input
                                type="tel"
                                value={newPartner.phone}
                                onChange={(e) => setNewPartner((p) => ({ ...p, phone: e.target.value }))}
                                placeholder="Telefone (opcional)"
                                className={cn(fieldClass(), "w-full")}
                            />
                            <input
                                type="text"
                                value={newPartner.nif}
                                onChange={(e) => setNewPartner((p) => ({ ...p, nif: e.target.value }))}
                                placeholder="NIF (opcional)"
                                className={cn(fieldClass(), "w-full")}
                            />
                            <button
                                type="button"
                                onClick={() => setIsNew(false)}
                                className="text-xs font-bold text-accent-ink hover:underline self-start"
                            >
                                Escolher contacto existente
                            </button>
                        </>
                    ) : (
                        <>
                            <input
                                type="search"
                                value={partnerSearch}
                                onChange={(e) => setPartnerSearch(e.target.value)}
                                placeholder="Pesquisar nome, email ou telefone"
                                aria-label="Pesquisar Parceiro de Negócio"
                                className="w-full px-3 py-2 border border-neutral-200 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-primary bg-white"
                            />
                            {partnerQuery && partnerMatchCount === 0 && (
                                <p className="text-xs text-neutral-600">Nenhum parceiro corresponde à pesquisa.</p>
                            )}
                            <select
                                value={selectedId}
                                onChange={(e) => setSelectedId(e.target.value)}
                                className={cn(fieldClass(), "w-full")}
                            >
                                <option value="">Sem parceiro</option>
                                {filteredPartnerOptions.map((p) => (
                                    <option key={p.id} value={String(p.id)}>{partnerOptionLabel(p)}</option>
                                ))}
                            </select>
                            <button
                                type="button"
                                onClick={() => setIsNew(true)}
                                className="text-xs font-bold text-accent-ink hover:underline self-start"
                            >
                                + Novo contacto
                            </button>
                        </>
                    )}
                    <div className="flex gap-2">
                        <Button
                            type="button"
                            onClick={handleSave}
                            disabled={isSaving || newInvalid}
                            variant="primary" size="sm"
                        >
                            {isSaving ? 'A guardar...' : 'Guardar'}
                        </Button>
                        <Button variant="secondary" size="sm"
                            type="button"
                            onClick={() => setIsEditing(false)}
                            disabled={isSaving}

                        >
                            Cancelar
                        </Button>
                    </div>
                </div>
            ) : (
                partner ? (
                    <div className="flex items-start gap-3">
                        <div className="bg-accent rounded-full w-10 h-10 sm:w-12 sm:h-12 flex items-center justify-center flex-shrink-0">
                            <PersonIcon className="w-6 h-6 text-neutral-900" />
                        </div>
                        <div className="flex flex-col gap-1 min-w-0">
                            <p className="text-neutral-900 font-medium text-sm sm:text-base break-words">{partner.name}</p>
                            <p className="text-neutral-700 text-xs sm:text-sm">{partner.phone}</p>
                            <p className="text-neutral-700 text-xs sm:text-sm break-words">{partner.email}</p>
                        </div>
                    </div>
                ) : (
                    // LF-100111: no partner associated. The card only reaches this
                    // branch for users who CAN assign one (the render guard hides it
                    // entirely otherwise), so instead of a fake contact shell with an
                    // empty avatar we show a quiet empty state; the "Associar" action
                    // lives in the header.
                    <p className="text-neutral-600 text-sm italic">Ainda sem Parceiro de Negócio associado.</p>
                )
            )}
        </div>
    );
}

// Pending Side Card Component
// Automatic by default — the side follows the stage (Proposal::STAGE_TO_PENDING_SIDE
// on the backend). A manual override is always respected: clicking a side pins it
// (pending_side_manual = true) so the auto-sync stops touching it; "Voltar a
// automático" clears the lock. Read-only when the user lacks edit permission.
function PendingSideCard({ pendingSide, isManual = false, canEdit = false, onSelect, onAuto }) {
    const allSides = [
        { id: "Cliente", label: "Cliente", fullLabel: "Cliente",            icon: PersonIcon },
        { id: "GC",      label: "GC",      fullLabel: "Gestão de Crédito",  icon: PersonIcon },
        { id: "Banco",   label: "Banco",   fullLabel: "Banco",              icon: PersonIcon },
        { id: "C",       label: "C",       fullLabel: "Consultor",          icon: PersonIcon },
    ];

    const activeSide = allSides.find(s => s.id === pendingSide) || allSides[0];
    const otherSides = allSides.filter(s => s.id !== pendingSide);

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm w-full h-full flex flex-col">
            <div className="flex items-start justify-between gap-2 mb-2">
                <h2 className="text-xl font-bold text-neutral-900">
                    De que lado estão as pendências?
                </h2>
                <span className={`shrink-0 text-xs font-semibold px-2 py-0.5 rounded-full ${isManual ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-success'}`}>
                    {isManual ? 'Manual' : 'Automático'}
                </span>
            </div>
            <p className="text-neutral-600 text-xs sm:text-sm mb-4">
                {isManual
                    ? 'Definida manualmente — não muda automaticamente com a etapa.'
                    : 'Atualizada automaticamente conforme a etapa do processo.'}
            </p>
            <div className="flex flex-col items-center flex-1">
                {/* Active side on top */}
                <div
                    className="bg-accent rounded-full w-24 h-24 sm:w-28 sm:h-28 md:w-32 md:h-32 flex items-center justify-center mb-4"
                    title={activeSide.fullLabel}
                >
                    <PersonIcon className="w-12 h-12 sm:w-16 sm:h-16 text-neutral-900" />
                </div>
                <p className="text-neutral-900 font-medium text-base sm:text-lg mb-6">{activeSide.fullLabel}</p>

                {/* Other sides — clickable to pin manually when the user can edit */}
                <div className="flex gap-3 sm:gap-4">
                    {otherSides.map((side) => {
                        const content = (
                            <>
                                <div className="bg-accent rounded-full w-10 h-10 sm:w-12 sm:h-12 flex items-center justify-center">
                                    <side.icon className="w-6 h-6 text-neutral-900" />
                                </div>
                                <span className="mt-2 text-xs sm:text-sm text-neutral-900">{side.label}</span>
                            </>
                        );
                        return canEdit ? (
                            <button
                                key={side.id}
                                type="button"
                                onClick={() => onSelect?.(side.id)}
                                className="flex flex-col items-center opacity-60 hover:opacity-100 transition-opacity cursor-pointer"
                                title={`Definir manualmente: ${side.fullLabel}`}
                            >
                                {content}
                            </button>
                        ) : (
                            <div key={side.id} className="flex flex-col items-center opacity-50" title={side.fullLabel}>
                                {content}
                            </div>
                        );
                    })}
                </div>

                {canEdit && isManual && (
                    <button
                        type="button"
                        onClick={() => onAuto?.()}
                        className="mt-5 text-xs sm:text-sm font-semibold text-neutral-800 hover:underline"
                    >
                        Voltar a automático
                    </button>
                )}

                {/* Legend so new gestores don't have to hover to decode GC / C. */}
                <p className="mt-6 text-xs text-neutral-600 text-center leading-relaxed">
                    <span className="font-semibold text-neutral-700">GC</span> = Gestão de Crédito
                    {' · '}
                    <span className="font-semibold text-neutral-700">C</span> = Consultor
                </p>
                {canEdit && !isManual && (
                    <p className="mt-2 text-xs text-neutral-600 text-center">
                        Clique num lado para o definir manualmente.
                    </p>
                )}
            </div>
        </div>
    );
}

// Process Stage Card Component
// LF-100483: etapas de destino que enviam email ao cliente sem passar pelo modal do motivo.
const STAGES_WITH_CLIENT_EMAIL_NO_REASON = ['Crédito Aprovado', 'Escriturado'];

function ProcessStageCard({ stages, currentStage, persistedStage, onStageChange, onSave, isSaving = false, canEdit = true, canSetFinalStage = false, canSetBankStages = false, isLegacyProcess = false, resendClientEmail = false, onResendClientEmailChange = null, documentsPaused = false, rgpdComplete = false, docsRequestPending = false, onSendDocsRequest = null, sendingDocsRequest = false }) {
    // "Novo" and "RGPD Submetido" are transient/legacy under the new flow
    // (fresh proposals never rest at those stages — see ProposalStatusHistory
    // for the RGPD-complete audit instead). We hide them as DESTINATIONS, but
    // keep them visible while they're the proposal's persisted stage so the
    // consultor of a legacy process can see what's selected. Anchored to the
    // PERSISTED stage (not the live selection) so clicking another option
    // doesn't make the original disappear mid-edit.
    const hiddenWhenNotCurrent = ["Novo", "RGPD Submetido"];
    const anchorStage = persistedStage ?? currentStage;
    const allStages = [
        "Novo",
        "RGPD enviado",
        "RGPD Submetido",
        "Documentos requisitados",
        "Documentos em validação",
        "Documentos Aprovados",
        "Simulação banco",
        "Simulação de Bancos Enviada",
        "Banco Selecionado",
        "Crédito Aprovado",
        "Escrituras Agendada",
        "Escriturado",
        "Cancelado",
        "Descontinuado"
    ].filter(s => !hiddenWhenNotCurrent.includes(s) || s === anchorStage);


    // Stages whose value is owned by the system, not by the gestor:
    //   - "Documentos requisitados" is set by FundingDocumentRequestService::dispatch
    //     when all holders accept RGPD (it also generates the upload token and
    //     emails the client). Setting it manually leaves the workflow silently
    //     broken — no token, no email.
    //   - "Documentos em validação" is set by FundingDocumentRequestService::submitForReview
    //     when the client finishes the public upload flow. Moves to
    //     "Documentos Aprovados" on staff approval.
    //   - "Documentos Aprovados" is set by FundingDocumentRequestService::approve
    //     when the gestor de crédito approves the submitted documentation.
    // We surface them in the list (so the consultor sees the current state when
    // the proposta IS in one of them), but disable selection and explain why.
    //   - "Simulação banco" is set by ProcessManagementController::dispatchBankDocuments
    //     on the FIRST send of the documentation to the banks.
    //   - "Simulação de Bancos Enviada" is set when the simulations report is
    //     sent to the client.
    //   - "Banco Selecionado" is set by BankChoiceController when the CLIENT
    //     confirms his bank on the public page — it is his decision, not ours.
    //
    // These three were selectable while every stage around them was locked, so
    // the card invited a click it then refused: the stage flipped on screen, the
    // server said no, and the only thing carrying the "no" was a toast that
    // disappears. Locking them says the same thing before the click, and the
    // tooltip explains what actually produces each one.
    const autoManagedStages = {
        "Documentos requisitados": "Definido automaticamente quando todos os titulares aceitam o RGPD. Não pode ser setado manualmente.",
        "Documentos em validação": "Definido automaticamente quando o cliente termina a submissão dos documentos. Move-se quando o gestor de crédito aprova ou rejeita.",
        "Documentos Aprovados": "Definido automaticamente quando o gestor de crédito aprova a documentação submetida pelo cliente.",
        "Simulação banco": "Definido automaticamente no primeiro envio da documentação aos bancos, a partir de \"Documentos Aprovados\".",
        "Simulação de Bancos Enviada": "Definido automaticamente quando o relatório de simulações é enviado ao cliente.",
        "Banco Selecionado": "Definido automaticamente quando o cliente confirma o banco escolhido na página que lhe enviaste.",
    };

    // Only for a financing type whose documents request is paused on
    // Documentos Exigidos. Nothing asks for documents, so the documents stages
    // can never be reached: once every holder has signed the RGPD, the credit
    // team may move the process straight to «Simulação banco».
    const nouns = useHolderNouns();
    const pausedOverrides = documentsPaused ? {
        "Documentos requisitados": "Em pausa neste tipo de financiamento (Administração → Documentos Exigidos).",
        "Documentos em validação": "Em pausa neste tipo de financiamento (Administração → Documentos Exigidos).",
        "Documentos Aprovados": "Em pausa neste tipo de financiamento (Administração → Documentos Exigidos).",
        "Simulação banco": `Disponível quando todos os ${nouns.many} tiverem assinado o RGPD.`,
    } : {};
    const unlockedByPausedDocs = (stage) => documentsPaused && rgpdComplete && stage === "Simulação banco";

    // One notice only (Ricardo, 13/10): once every partner has signed and the
    // process still sits in «RGPD enviado», the same block turns green and
    // carries the «RGPD completo» message; there is no second banner above
    // the partner cards.
    const readyToJump = documentsPaused && rgpdComplete && anchorStage === "RGPD enviado";
    // The type was published after every holder had signed: nothing sent the
    // documents request by itself, and «Reenviar pedido» only exists after a
    // first send — so the first send is offered here.
    const requestNotSent = !documentsPaused && docsRequestPending && anchorStage === "RGPD enviado";
    const pausedNotice = requestNotSent ? (
        <div className="mb-6 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800" role="status">
            <p className="font-bold">RGPD completo — o pedido de documentos ainda não saiu.</p>
            <p className="mt-1">
                Todos os {nouns.many} assinaram, mas a lista de documentos deste tipo foi publicada depois das
                assinaturas. Envia o pedido agora: o cliente recebe o link e o processo passa para «Documentos requisitados».
            </p>
            {canEdit && onSendDocsRequest && (
                <button
                    type="button"
                    onClick={onSendDocsRequest}
                    disabled={sendingDocsRequest}
                    className="mt-3 rounded-full bg-accent px-5 py-2 text-sm font-bold text-white hover:bg-accent-hover disabled:opacity-50"
                >
                    {sendingDocsRequest ? 'A enviar…' : 'Enviar pedido de documentos'}
                </button>
            )}
        </div>
    ) : !documentsPaused ? null : readyToJump ? (
        <div className="mb-6 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800" role="status">
            <p className="font-bold">RGPD completo — todos os {nouns.many} assinaram.</p>
            <p className="mt-1">
                O pedido de documentos deste tipo está em pausa, por isso não foi enviado nenhum pedido ao
                cliente: <strong>podes passar o processo diretamente para «Simulação banco»</strong>.
            </p>
        </div>
    ) : (
        <div className="mb-6 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="note">
            <p className="font-bold">Documentos em pausa neste tipo de financiamento</p>
            <p className="mt-1">
                O pedido de documentos deste tipo está em pausa (Administração → Documentos Exigidos), por isso a
                plataforma não pede nenhum ao cliente e as etapas de documentos ficam bloqueadas.
                {!rgpdComplete && <> Quando todos os {nouns.many} assinarem o RGPD, podes passar o processo diretamente para «Simulação banco».</>}
            </p>
        </div>
    );

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm w-full h-full flex flex-col">
            <h2 className="text-xl font-bold text-neutral-900 mb-6">
                Em que etapa se encontra o processo?
            </h2>
            {/* LF-100369 D9 — as razões estavam só no `title` (rato): quem não
                pode mudar a etapa via as caixas desativadas sem explicação. */}
            {!canEdit && (
                <p className="-mt-4 mb-4 text-sm text-neutral-700">
                    A etapa é mudada pela gestão de crédito; aqui vês em que ponto está o processo.
                </p>
            )}
            {canEdit && !isLegacyProcess && (
                <p className="-mt-4 mb-4 text-sm text-neutral-700">
                    As etapas com 🔒 mudam sozinhas: com o RGPD aceite, os documentos do cliente, o envio aos bancos e a escolha do banco.
                </p>
            )}
            {pausedNotice}
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4 mb-6 flex-1">
                {allStages.map((stage) => {
                    // LF-100462 — etapas do banco só para a gestão de crédito
                    // (o servidor recusa com 403; aqui deixam de ser oferecidas).
                    const bankStageLocked = isBankStageLocked(stage, { canSetBankStages });
                    // Auto-managed stages are only locked for processes driven by
                    // the online flow. Legacy processes (no token/RGPD) are managed
                    // manually, so these stages stay selectable for them.
                    const isAutoManaged = (stage in autoManagedStages) && !isLegacyProcess && !unlockedByPausedDocs(stage);
                    const lockedTitle = pausedOverrides[stage] || autoManagedStages[stage];
                    const isCurrent = currentStage === stage;
                    // Auto-managed stages remain non-selectable even when the
                    // current value (you can't manually re-confirm them either).
                    const canSelectThisStage = canSelectStage(stage, { canEdit, canSetFinalStage, canSetBankStages, isAutoManaged });

                    return (
                        <label
                            key={stage}
                            title={isAutoManaged ? lockedTitle : (bankStageLocked ? BANK_STAGE_LOCKED_TITLE : undefined)}
                            className={`flex items-center gap-2 ${canSelectThisStage ? 'cursor-pointer' : 'cursor-not-allowed opacity-50'}`}
                        >
                            <div className="relative">
                                <input
                                    type="checkbox"
                                    checked={isCurrent}
                                    onChange={() => canSelectThisStage && onStageChange(stage)}
                                    disabled={!canSelectThisStage}
                                    className="sr-only"
                                />
                                <div className={`w-5 h-5 border-2 rounded-lg ${
                                    isCurrent
                                        ? 'bg-primary border-primary'
                                        : 'border-neutral-300'
                                } flex items-center justify-center`}>
                                    {isCurrent && (
                                        <FaCheck className="w-3 h-3 text-white" />
                                    )}
                                </div>
                            </div>
                            <span className="text-sm sm:text-base text-neutral-900 flex items-center gap-1">
                                {stage}
                                {isAutoManaged && (
                                    <>
                                        <span className="text-xs text-neutral-600 font-normal" aria-hidden="true">🔒</span>
                                        <span className="sr-only">({autoManagedStages[stage]})</span>
                                    </>
                                )}
                            </span>
                        </label>
                    );
                })}
            </div>
            {/* LF-100483: estas etapas enviam um email ao cliente uma vez; ao
                voltar a elas só se repete se for pedido aqui. (Cancelado e
                Descontinuado pedem-no no modal do motivo.) */}
            {canEdit && onResendClientEmailChange && currentStage !== persistedStage
                && STAGES_WITH_CLIENT_EMAIL_NO_REASON.includes(currentStage) && (
                <label className="flex items-start gap-2 mb-3 text-sm text-neutral-800">
                    <input
                        type="checkbox"
                        className="mt-0.5 rounded-lg border-neutral-200"
                        checked={!!resendClientEmail}
                        onChange={(e) => onResendClientEmailChange(e.target.checked)}
                        disabled={isSaving}
                    />
                    <span>
                        Enviar de novo o email ao cliente
                        <span className="block text-xs text-neutral-600">
                            Só conta se o cliente já recebeu o email desta etapa; sem isto, não é repetido.
                        </span>
                    </span>
                </label>
            )}
            {canEdit && (
                <Button variant="primary" className="w-full lg:w-auto lg:self-start mt-auto"
                    onClick={onSave}
                    disabled={isSaving}

                >
                    {isSaving ? "A guardar..." : "Guardar"}
                </Button>
            )}
        </div>
    );
}

// Document Item Component
// One row of the "Documentos pedidos" checklist: a required document with its
// status, uploaded files (open/remove) and a per-slot upload control.
function RequiredDocChecklistRow({ row, proposalId, holderId, canUpload, canDelete }) {
    const inputRef = useRef(null);
    const [isUploading, setIsUploading] = useState(false);
    const [removingId, setRemovingId] = useState(null);
    // Adding/removing here touches the client's submitted documentation, so both
    // actions go through a confirmation warning.
    const [confirm, setConfirm] = useState(null);

    const handleConfirm = () => {
        if (confirm?.kind === 'add') {
            setConfirm(null);
            inputRef.current?.click();
        } else if (confirm?.kind === 'remove') {
            const id = confirm.id;
            setConfirm(null);
            removeFile(id);
        }
    };

    const uploadFiles = async (fileList) => {
        const files = Array.from(fileList || []);
        if (!files.length) return;
        setIsUploading(true);
        for (const file of files) {
            let toUpload = file;
            try { toUpload = await maybeCompressImage(file); } catch { toUpload = file; }
            await new Promise((resolve) => {
                const fd = new FormData();
                fd.append('file', toUpload);
                fd.append('funding_required_document_id', row.required_document_id);
                if (holderId) fd.append('holder_id', holderId);
                router.post(route('process.upload-document', { proposalId }), fd, {
                    forceFormData: true,
                    preserveScroll: true,
                    preserveState: false,
                    onError: (errors) => handleToast({ message: errors?.file || 'Falha ao carregar o documento', type: 'error' }),
                    onFinish: resolve,
                });
            });
        }
        setIsUploading(false);
        if (inputRef.current) inputRef.current.value = '';
    };

    const removeFile = (id) => {
        setRemovingId(id);
        router.delete(route('process.delete-document', { documentId: id }), {
            preserveScroll: true,
            preserveState: false,
            onSuccess: () => handleToast({ message: 'Documento removido', type: 'success' }),
            onError: () => handleToast({ message: 'Falha ao remover o documento', type: 'error' }),
            onFinish: () => setRemovingId(null),
        });
    };

    const hasFiles = row.files.length > 0;

    return (
        <div className="border border-neutral-200 rounded-lg p-3 bg-white">
            <div className="flex items-center justify-between gap-2 mb-2">
                <div className="flex items-center gap-2 min-w-0">
                    <span className={row.satisfied ? 'text-success' : (row.is_required === false ? 'text-neutral-600' : 'text-warning')}>
                        {row.satisfied ? '✓' : (row.is_required === false ? '○' : '⚠')}
                    </span>
                    <span className="text-sm font-semibold text-neutral-800 truncate" title={row.title}>
                        {row.title}
                        {row.is_required === false && (
                            <span className="ml-1.5 text-xs font-normal text-neutral-600">(opcional)</span>
                        )}
                    </span>
                </div>
                {!row.satisfied && row.is_required !== false && (
                    <span className="text-xs text-warning font-medium whitespace-nowrap">Em falta</span>
                )}
            </div>

            <>
                    {hasFiles && (
                        <div className="flex flex-col gap-1 mb-2">
                            {row.files.map((f) => f.purged ? (
                                // Document was purged after RGPD withdrawal — file no longer
                                // exists on disk; show a disabled marker instead of an invite
                                // to view/download something the server can't serve.
                                <div
                                    key={f.id}
                                    className="flex items-center justify-between gap-2 bg-neutral-100 border border-neutral-200 rounded-lg px-2 py-1 text-neutral-600"
                                    title="Documento removido após retirada de consentimento RGPD"
                                >
                                    <span className="flex items-center gap-1.5 min-w-0 text-xs italic">
                                        <span className="flex-shrink-0">🗑️</span>
                                        <span className="truncate">Documento removido (RGPD)</span>
                                    </span>
                                </div>
                            ) : (
                                <div key={f.id} className="flex items-center justify-between gap-2 bg-green-50 border border-green-200 rounded-lg px-2 py-1">
                                    <a
                                        href={route('documents.view', f.id)}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="flex items-center gap-1.5 min-w-0 text-xs text-success hover:underline"
                                        title={`Ver ${f.name}`}
                                    >
                                        <FaEye className="flex-shrink-0" size={12} />
                                        <span className="truncate">{f.label}</span>
                                    </a>
                                    {canDelete && (
                                        <button
                                            type="button"
                                            onClick={() => setConfirm({ kind: 'remove', id: f.id })}
                                            disabled={removingId === f.id}
                                            className="text-xs text-danger hover:text-danger-hover whitespace-nowrap disabled:opacity-50"
                                            title="Remover documento"
                                        >
                                            {removingId === f.id ? '…' : '✕'}
                                        </button>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}
                    {canUpload && (
                        <>
                            <input
                                ref={inputRef}
                                type="file"
                                multiple
                                accept=".pdf,.jpg,.jpeg,.png"
                                className="hidden"
                                onChange={(e) => uploadFiles(e.target.files)}
                            />
                            <Button
                                type="button"
                                onClick={() => setConfirm({ kind: 'add' })}
                                disabled={isUploading}
                                variant={hasFiles ? 'secondary' : 'primary'}
                                size="sm"
                                className={hasFiles ? 'border-dashed' : undefined}
                            >
                                {isUploading ? 'A enviar…' : hasFiles ? '+ Adicionar' : 'Carregar'}
                            </Button>
                        </>
                    )}
                </>

            <DeleteConfirmationDialog
                isOpen={!!confirm}
                onClose={() => setConfirm(null)}
                onConfirm={handleConfirm}
                title={confirm?.kind === 'remove' ? 'Remover documento da submissão do cliente' : 'Adicionar documento à submissão do cliente'}
                description={confirm?.kind === 'remove'
                    ? 'Este ficheiro faz parte da documentação que o cliente submeteu. Se estiver errado ou ilegível, o normal é Rejeitar e devolver ao cliente com uma nota. Remove só em casos excecionais (ex.: duplicado ou carregado por engano). Esta ação não pode ser desfeita.'
                    : 'Vais juntar um ficheiro à documentação que o cliente submeteu. Para pedir um documento em falta, o normal é Rejeitar com uma nota. Usa isto só em casos excecionais (ex.: documento recebido por email/presencialmente).'}
                confirmText={confirm?.kind === 'remove' ? 'Remover' : 'Adicionar'}
                loading={false}
            />
        </div>
    );
}

// "Documentos pedidos" checklist — the documents the financing type requires,
// shown only after the client has submitted (gated by the caller).

// Holder Card Component
/**
 * Quem registou o consentimento de WhatsApp, em palavras.
 *
 * Vem da ORIGEM e não do `_by`, porque o `_by` é null sempre que foi o próprio
 * cliente a autorizar (as rotas públicas não têm utilizador autenticado) — e
 * «Registado a {data}» sem autor lê-se como «registado por ninguém».
 *
 * Fora do componente de propósito: uma função declarada no corpo remontava a
 * subárvore a cada tecla.
 */
function whatsappConsentActor(source, byName) {
    switch (source) {
        case 'staff':
            return byName ? `por ${byName}` : 'pela equipa';
        case 'rgpd_page':
            return 'pelo próprio cliente, na página de consentimento RGPD';
        default:
            // Linhas anteriores à coluna de origem: o _by ainda diz o nome.
            return byName ? `por ${byName}` : '';
    }
}

/**
 * A autorização que se está prestes a retirar, em uma frase.
 *
 * Reaproveita o mesmo texto que o cartão já mostra por baixo da caixa: quem
 * confirma tem de reconhecer a linha que estava a ler, não uma reescrita dela.
 */
function whatsappConsentOrigin(source, byName, at) {
    if (!at) {
        return 'Esta autorização foi registada antes de passarmos a guardar a data — não há registo de quando nem por quem foi dada.';
    }
    return `Esta autorização foi dada a ${at} ${whatsappConsentActor(source, byName)}`.trim().replace(/\s+$/, '') + '.';
}

/** O consentimento partiu do cliente (e não de quem o registou por ele). */
function isClientGivenWhatsAppConsent(source) {
    return source === 'rgpd_page';
}

/**
 * Por onde vai sair um reenvio, em palavras, por baixo do botão que o dispara.
 *
 * Os botões de "Reenviar" disparam email E WhatsApp, e se o WhatsApp sai depende
 * de cinco portas (flag do ambiente, canal do tipo nas definições, consentimento
 * do titular, número utilizável, credenciais Meta) — ou seja, o MESMO botão faz
 * coisas diferentes em processos diferentes e nada no ecrã os distinguia.
 *
 * A resposta vem inteira do servidor (WhatsAppService::deliveryPreviewFor) e aqui
 * só se escolhe a frase: recalcular as portas em JS era garantir que a etiqueta
 * passa a mentir assim que uma delas mudar.
 *
 * O motivo só aparece quando há alguma coisa a fazer com ele. "O canal está
 * desligado nas definições" ou "faltam credenciais Meta" são verdade e não são
 * problema de quem carrega no botão — apareceriam em todos os processos e
 * ensinariam a não ler a linha.
 */
/**
 * O resultado de um reenvio, tal como o servidor o descreve.
 *
 * Um envio pode correr PARCIALMENTE bem — o email falha e o WhatsApp chega — e
 * isso não é nem sucesso nem erro. Dizer-lhe "falhou" era o que levava a gestora
 * a carregar outra vez e o cliente a receber um segundo WhatsApp.
 *
 * O aviso tem precedência sobre o sucesso: quando ambos vierem, é o aviso que
 * traz a parte que ainda é preciso resolver.
 */
function resendToast(page, fallback) {
    const warning = page?.props?.flash?.warning;
    if (warning) return { message: warning, type: 'warning' };
    return { message: page?.props?.flash?.success || fallback, type: 'success' };
}

// `forRgpd`: o pedido de RGPD vai a quem ainda não assinou, e a página de
// assinatura é o primeiro sítio onde o cliente pode autorizar o WhatsApp (o
// formulário público cria uma lead, não um titular). "Não autorizou" diria que
// recusou algo que nunca lhe foi perguntado.
function deliveryNote(delivery, forRgpd = false) {
    if (!delivery) return null;
    if (delivery.whatsapp) return 'Vai por email e WhatsApp';
    switch (delivery.reason) {
        case 'no_opt_in':
            return forRgpd
                ? 'Vai só por email — o cliente só pode autorizar o WhatsApp ao assinar o RGPD'
                : 'Vai só por email — o cliente não autorizou o WhatsApp ao assinar o RGPD';
        case 'no_usable_phone':
            return 'Vai só por email — o número não é utilizável pelo WhatsApp';
        // LF-1164 — a GC escolheu «Email» no canal das notificações do processo.
        case 'process_email_only':
            return 'Vai só por email — o canal das notificações deste processo é «Email»';
        default:
            return 'Vai só por email';
    }
}

function HolderCard({ holderNumber, title = null, isCompany = false, holderName, email, phone, nif, birthDate, holderId, proposalId, firstHolderOptIn = false, rgpdResendDelivery = null, docsResendDelivery = null, whatsappOptIn = false, whatsappOptInAt = null, whatsappOptInBy = null, whatsappOptInSource = null, whatsappPhoneUsable = true, requiredDocuments = [], docsSubmitted = false, docsHasToken = false, docsReturnedAt = null, docsReturnedNote = null, docsSentAt = null, canEdit = true, canViewDocuments = true, rgpdConsent = null, onRgpdResend = null, rgpdResending = false, onShowRgpdProof = null, docsRequestHasToken = false, resendAsksStage = false, resendStage = null, resendOnlyReturn = false, slotsMismatchType = null, canRepairSlots = false, repairBlockedReason = null, fundingProposal = null, addedAt = null, addedBy = null, onRemove = null, removing = false, canRemindDocs = false, docsRemindCount = 0, docsReminderSentToday = false, onDocsReminder = null }) {
    const nouns = useHolderNouns();
    const [isEditing, setIsEditing] = useState(false);
    // Uma caixa por titular: a chave leva o id para as duas se lembrarem em
    // separado (LF-1086).
    const [collapsed, setCollapsed] = useCollapseMemory(`holder:${holderId ?? holderNumber}`);
    const [resendingDocs, setResendingDocs] = useState(false);
    const [nameValue, setNameValue] = useState(holderName);
    const [emailValue, setEmailValue] = useState(email);
    const [phoneValue, setPhoneValue] = useState(phone);
    const [whatsappOptInValue, setWhatsappOptInValue] = useState(!!whatsappOptIn);
    const [withdrawConsentOpen, setWithdrawConsentOpen] = useState(false);
    const [phoneChangeConfirmOpen, setPhoneChangeConfirmOpen] = useState(false);

    // Só 'pending': em 'missing' não há pedido de RGPD nenhum, logo não há
    // lembretes a perder, e prometer que os há seria o mesmo erro outra vez.
    const rgpdAwaitingSignature = rgpdConsent?.status === 'pending';
    const [birthDateValue, setBirthDateValue] = useState(birthDate || '');
    const [isSaving, setIsSaving] = useState(false);

    // Ceiling for the date input, mirroring the server's before_or_equal:today.
    // Built from local parts on purpose: toISOString() is UTC and would offer
    // tomorrow to anyone editing late in the evening.
    const todayIso = useMemo(() => {
        const now = new Date();
        const pad = (n) => String(n).padStart(2, '0');
        return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
    }, []);

    // Resumo do estado dos documentos pedidos (para a barra no card).
    // LF-1461: o servidor lista o que falta de TODOS os titulares; o cartão só
    // vê os do seu titular. O maior dos dois é o que o cliente ainda deve.
    const docsMissing = Math.max((requiredDocuments || []).filter((d) => !d.satisfied).length, docsRemindCount);
    const docsTotal = (requiredDocuments || []).length;
    // LF-100332: sem ficha de financiamento a linha verde não se desenha.
    const docsLine = holderDocsStatusLine({ fundingProposal, docsSubmitted, docsMissing });

    // LF-100450: past «Documentos requisitados» o botão pergunta primeiro se o
    // processo fica onde está (por omissão) ou é devolvido a essa etapa.
    const [resendChoiceOpen, setResendChoiceOpen] = useState(false);
    const handleResendDocsRequest = (returnToDocsRequested = false) => {
        if (!proposalId) return;
        setResendingDocs(true);
        router.post(route('process.docs-request.resend', { proposalId }), { return_to_docs_requested: returnToDocsRequested === true }, {
            preserveScroll: true,
            // resendToast surfaces the flash warning the server sets when the
            // email failed but the WhatsApp went out (LF-152).
            onSuccess: (page) => handleToast(resendToast(page, 'Pedido de documentos reenviado ao cliente')),
            // LF-1133: o servidor diz PORQUÊ (endereço inválido, relay…).
            onError: (errors) => handleToast({ message: 'Não foi possível reenviar o pedido', description: errors?.docs_resend, type: 'error' }),
            onFinish: () => { setResendingDocs(false); setResendChoiceOpen(false); setRepairOpen(false); },
        });
    };

    const onResendClick = () => (resendAsksStage ? setResendChoiceOpen(true) : handleResendDocsRequest(false));
    // LF-100475: reparação de um tipo mudado sem reenvio (documentos na lista do tipo antigo).
    const [repairOpen, setRepairOpen] = useState(false);

    // Update name, email, phone, birth date and the WhatsApp opt-in when props
    // change.
    //
    // The opt-in was missing from this list, and it is the one field here that
    // records a CONSENT: the card kept showing the local value while the server
    // had another, so after a rejected save (or an edit by someone else) the box
    // read "authorised" on a holder whose consent had been withdrawn — with the
    // name two lines above already refreshed from the same props.
    useEffect(() => {
        setNameValue(holderName);
        setEmailValue(email);
        setPhoneValue(phone);
        setWhatsappOptInValue(!!whatsappOptIn);
        setBirthDateValue(birthDate || '');
        // Um refresh de props por baixo de um diálogo aberto deixaria-o a
        // descrever um consentimento que já não é o que está no ecrã.
        setWithdrawConsentOpen(false);
        setPhoneChangeConfirmOpen(false);
    }, [holderName, email, phone, whatsappOptIn, birthDate]);

    // A new number on a 1st titular who authorised WhatsApp: the consent
    // follows the titular, not the number, so every message from the next one
    // on goes to the new handset. The client authorised "o número indicado
    // acima" — the OLD one — and a mistyped digit would send process data to a
    // stranger with nobody the wiser. So the save asks first.
    //
    // Guarded on the PROP, like the withdrawal dialog: a consent ticked inside
    // this same edit has not reached the server yet and is being given for the
    // number now on screen. Compared as digits without the country code, so
    // re-typing "912 345 678" as "+351912345678" is not mistaken for a change.
    const whatsappPhoneKey = (value) => (value || '').replace(/\D+/g, '').replace(/^00/, '').replace(/^351(?=\d{9}$)/, '');
    const phoneChangeNeedsConfirm = holderNumber === 1
        && !!whatsappOptIn
        && whatsappOptInValue
        && whatsappPhoneKey(phoneValue) !== whatsappPhoneKey(phone);

    const handleSave = () => {
        if (phoneChangeNeedsConfirm) {
            setPhoneChangeConfirmOpen(true);
            return;
        }
        saveHolder();
    };

    const saveHolder = async () => {
        if (!holderId || !proposalId) return;

        setIsSaving(true);
        try {
            await router.patch(route('process.update-holder', { proposalId, holderId }), {
                name: nameValue,
                email: emailValue,
                phone: phoneValue,
                whatsapp_opt_in: whatsappOptInValue,
                // LF-1646: what the card showed when it was opened. The server
                // only touches the consent when the box differs from this, so a
                // name save never re-enables a consent the client withdrew
                // on the public page while the card was open.
                whatsapp_opt_in_seen: !!whatsappOptIn,
                birth_date: birthDateValue || null
            }, {
                preserveScroll: true,
                onSuccess: (page) => {
                    setIsEditing(false);
                    // LF-100646: aviso do servidor sai sozinho; um sucesso que diz mais
                    // (email mudou, links antigos deixaram de valer) vai como descrição.
                    const toast = holderSavedToast(nouns.One, page?.props?.flash);
                    if (toast) handleToast(toast);
                },
                onError: (errors) => {
                    handleToast({
                        message: 'Não foi possível guardar o titular',
                        description: Object.values(errors)[0] || 'Verifique os dados e tente novamente.',
                        type: 'error',
                    });
                },
                onFinish: () => {
                    setIsSaving(false);
                }
            });
        } catch (error) {
            handleToast({
                message: 'Não foi possível guardar o titular',
                description: 'Ocorreu um erro inesperado. Tente novamente.',
                type: 'error',
            });
            setIsSaving(false);
        }
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            {/* Header: Title, Edit Button and collapse chevron */}
            <div className="flex justify-between items-center mb-6">
                <h2 className="text-xl font-bold text-neutral-900">
                    {title || `Nome do ${holderNumber}° Titular`}
                </h2>
                <div className="flex items-center gap-2">
                    {canEdit && (
                        <Button variant="primary"
                            onClick={() => {
                                if (isEditing) {
                                    handleSave();
                                } else {
                                    setIsEditing(true);
                                }
                            }}
                            disabled={isSaving}
                        >
                            {isSaving ? "A guardar..." : (isEditing ? "Guardar" : "Editar")}
                        </Button>
                    )}
                    <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}>
                        <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                    </button>
                </div>
            </div>

            {/* Conteúdo colapsável */}
            {collapsed ? null : (<>
            {/* Titular acrescentado a meio do processo: as datas do RGPD e dos
                documentos dele começam aqui, não no início do processo. */}
            {addedAt && (
                <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                    <p className="text-xs text-neutral-600">
                        Adicionado ao processo em <strong>{addedAt}</strong>
                        {addedBy ? <> por <strong>{addedBy}</strong></> : null}.
                    </p>
                    {onRemove && (
                        <button
                            type="button"
                            onClick={onRemove}
                            disabled={removing}
                            className="text-xs font-semibold text-danger hover:text-danger-hover underline disabled:opacity-50"
                        >
                            {removing ? 'A remover…' : (isCompany ? 'Remover sócio-gerente' : 'Remover titular')}
                        </button>
                    )}
                </div>
            )}

            {/* Recusa do titular acrescentado. Ao contrário da recusa de um
                titular original, não encerra o processo — mas trava-o até a
                gestora decidir, por isso a saída tem de estar aqui. */}
            {addedAt && rgpdConsent?.status === 'rejected' && (
                <div className="mb-6 rounded-lg bg-red-50 text-danger text-sm px-4 py-3">
                    <p>
                        <strong>Este {nouns.one} recusou o RGPD</strong>
                        {rgpdConsent.rejected_at_formatted ? <> em {rgpdConsent.rejected_at_formatted}</> : null}.
                        {' '}O processo <strong>não</strong> foi encerrado, mas não avança enquanto ele constar como {nouns.one}.
                    </p>
                    <p className="mt-1">
                        Remove-o para o processo voltar ao ponto onde estava, ou corrige os dados dele e envia um novo pedido.
                    </p>
                </div>
            )}
            {/* Contact Information */}
            <div className="mb-6 space-y-4">
                {/* Name Field */}
                <div>
                    <label className="block text-sm font-bold text-neutral-700 mb-2">Nome</label>
                    <input
                        type="text"
                        value={nameValue}
                        onChange={(e) => setNameValue(e.target.value)}
                        disabled={!isEditing}
                        className={cn(fieldClass(), "disabled:text-neutral-800")}
                        placeholder="Nome completo"
                    />
                </div>

                {/* Birth Date + NIF - Side by Side */}
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label className="block text-sm font-bold text-neutral-700 mb-2">Data de Nascimento</label>
                        <input
                            type="date"
                            value={birthDateValue}
                            onChange={(e) => setBirthDateValue(e.target.value)}
                            disabled={!isEditing}
                            max={todayIso}
                            className={cn(fieldClass(), "disabled:text-neutral-800")}
                        />
                    </div>
                    <div>
                        <label className="block text-sm font-bold text-neutral-700 mb-2">NIF</label>
                        <input
                            type="text"
                            value={nif || ''}
                            disabled
                            placeholder="Por preencher pelo cliente"
                            className={cn(fieldClass(), "w-full disabled:text-neutral-800")}
                        />
                    </div>
                </div>

                {/* Email and Phone - Side by Side */}
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    {/* Email Field */}
                    <div>
                        <label className="block text-sm font-bold text-neutral-700 mb-2">Email</label>
                        <input
                            type="email"
                            value={emailValue}
                            onChange={(e) => setEmailValue(e.target.value)}
                            disabled={!isEditing}
                            className={cn(fieldClass(), "disabled:text-neutral-800")}
                            placeholder="cliente@email.pt"
                        />
                    </div>

                    {/* Phone Contact Field */}
                    <div>
                        <label className="block text-sm font-bold text-neutral-700 mb-2">
                            Contacto Telefónico do Cliente
                        </label>
                        <input
                            type="tel"
                            value={phoneValue}
                            onChange={(e) => setPhoneValue(e.target.value)}
                            disabled={!isEditing}
                            className={cn(fieldClass(), "disabled:text-neutral-800")}
                            placeholder="+351 911 111 111"
                        />
                    </div>
                </div>

                {/* WhatsApp opt-in (RGPD) — LF-152. Nothing is sent via WhatsApp
                    unless this is checked (and the integration is active).
                    A prova de quando e por quem fica por baixo: é um
                    consentimento, e o Art. 7.º pede que se possa demonstrar.

                    Só no 1.º titular. O canal escreve ao 1.º titular e a mais
                    ninguém: de todas as mensagens ao cliente, a única dirigida
                    a cada titular é o pedido de RGPD, e esse sai por email,
                    antes de existir consentimento nenhum. Uma caixa aqui no 2.º
                    titular recolhia uma autorização que nunca seria usada — e,
                    pior, dizia a quem lê a página que aquele titular é
                    contactável por WhatsApp. */}
                {holderNumber !== 1 ? (
                    /* A nota diz a REGRA e o ESTADO, e a regra sozinha mentia:
                       "é a ele que o canal escreve" deixa de ser verdade no
                       instante em que o 1.º titular retira a autorização, e a
                       caixa dele — que fica ali por cima, desmarcada — passava a
                       contradizer este texto. Quem lê o processo acreditaria que
                       há mensagens a sair para alguém. */
                    <div className="rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 text-xs text-neutral-700">
                        {firstHolderOptIn ? (
                            <>
                                O contacto por WhatsApp é acordado com o <span className="font-bold">{isCompany ? '1.º sócio-gerente' : '1.º titular'}</span>,
                                que é quem o canal contacta.
                                {/* LF-1494: a company process has no documents request (paused). */}
                                {isCompany ? ' Este sócio-gerente recebe tudo por email.' : ' O pedido de documentos é único e cobre todos os titulares; este titular recebe tudo por email.'}
                            </>
                        ) : (
                            <>
                                <span className="font-bold">Este processo não usa WhatsApp</span> — o {isCompany ? '1.º sócio-gerente' : '1.º titular'} não
                                autorizou o contacto por essa via. O WhatsApp, quando existe, é acordado só com ele;
                                {isCompany ? ' este sócio-gerente' : ' este titular'} recebe sempre tudo por email.
                            </>
                        )}
                    </div>
                ) : (
                <div>
                    <label className={`flex items-center gap-2 text-sm ${isEditing ? 'text-neutral-700 cursor-pointer' : 'text-neutral-600'}`}>
                        <input
                            type="checkbox"
                            checked={whatsappOptInValue}
                            onChange={(e) => {
                                // Desmarcar apaga o consentimento E a prova dele, de
                                // forma irreversível — por isso pede confirmação.
                                //
                                // A guarda é a PROP, não o valor local: uma caixa
                                // marcada e desmarcada dentro da mesma edição nunca
                                // chegou ao servidor, não há prova nenhuma a apagar, e
                                // avisar aí seria ruído que ensina a carregar em
                                // "Retirar" sem ler.
                                if (!e.target.checked && whatsappOptIn) {
                                    setWithdrawConsentOpen(true);
                                    return;
                                }
                                setWhatsappOptInValue(e.target.checked);
                            }}
                            disabled={!isEditing}
                            className="h-4 w-4 rounded-none border-neutral-300 text-neutral-800 focus:ring-primary disabled:opacity-60"
                        />
                        <span>O cliente autorizou o contacto via WhatsApp (RGPD)</span>
                    </label>
                    {whatsappOptIn && (
                        <p className="mt-1 ml-6 text-xs text-neutral-600">
                            {whatsappOptInAt
                                ? `Registado a ${whatsappOptInAt} ${whatsappConsentActor(whatsappOptInSource, whatsappOptInBy)}`.trim()
                                : 'Registado antes de passarmos a guardar a data — sem registo de quando nem por quem'}
                        </p>
                    )}
                    {/* Autorizou, mas o canal não conseguiria escrever-lhe. Sem
                        este aviso é indistinguível de um titular contactável, e
                        o WhatsApp limita-se a não sair. */}
                    {whatsappOptIn && !whatsappPhoneUsable && (
                        <p className="mt-1 ml-6 rounded-lg border border-amber-300 bg-amber-50 px-2 py-1 text-xs text-amber-800">
                            Autorizou o contacto por WhatsApp, mas o número não é utilizável pelo canal.
                            Corrige o contacto acima para o WhatsApp poder sair.
                        </p>
                    )}
                </div>
                )}
            </div>

            {/* RGPD — estado do consentimento (dentro do card). */}
            {rgpdConsent && (
                <div className="mb-6">
                    <label className="block text-sm font-bold text-neutral-700 mb-2">RGPD</label>
                    <RgpdHolderStatusPill
                        consent={rgpdConsent}
                        onResend={onRgpdResend}
                        resending={rgpdResending}
                        onShowProof={onShowRgpdProof}
                        delivery={rgpdResendDelivery}
                    />
                </div>
            )}

            {/* Documentos — single status bar per titular, plus "reenviar pedido".
                It carries the whole story so nothing is duplicated elsewhere: waiting
                on the client, returned to the client, or missing pieces to validate.
                Validation itself happens in the panel further down. */}
            {/* LF-100475: o tipo mudou sem o reenvio (antes do LF-100475 um Consultor
                podia fazê-lo): os documentos estão na lista do tipo antigo e a
                checklist, que lê o tipo atual, mostra-os em «Outros documentos». */}
            {canViewDocuments && holderNumber === 1 && slotsMismatchType && (
                <div className="mb-2 flex flex-col sm:flex-row sm:items-center justify-between gap-2 px-4 py-3 rounded-lg bg-amber-50 text-amber-800 text-sm">
                    <span>
                        Os documentos do cliente estão ligados à lista de <strong>«{slotsMismatchType}»</strong>, mas o tipo
                        do processo é outro: o tipo mudou sem o pedido ser reenviado.
                        {!canRepairSlots && repairBlockedReason && ` ${repairBlockedReason}`}
                    </span>
                    {canRepairSlots && (
                        <button
                            type="button"
                            onClick={() => setRepairOpen(true)}
                            disabled={resendingDocs}
                            className="px-4 py-1.5 rounded-full bg-accent text-accent-foreground text-sm font-bold hover:bg-accent-hover disabled:opacity-50 whitespace-nowrap"
                        >
                            Reenviar e devolver
                        </button>
                    )}
                </div>
            )}
            {canViewDocuments && docsRequestHasToken && docsLine !== null && (
                <div className="mb-2">
                    <label className="block text-sm font-bold text-neutral-700 mb-2">Documentos</label>
                    {docsLine === DOCS_LINE_PENDING ? (
                        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 px-4 py-3 rounded-lg bg-amber-50 text-amber-800 text-sm">
                            <span className="flex items-center gap-2">
                                <span>{docsReturnedAt ? '↩️' : '⚠️'}</span>
                                {docsReturnedAt ? (
                                    <span>
                                        Documentação devolvida ao cliente em <strong>{docsReturnedAt}</strong>.
                                        Aguarda nova submissão — o que foi pedido corrigir está listado em baixo, em "Documentos Submetidos pelo Cliente".
                                    </span>
                                ) : !docsSubmitted ? (
                                    holderNumber === 1 ? (
                                        <span>
                                            Aguarda submissão{docsSentAt ? <> desde <strong>{docsSentAt.replace(' ', ' às ')}</strong></> : null}. A checklist de validação aparece assim que ele submeter.
                                        </span>
                                    ) : (
                                        <span>
                                            Aguarda submissão pelo <strong>1º titular</strong> — o pedido é único e cobre os documentos dos dois. A checklist de validação aparece assim que ele submeter.
                                        </span>
                                    )
                                ) : (
                                    <span>Ainda {docsMissing === 1 ? 'falta' : 'faltam'} <strong>{String(docsMissing).padStart(2, '0')}</strong> documento{docsMissing === 1 ? '' : 's'}. Valida os restantes em baixo.</span>
                                )}
                            </span>
                            {/* "Reenviar Pedido" resends the original document request.
                                Once the documentation has been returned that is the
                                wrong message — the devolution email already carries the
                                link plus what has to be corrected — so there the resend
                                lives in the panel below instead. */}
                            {/* LF-1461: já submetido e com documentos em falta, o pedido
                                original é recusado pelo servidor — oferece-se o lembrete
                                (só o que falta; o link do cliente volta a aceitar esses). */}
                            {holderNumber === 1 && onDocsReminder && docsBannerAction({ docsSubmitted, docsMissing, docsReturned: !!docsReturnedAt, canRemind: canRemindDocs }) === 'remind' && (
                                <button
                                    type="button"
                                    onClick={() => onDocsReminder()}
                                    disabled={docsReminderSentToday}
                                    title={docsReminderSentToday
                                        ? 'Já foi enviado um lembrete a este cliente hoje'
                                        : `Pede confirmação e envia ao cliente só os ${docsMissing} documentos em falta`}
                                    className="px-4 py-1.5 rounded-full bg-accent text-accent-foreground text-sm font-bold hover:bg-accent-hover disabled:opacity-50 whitespace-nowrap"
                                >
                                    {docsReminderSentToday ? 'Lembrado hoje' : `Lembrar cliente (${docsMissing} em falta)`}
                                </button>
                            )}
                            {onRgpdResend !== undefined && holderNumber === 1 && !docsReturnedAt && docsBannerAction({ docsSubmitted, docsMissing, canRemind: canRemindDocs }) === 'resend' && (
                                <div className="flex flex-col items-start sm:items-end gap-0.5">
                                    <Button variant="primary" className="whitespace-nowrap" size="sm"
                                        type="button"
                                        onClick={onResendClick}
                                        disabled={resendingDocs}

                                    >
                                        {resendingDocs ? 'A reenviar…' : 'Reenviar Pedido'}
                                    </Button>
                                    {deliveryNote(docsResendDelivery) && (
                                        <span className="text-xs text-neutral-600 whitespace-nowrap">
                                            {deliveryNote(docsResendDelivery)}
                                        </span>
                                    )}
                                </div>
                            )}
                        </div>
                    ) : (
                        <div className="flex items-center gap-2 px-4 py-3 rounded-lg bg-green-50 text-success text-sm">
                            <span>✅</span>
                            <span>Todos os documentos foram submetidos{docsTotal ? ` (${docsTotal})` : ''}.</span>
                        </div>
                    )}
                </div>
            )}


            </>)}

            {/* Retirar o consentimento de WhatsApp — LF-152.
                Desmarcar a caixa não é um campo a mais: o servidor limpa com ele
                a data, a origem, o IP e o texto aceite, e é essa a prova que o
                Art. 7.º do RGPD nos obriga a poder demonstrar. Nada disto se
                recupera, e a linha que a mostrava desaparece no mesmo instante —
                sem aviso, dois cliques distraídos apagam-na sem deixar rasto.

                Âmbar e não vermelho: retirar um consentimento é uma ação legítima
                e frequente (o cliente pediu para deixarmos de escrever). O que se
                pede é consciência, não medo — e é o mesmo âmbar do aviso do número
                não utilizável, duas linhas acima. */}
            {/* Mudar o número de um 1.º titular com WhatsApp autorizado — a
                autorização acompanha o titular, por isso tudo passa a sair para
                o número novo. Âmbar pela mesma razão do diálogo de baixo: é uma
                ação legítima (o cliente mudou de número), só pede atenção. */}
            <Modal
                show={phoneChangeConfirmOpen}
                onClose={() => setPhoneChangeConfirmOpen(false)}
                maxWidth="lg"
                labelledBy={`holdercard-${holderId ?? holderNumber}-phone-change-title`}
            >
                    <div className="p-6 sm:p-8">
                        <h2 id={`holdercard-${holderId ?? holderNumber}-phone-change-title`} className="text-xl font-bold text-neutral-900 mb-2">
                            Mudar o número do WhatsApp?
                        </h2>

                        <p className="text-sm text-neutral-700 mb-3">
                            {holderName || 'Este titular'} autorizou o contacto por WhatsApp no número
                            {' '}<strong>{phone || '—'}</strong>. Ao guardar, as mensagens de WhatsApp deste
                            processo passam a ser enviadas para <strong>{phoneValue || '—'}</strong>.
                        </p>

                        <div className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 mb-3">
                            <ul className="list-disc pl-4 space-y-1.5 text-sm text-amber-900">
                                <li>
                                    Confirma que o número está certo e que é do cliente — as mensagens levam
                                    dados do processo.
                                </li>
                                <li>
                                    Se já houver uma conversa em curso, deixa de ser possível responder-lhe
                                    por aqui até o cliente escrever a partir do número novo.
                                </li>
                                <li>
                                    Se o cliente não autorizou este número, desmarca a autorização de WhatsApp
                                    antes de guardar.
                                </li>
                            </ul>
                        </div>

                        <div className="flex justify-end gap-2 mt-4">
                            <Button variant="secondary"
                                type="button"
                                autoFocus
                                data-autofocus
                                onClick={() => setPhoneChangeConfirmOpen(false)}

                            >
                                Rever o número
                            </Button>
                            <Button
                                type="button"
                                onClick={() => {
                                    setPhoneChangeConfirmOpen(false);
                                    saveHolder();
                                }}
                                variant="primary" size="md"
                            >
                                Confirmar e guardar
                            </Button>
                        </div>
                    </div>
            </Modal>

            <Modal
                show={withdrawConsentOpen}
                onClose={() => setWithdrawConsentOpen(false)}
                maxWidth="lg"
                labelledBy={`holdercard-${holderId ?? holderNumber}-withdraw-whatsapp-title`}
            >
                    <div className="p-6 sm:p-8">
                        <h2 id={`holdercard-${holderId ?? holderNumber}-withdraw-whatsapp-title`} className="text-xl font-bold text-neutral-900 mb-2">
                            Retirar a autorização de WhatsApp?
                        </h2>

                        <p className="text-sm text-neutral-700 mb-3">
                            {whatsappConsentOrigin(whatsappOptInSource, whatsappOptInBy, whatsappOptInAt)}
                        </p>

                        {/* Dois eixos independentes, e o pior caso é os dois ao
                            mesmo tempo: QUEM deu a autorização (o que se perde
                            agora) e o estado do RGPD (o que deixa de acontecer a
                            seguir). Um painel só, com os pontos que se aplicam —
                            duas caixas âmbar empilhadas leem-se como uma mancha e
                            perde-se justamente o que as distingue. */}
                        {(isClientGivenWhatsAppConsent(whatsappOptInSource) || rgpdAwaitingSignature) && (
                            <div className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 mb-3">
                                <p className="text-sm font-bold text-amber-900 mb-1">Antes de retirar</p>
                                <ul className="list-disc pl-4 space-y-1.5 text-sm text-amber-900">
                                    {isClientGivenWhatsAppConsent(whatsappOptInSource) && (
                                        <li>
                                            Foi o <strong>próprio cliente</strong> que a deu. Se for retirada por
                                            engano, a equipa pode voltar a marcar a caixa, mas isso fica registado
                                            como uma autorização dada pela equipa — a prova de que partiu do
                                            cliente não se recupera.
                                        </li>
                                    )}
                                    {/* O caso de maior risco: o WhatsApp é um dos dois
                                        canais por onde o pedido de assinatura vai
                                        insistindo (SendCreditProcessReminders). Cortá-lo
                                        agora deixa a assinatura dependente só do email —
                                        e o titular para quem o WhatsApp mais vale é
                                        precisamente aquele cujo email não chega. */}
                                    {rgpdAwaitingSignature && (
                                        <li>
                                            O <strong>RGPD deste {nouns.one} ainda está por assinar</strong>. O pedido
                                            de assinatura e os lembretes seguem hoje por email <em>e</em> por
                                            WhatsApp; sem esta autorização passam a sair só por email. Se o RGPD
                                            é para avançar, convém deixar assinar primeiro e retirar a
                                            autorização depois.
                                        </li>
                                    )}
                                </ul>
                            </div>
                        )}

                        {/* Âmbito: o TITULAR, não o processo. O gate do canal é
                            lido por titular (WhatsAppService::sendToHolder) e a
                            resposta é decidida pelo titular da última mensagem
                            recebida (replyStateFor) — num processo com dois
                            titulares, retirar a autorização de um não cala o
                            outro, e prometer que cala é uma garantia que o
                            código não dá. */}
                        <p className="text-sm text-neutral-700 mb-4">
                            Ao guardar o titular, apaga-se também tudo o que comprova o consentimento — a
                            data, a origem, o texto que foi aceite e o IP — que o RGPD nos obriga a poder
                            demonstrar. É <strong>irreversível</strong>. A partir daí,
                            {' '}<strong>{holderName || 'este titular'}</strong> deixa de receber mensagens
                            por WhatsApp, e se a conversa do processo for com ele deixa de ser possível
                            responder-lhe.
                        </p>

                        {/* "Manter" em vez de "Cancelar": aqui há duas ações a
                            decorrer (a caixa e a edição do titular) e "Cancelar"
                            não diria qual das duas se estava a anular. */}
                        <div className="flex justify-end gap-2 mt-4">
                            <Button variant="secondary"
                                type="button"
                                autoFocus
                                data-autofocus
                                onClick={() => setWithdrawConsentOpen(false)}

                            >
                                Manter a autorização
                            </Button>
                            <Button
                                type="button"
                                onClick={() => {
                                    setWhatsappOptInValue(false);
                                    setWithdrawConsentOpen(false);
                                }}
                                variant="primary" size="md"
                            >
                                Retirar autorização
                            </Button>
                        </div>
                    </div>
            </Modal>

            <ResendDocsRequestModal
                open={resendChoiceOpen}
                stage={resendStage}
                onlyReturn={resendOnlyReturn}
                sending={resendingDocs}
                onConfirm={handleResendDocsRequest}
                onClose={() => setResendChoiceOpen(false)}
            />
            <ResendDocsRequestModal
                open={repairOpen}
                stage={resendStage}
                slotsMismatchType={slotsMismatchType}
                sending={resendingDocs}
                onConfirm={() => handleResendDocsRequest(true)}
                onClose={() => setRepairOpen(false)}
            />
        </div>
    );
}

// "Adicionar 2.º Titular" — a titular joining a process already under way
// (LF-100084). Collapsed to a single button until the gestor(a) opens it,
// because on most processes there is nothing to add here.
//
// The consequences are spelled out before the button, not after: adding a
// titular sends him an RGPD request and takes the process back to "RGPD
// enviado" while he catches up. What is NOT undone matters just as much — the
// 1st titular keeps everything he already submitted and everything already
// validated — so the card says both.
function AddSecondHolderCard({ proposalId, currentStage, firstHolderName, isCompany = false }) {
    const [open, setOpen] = useState(false);
    const [confirming, setConfirming] = useState(false);
    const [saving, setSaving] = useState(false);
    const [form, setForm] = useState({ name: '', email: '', phone: '', birth_date: '', nif: '' });
    const [errors, setErrors] = useState({});

    // Past the RGPD phase the process visibly moves backwards, so the button
    // asks for confirmation naming the stage it is leaving.
    const rewinds = !['Novo', 'RGPD enviado'].includes(currentStage);

    const update = (field) => (e) => setForm((f) => ({ ...f, [field]: e.target.value }));

    const handleSubmit = () => {
        if (rewinds && !confirming) {
            setConfirming(true);
            return;
        }
        setConfirming(false);

        setSaving(true);
        setErrors({});
        router.post(route('process.add-holder', { proposalId }), form, {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                setForm({ name: '', email: '', phone: '', birth_date: '', nif: '' });
            },
            onError: (errs) => {
                setErrors(errs || {});
                handleToast({
                    message: isCompany ? 'Não foi possível adicionar o sócio-gerente' : 'Não foi possível adicionar o 2.º titular',
                    description: Object.values(errs || {})[0] || 'Verifica os dados e tenta novamente.',
                    type: 'error',
                });
            },
            onFinish: () => setSaving(false),
        });
    };

    const field = (label, name, type = 'text', placeholder = '') => (
        <div>
            <label className="block text-sm font-bold text-neutral-700 mb-2">{label}</label>
            <input
                type={type}
                value={form[name]}
                onChange={update(name)}
                placeholder={placeholder}
                className={cn(fieldClass(), "w-full")}
            />
            {errors[name] && <p className="mt-1 text-xs text-danger">{errors[name]}</p>}
        </div>
    );

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            <div className="flex justify-between items-center gap-4">
                <h2 className="text-xl font-bold text-neutral-900">
                    {isCompany ? 'Adicionar sócio-gerente' : 'Adicionar 2.º Titular'}
                </h2>
                <Button
                    type="button"
                    onClick={() => setOpen((v) => !v)}
                    variant="primary" size="md"
                >
                    {open ? 'Cancelar' : '+ Adicionar'}
                </Button>
            </div>

            {!open && isCompany ? (
                // LF-1494: no limit on managing partners; each signs their own RGPD.
                <p className="mt-3 text-sm text-neutral-700">
                    Se a empresa tiver mais sócios-gerentes, acrescenta-os aqui. Cada um recebe o seu
                    pedido de RGPD, com os dados da empresa.
                </p>
            ) : !open ? (
                <p className="mt-3 text-sm text-neutral-700">
                    O processo tem apenas {firstHolderName ? <strong>{firstHolderName}</strong> : 'um titular'} como
                    titular. Se o crédito passar a ser pedido por duas pessoas, acrescenta aqui o 2.º titular.
                </p>
            ) : (
                <div className="mt-5 space-y-4">
                    {isCompany ? (
                    <div className="rounded-lg bg-amber-50 text-amber-800 text-sm px-4 py-3 space-y-1">
                        <p>
                            <strong>O que acontece a seguir:</strong> o novo sócio-gerente recebe o pedido de
                            RGPD dele, com os dados da empresa. O RGPD do processo só fica completo quando
                            todos os sócios-gerentes tiverem assinado.
                        </p>
                        {rewinds && (
                            <p>
                                O processo recua de <strong>«{currentStage}»</strong> para
                                <strong> «RGPD enviado»</strong> até ele assinar; se recusar ou nunca assinar,
                                podes removê-lo.
                            </p>
                        )}
                    </div>
                    ) : (
                    <div className="rounded-lg bg-amber-50 text-amber-800 text-sm px-4 py-3 space-y-1">
                        <p>
                            <strong>O que acontece a seguir:</strong> o novo titular recebe o pedido de RGPD dele
                            e, depois de assinar, o pedido de documentos é reenviado ao 1.º titular com as
                            categorias dos dois. O prazo de 30 dias da documentação recomeça nessa altura.
                        </p>
                        {rewinds && (
                            <p>
                                O processo recua de <strong>«{currentStage}»</strong> para
                                <strong> «RGPD enviado»</strong> enquanto isso — mas a documentação já submetida
                                pelo 1.º titular, e as validações já feitas, mantêm-se. Volta a andar sozinho
                                assim que o novo titular assinar; se ele recusar ou nunca assinar, podes removê-lo.
                            </p>
                        )}
                    </div>
                    )}

                    {errors.titular && (
                        <p className="text-sm text-danger">{errors.titular}</p>
                    )}

                    {field('Nome', 'name', 'text', 'Nome completo')}
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        {field('Data de Nascimento', 'birth_date', 'date')}
                        {field('NIF (opcional)', 'nif', 'text', isCompany ? 'Preenchido no RGPD' : 'Preenchido pelo titular no RGPD')}
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        {field('Email', 'email', 'email', isCompany ? 'socio@empresa.pt' : 'titular2@email.pt')}
                        {field('Contacto Telefónico', 'phone', 'tel', '+351 911 111 111')}
                    </div>

                    <div className="flex justify-end">
                        <Button
                            type="button"
                            onClick={handleSubmit}
                            disabled={saving}
                            variant="primary" size="md"
                        >
                            {saving ? 'A adicionar…' : 'Adicionar e enviar RGPD'}
                        </Button>
                    </div>
                </div>
            )}

            <DeleteConfirmationDialog
                isOpen={confirming}
                onClose={() => setConfirming(false)}
                onConfirm={handleSubmit}
                title={isCompany ? 'Adicionar sócio-gerente a um processo em curso' : 'Adicionar 2.º titular a um processo em curso'}
                description={isCompany
                    ? `O processo está em «${currentStage}» e vai recuar para «RGPD enviado» até `
                        + `${form.name || 'o novo sócio-gerente'} assinar o RGPD. Se ele recusar ou nunca assinar, podes removê-lo para retomar.`
                    : `O processo está em «${currentStage}» e vai recuar para «RGPD enviado» até `
                    + `${form.name || 'o novo titular'} assinar o RGPD e entregar os documentos dele. `
                    + 'A documentação que o 1.º titular já submeteu — e as validações já feitas — mantêm-se. '
                    + 'Até ele assinar, a página de documentos do cliente fica em espera e não aceita nada; '
                    + 'assim que assinar, o pedido de documentos é reenviado com as categorias dos dois e o '
                    + 'processo volta a andar sozinho. Se ele recusar ou nunca assinar, podes removê-lo para retomar.'
                }
                confirmText={isCompany ? 'Adicionar sócio-gerente' : 'Adicionar titular'}
                loading={saving}
            />
        </div>
    );
}

// Process Notes Card Component (Comment List)
// `composerOnly` (LF-100452): a timeline única mostra as notas ela própria; o que
// fica aqui é o compositor — atribuição, vias de entrega e anexo —, sem cartão
// nem lista. `preset="whatsapp"` abre-o já atribuído ao Cliente e com a via
// WhatsApp ligada.
function ProcessNotesCard({ proposalId, initialNotes = [], auth, canAdd = false, canEmailClient = false, hasPartner = false, whatsappMeta = null, composerOnly = false, preset = 'note', onDone = null, onCancel = null }) {
    const holderNouns = useHolderNouns();
    const [notes, setNotes] = useState(initialNotes || []);
    const [newNote, setNewNote] = useState("");
    const [isSaving, setIsSaving] = useState(false);
    const [collapsed, setCollapsed] = useCollapseMemory('notes');
    // Atribuição da nota + canais de entrega do alerta.
    const [assign, setAssign] = useState({ consultor: false, cliente: preset === 'whatsapp', parceiro: false });
    const [assignOpen, setAssignOpen] = useState(true);
    const [channels, setChannels] = useState({ email: false, site: false, whatsapp: preset === 'whatsapp' });
    const [channelsOpen, setChannelsOpen] = useState(true);
    // Um PDF ou uma imagem que segue ao cliente por WhatsApp, depois do texto
    // (LF-100371). Só com a via WhatsApp escolhida e para quem vê os documentos
    // do processo (whatsappMeta.can_attach); o servidor verifica tudo outra vez.
    const [attachment, setAttachment] = useState(null);
    const attachmentInputRef = useRef(null);

    // LF-100467: a quem do casal segue a cópia ao cliente (WhatsApp e email).
    // Explícito e visível; por omissão o 1.º titular, nunca «quem escreveu por
    // último». O servidor volta a validar que o titular é deste processo.
    const recipients = whatsappMeta?.recipients || [];
    const defaultRecipientId = whatsappMeta?.default_recipient_id != null ? String(whatsappMeta.default_recipient_id) : '';
    const [holderId, setHolderId] = useState(defaultRecipientId);
    useEffect(() => {
        if (!recipients.some((r) => String(r.id) === holderId)) setHolderId(defaultRecipientId);
    }, [defaultRecipientId, recipients.length]);
    const selectedRecipient = recipients.find((r) => String(r.id) === holderId) || null;
    // O estado de resposta é o DESTE titular (janela, consentimento, telefone).
    const replyMeta = selectedRecipient ? { ...whatsappMeta, reply_state: selectedRecipient.reply_state } : whatsappMeta;

    // O "outro" interlocutor interno depende de quem escreve a nota: se o autor
    // é o Consultor, o destinatário interno é a Gestora de Crédito; se é a
    // Gestora/CEO, é o Consultor. O valor gravado mantém-se "consultor" (o slot
    // do interlocutor interno); só muda o rótulo e, no backend, o encaminhamento.
    const authorRoleNames = (auth?.user?.roles || []).map((r) => (typeof r === 'string' ? r : r?.name));
    const authorIsConsultant = authorRoleNames.includes('Consultant');
    const counterpartLabel = authorIsConsultant ? 'Gestora de Crédito' : 'Consultor';

    // Update notes when initialNotes changes (after reload)
    useEffect(() => {
        setNotes(initialNotes || []);
    }, [initialNotes]);

    // O canal "Site" (sino in-app) só faz sentido para destinatários com conta
    // na app — o Gestor(a) de Crédito (token "consultor"). Nem o cliente nem o
    // Parceiro de Negócio têm login (o parceiro é um contacto, não um
    // utilizador), por isso sem o Gestor(a) de Crédito na atribuição o Site é
    // desativado e desmarcado.
    const siteDisabled = !assign.consultor;
    useEffect(() => {
        if (siteDisabled) {
            setChannels((c) => (c.site ? { ...c, site: false } : c));
        }
    }, [siteDisabled]);

    // O WhatsApp só chega ao CLIENTE — não há canal para o consultor nem para o
    // Parceiro(a) de Negócio — e só dentro da janela de 24 horas que a Meta abre
    // depois de uma mensagem do cliente. O servidor é o portão (replyStateFor);
    // isto é a mesma verdade mostrada antes de a pessoa escrever, para não
    // escrever uma mensagem que não vai sair.
    const whatsappDisabled = !assign.cliente || replyMeta?.reply_state !== 'ok';
    useEffect(() => {
        if (whatsappDisabled) {
            setChannels((c) => (c.whatsapp ? { ...c, whatsapp: false } : c));
        }
    }, [whatsappDisabled]);

    // O anexo só existe com a via WhatsApp: desmarcá-la leva o ficheiro, para
    // não ficar escondido à espera de ir numa nota que já não o manda.
    const canAttach = !!whatsappMeta?.can_attach && channels.whatsapp && !whatsappDisabled;
    const clearAttachment = () => {
        setAttachment(null);
        if (attachmentInputRef.current) attachmentInputRef.current.value = '';
    };
    useEffect(() => {
        if (!canAttach && attachment) clearAttachment();
    }, [canAttach]);
    const attachmentProblem = whatsappAttachmentProblem(attachment);

    // Porque é que o WhatsApp está cinzento. A falta de "Cliente" é nossa e
    // explica-se aqui; tudo o resto é o estado que o servidor calcula e que o
    // painel da conversa já explica por palavras — reaproveitadas, para as duas
    // partes do ecrã não dizerem o mesmo de maneiras diferentes.
    const whatsappChannelHint = !assign.cliente
        ? 'O WhatsApp só chega ao cliente — atribui a nota ao Cliente para ativares esta via.'
        : (whatsappReplyHint(replyMeta, holderNouns) || 'O canal de WhatsApp não está disponível neste momento.');

    // "Todos" só pode marcar o que está disponível.
    const availableChannels = [
        'email',
        ...(siteDisabled ? [] : ['site']),
        ...(whatsappDisabled ? [] : ['whatsapp']),
    ];

    // Sem Parceiro de Negócio associado ao processo não há para quem enviar —
    // a opção fica desativada e desmarcada.
    useEffect(() => {
        if (!hasPartner && assign.parceiro) {
            setAssign((a) => ({ ...a, parceiro: false }));
        }
    }, [hasPartner]);

    const resetForm = () => {
        setNewNote("");
        setAssign({ consultor: false, cliente: false, parceiro: false });
        setChannels({ email: false, site: false, whatsapp: false });
        setHolderId(defaultRecipientId);
        clearAttachment();
    };

    // O seletor aparece quando a nota segue ao cliente por WhatsApp ou email.
    // Fica visível também enquanto um titular não predefinido está escolhido e o
    // WhatsApp se desmarcou sozinho (sem consentimento): sem seletor, a escolha
    // ficava escondida e o WhatsApp cinzento sem saída.
    const showRecipient = assign.cliente && (channels.email || channels.whatsapp || (whatsappDisabled && holderId !== defaultRecipientId)) && recipients.length > 0;

    const assignedTo = () => {
        const tokens = [];
        if (assign.consultor) tokens.push("consultor");
        if (assign.cliente) tokens.push("cliente");
        if (assign.parceiro) tokens.push("parceiro");
        return tokens.length ? tokens.join(",") : null;
    };
    const selectedChannels = () => Object.entries(channels).filter(([, v]) => v).map(([k]) => k);

    const handleAddNote = async () => {
        if (!proposalId || !newNote.trim() || attachmentProblem) return;

        setIsSaving(true);
        try {
            const sendAttachment = canAttach && attachment;
            await router.post(route('process.add-note', { id: proposalId }), {
                note: newNote,
                assigned_to: assignedTo(),
                delivery_channels: selectedChannels(),
                ...(showRecipient && holderId ? { holder_id: Number(holderId) } : {}),
                ...(sendAttachment ? { whatsapp_attachment: attachment } : {}),
            }, {
                // Com um ficheiro o pedido vai em multipart; sem ele, fica como
                // sempre foi.
                forceFormData: !!sendAttachment,
                preserveScroll: true,
                // Reload the page data on success; on a validation error (e.g.
                // a refused attachment) keep what she wrote and chose — only the
                // error changes (validação do #434).
                preserveState: 'errors',
                onSuccess: (page) => {
                    resetForm();
                    onDone?.();
                    // A nota grava sempre, mas a cópia por email pode não ter
                    // saído — titular sem email, relay a recusar, ou o tipo
                    // desligado nas Definições de Email. Um "Nota adicionada"
                    // seco nesses casos dava o destinatário por contactado.
                    //
                    // O título é neutro de propósito: o aviso já não é só sobre
                    // o cliente, cobre também o consultor e o parceiro.
                    const warning = page?.props?.flash?.warning;
                    if (warning) {
                        // A warning that is only about WhatsApp (the channel,
                        // or an attachment that did not go) must not be titled
                        // as an e-mail failure. E-mail warnings always say the
                        // e-mail «NÃO» went, or that it went to some.
                        const aboutEmail = /\bemails?\b[^.]*\bN[ÃA]O\b|o email seguiu/i.test(warning);
                        handleToast({
                            message: aboutEmail ? 'Nota adicionada, mas o email não saiu' : 'Nota adicionada, com um aviso',
                            description: warning,
                            type: 'warning',
                        });
                    } else {
                        handleToast({ message: 'Nota adicionada', type: 'success' });
                    }
                },
                onError: (errors) => {
                    handleToast({
                        message: 'Não foi possível adicionar a nota',
                        description: Object.values(errors)[0] || 'Tente novamente.',
                        type: 'error',
                    });
                },
                onFinish: () => {
                    setIsSaving(false);
                }
            });
        } catch (error) {
            handleToast({
                message: 'Não foi possível adicionar a nota',
                description: 'Ocorreu um erro inesperado. Tente novamente.',
                type: 'error',
            });
            setIsSaving(false);
        }
    };

    const formatDatePt = (dateString) => {
        const date = new Date(dateString);
        const day = String(date.getDate()).padStart(2, '0');
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const year = date.getFullYear();
        const hours = String(date.getHours()).padStart(2, '0');
        const minutes = String(date.getMinutes()).padStart(2, '0');
        return `${day}/${month}/${year} às ${hours}h${minutes}`;
    };

    const CHANNEL_LABELS = { email: "Email", site: "Site", whatsapp: "WhatsApp" };
    const channelsSummary = (list) => (list && list.length ? list.map((c) => CHANNEL_LABELS[c] || c).join(", ") : null);
    // O slot "consultor" representa o interlocutor interno (#159 chat): se o
    // autor da nota é o Consultor (role_code "CO"), esse interlocutor é a
    // Gestora de Crédito; caso contrário, é o Consultor. "ambos" é o valor
    // legado (= consultor + cliente); notas novas guardam uma lista de tokens
    // separada por vírgulas (LF-242, que acrescenta "parceiro").
    const assignedLabel = (a, noteUser = null) => {
        if (!a) return null;
        const cp = noteUser?.role_code === "CO" ? "Gestora de Crédito" : "Consultor";
        const LABELS = { consultor: cp, cliente: "Cliente", parceiro: "Parceiro de Negócio" };
        const tokens = a === "ambos" ? ["consultor", "cliente"] : String(a).split(",");
        const labels = tokens.map((t) => LABELS[t?.trim()]).filter(Boolean);
        if (!labels.length) return null;
        // Lista em PT: "A", "A e B", "A, B e C" (sem "e" repetido).
        if (labels.length === 1) return labels[0];
        return `${labels.slice(0, -1).join(", ")} e ${labels[labels.length - 1]}`;
    };

    const newNoteForm = canAdd ? (
        <div className={composerOnly ? "space-y-4" : "border-t border-neutral-100 pt-5 mt-5 space-y-4"}>
            {/* 8 linhas e redimensionável (LF-100174). */}
            <MessageTextarea
                value={newNote}
                onChange={(e) => setNewNote(e.target.value)}
                placeholder="Insere aqui as tuas observações…"
            />

            {/* Atribuição */}
            <div>
                <button type="button" onClick={() => setAssignOpen((v) => !v)} className="w-full flex items-center justify-between bg-neutral-100 rounded-2xl px-4 py-3 text-sm text-neutral-600">
                    <span>A quem queres atribuir esta nota?</span>
                    <FaChevronDown className={`text-accent transition-transform ${assignOpen ? "rotate-180" : ""}`} />
                </button>
                {assignOpen && (
                    <div className="bg-neutral-100 rounded-2xl px-4 py-3 mt-2 space-y-2.5">
                        {/* #159: o slot "consultor" é o interlocutor interno
                            e o rótulo depende de quem escreve — Gestora de
                            Crédito (autor Consultor) ou Consultor (autor GC/CEO). */}
                        <label className="flex items-center gap-2 text-sm text-neutral-700 cursor-pointer">
                            <input type="checkbox" checked={assign.consultor} onChange={(e) => setAssign((a) => ({ ...a, consultor: e.target.checked }))} className="w-5 h-5 rounded-lg border-neutral-300 text-accent focus:ring-accent" /> {counterpartLabel}
                        </label>
                        <label className="flex items-center gap-2 text-sm text-neutral-700 cursor-pointer">
                            <input type="checkbox" checked={assign.cliente} onChange={(e) => setAssign((a) => ({ ...a, cliente: e.target.checked }))} className="w-5 h-5 rounded-lg border-neutral-300 text-accent focus:ring-accent" /> Cliente
                        </label>
                        <label className={`flex items-center gap-2 text-sm ${hasPartner ? "text-neutral-700 cursor-pointer" : "text-neutral-400 cursor-not-allowed"}`} title={hasPartner ? undefined : "Associe um Parceiro de Negócio ao processo para o poder incluir."}>
                            <input type="checkbox" disabled={!hasPartner} checked={hasPartner && assign.parceiro} onChange={(e) => setAssign((a) => ({ ...a, parceiro: e.target.checked }))} className="w-5 h-5 rounded-lg border-neutral-300 text-accent focus:ring-accent disabled:opacity-50" /> Parceiro de Negócio
                        </label>
                    </div>
                )}
            </div>

            {/* Canais de entrega */}
            <div>
                <button type="button" onClick={() => setChannelsOpen((v) => !v)} className="w-full flex items-center justify-between bg-neutral-100 rounded-2xl px-4 py-3 text-sm text-neutral-600 text-left gap-2">
                    <span>Por que via queres que seja entregue um alerta desta nota?</span>
                    <FaChevronDown className={`text-accent transition-transform flex-shrink-0 ${channelsOpen ? "rotate-180" : ""}`} />
                </button>
                {channelsOpen && (
                    <div className="bg-neutral-100 rounded-2xl px-4 py-3 mt-2 space-y-2.5">
                        {[
                            ["email", "Email", false, undefined],
                            ["site", `Site (apenas ${counterpartLabel.toLowerCase()})`, siteDisabled, `O Site só se aplica ao interlocutor interno — inclui ${counterpartLabel} na atribuição para o ativar.`],
                            ["whatsapp", "WhatsApp (só ao cliente)", whatsappDisabled, whatsappChannelHint],
                        ].map(([k, lbl, disabled, why]) => (
                            <label key={k} className={`flex items-center gap-2 text-sm ${disabled ? "text-neutral-400 cursor-not-allowed" : "text-neutral-700 cursor-pointer"}`} title={disabled ? why : undefined}>
                                <input type="checkbox" disabled={disabled} checked={disabled ? false : channels[k]} onChange={(e) => setChannels((c) => ({ ...c, [k]: e.target.checked }))} className="w-5 h-5 rounded-lg border-neutral-300 text-accent focus:ring-accent disabled:opacity-50" /> {lbl}
                            </label>
                        ))}
                        {canAttach && (
                            <div className="ml-7 space-y-1">
                                <p className="text-xs font-bold text-neutral-600">
                                    Anexo para o cliente (opcional) — PDF até 100 MB ou imagem JPG/PNG até 5 MB
                                </p>
                                {/* The platform's pt-PT file field (LF-100384): the
                                    browser's own control reads «Choose File». */}
                                <FileInput
                                    ref={attachmentInputRef}
                                    file={attachment}
                                    accept={WHATSAPP_ATTACHMENT_ACCEPT}
                                    onChange={(e) => setAttachment(e.target.files?.[0] || null)}
                                    buttonClassName="bg-white text-primary hover:bg-neutral-100 border border-neutral-200"
                                />
                                {attachment && !attachmentProblem && (
                                    <p className="text-[11px] text-neutral-500">
                                        Segue por WhatsApp a seguir ao texto da nota.{" "}
                                        <button type="button" onClick={clearAttachment} className="font-bold underline underline-offset-2">Remover</button>
                                    </p>
                                )}
                                {attachmentProblem && (
                                    <p className="text-[11px] font-semibold text-red-600">{attachmentProblem}</p>
                                )}
                            </div>
                        )}
                        {/* "Todos" = todas as vias DISPONÍVEIS. Enumera-se a partir do
                            estado em vez de as listar à mão: com os canais escritos um a
                            um, o terceiro ficava de fora sem ninguém dar por isso. */}
                        <label className="flex items-center gap-2 text-sm text-neutral-700 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={availableChannels.length > 0 && availableChannels.every((k) => channels[k])}
                                onChange={(e) => setChannels((c) => ({
                                    ...c,
                                    ...Object.fromEntries(availableChannels.map((k) => [k, e.target.checked])),
                                }))}
                                className="w-5 h-5 rounded-lg border-neutral-300 text-accent focus:ring-accent"
                            /> Todos
                        </label>
                    </div>
                )}
            </div>

            {/* LF-100467 — destinatário explícito da cópia ao cliente. */}
            {showRecipient && (
                <div className="bg-neutral-100 rounded-2xl px-4 py-3 space-y-1.5" data-testid="note-recipient">
                    <label htmlFor="note-recipient-select" className="block text-sm font-bold text-neutral-700">Enviar ao cliente: a quem?</label>
                    <select
                        id="note-recipient-select"
                        value={holderId}
                        onChange={(e) => setHolderId(e.target.value)}
                        className="w-full rounded-lg border-neutral-300 text-sm"
                    >
                        {recipients.map((r) => (
                            <option key={r.id} value={String(r.id)}>{r.label}{r.name ? ` ${r.name}` : ''}</option>
                        ))}
                    </select>
                    {selectedRecipient && selectedRecipient.reply_state !== 'ok' && (
                        <p className="text-xs text-amber-700" data-testid="note-recipient-hint">
                            WhatsApp indisponível para o {selectedRecipient.label}: {whatsappReplyHint(selectedRecipient, holderNouns)}
                        </p>
                    )}
                    {selectedRecipient && (
                        <p className="text-xs text-neutral-600">
                            {channels.whatsapp && <span>WhatsApp: {selectedRecipient.phone || 'sem telefone'}</span>}
                            {channels.whatsapp && channels.email && ' · '}
                            {channels.email && <span>Email: {selectedRecipient.email || 'sem email'}</span>}
                        </p>
                    )}
                </div>
            )}

            {/* Ações */}
            <div className="flex justify-end gap-3">
                <button type="button" onClick={() => { resetForm(); onCancel?.(); }} disabled={isSaving} className="bg-accent/80 text-white px-8 py-2.5 rounded-full text-sm font-bold hover:bg-accent disabled:opacity-50">Anular</button>
                <button type="button" onClick={handleAddNote} disabled={!newNote.trim() || isSaving || !!attachmentProblem} className="bg-accent text-white px-8 py-2.5 rounded-full text-sm font-bold hover:bg-accent/90 disabled:opacity-50 inline-flex items-center gap-2">
                    {isSaving ? (<><FaSpinner className="animate-spin" /> A guardar...</>) : "Adicionar Nota"}
                </button>
            </div>
        </div>
    ) : null;

    if (composerOnly) return newNoteForm;

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            {/* Header */}
            <div className="flex items-center justify-between mb-6">
                <h2 className="text-xl font-bold text-neutral-900">Notas sobre o processo</h2>
                <div className="flex items-center gap-2">
                    <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}>
                        <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                    </button>
                </div>
            </div>

            {!collapsed && (
                <>
                    {/* LF-1459 — «Enviar email ao cliente», com anexos e o link
                        de resposta. Qualquer etapa; o servidor recusa num
                        processo fechado ou sem RGPD aceite. */}
                    {canEmailClient && <ClientEmailPanel proposalId={proposalId} />}

                    {/* Lista de notas */}
                    {/* Mais alto em desktop (LF-100174): as notas ao cliente são
                        parágrafos, não uma linha, e 400px mostravam duas. */}
                    <div className="space-y-4 max-h-[400px] lg:max-h-[640px] overflow-y-auto">
                        {notes.length === 0 ? (
                            <p className="text-neutral-600 text-sm py-4">Ainda não há notas. Adiciona a primeira abaixo.</p>
                        ) : (
                            notes.map((note) => (
                                <div key={note.id}>
                                    <span className="block text-sm font-bold text-neutral-900 mb-1">{note.user.role_label || note.user.name}</span>
                                    <div className="flex items-center gap-3">
                                        <div className="bg-accent text-neutral-900 text-xs font-black w-11 h-11 rounded-full flex items-center justify-center flex-shrink-0">
                                            {note.user.role_code || (note.user.name?.[0] || "?").toUpperCase()}
                                        </div>
                                        {/* rounded-2xl e não rounded-full (LF-100174): numa
                                            nota de vários parágrafos o raio da pílula crescia
                                            com a altura e comia o texto nos cantos. */}
                                        <div className="flex-1 bg-neutral-100 rounded-2xl px-4 py-2.5 text-sm text-neutral-700 min-w-0">
                                            <span className="whitespace-pre-wrap break-words">{note.note}</span>
                                        </div>
                                        <span className="text-xs text-neutral-600 whitespace-nowrap">{formatDatePt(note.created_at)}</span>
                                    </div>
                                    {(note.assigned_to || (note.delivery_channels && note.delivery_channels.length > 0)) && (
                                        <div className="ml-14 mt-1 text-xs text-neutral-600">
                                            {assignedLabel(note.assigned_to, note.user) && <span>Para: {assignedLabel(note.assigned_to, note.user)}{note.recipient_label ? ` (${note.recipient_label})` : ''}</span>}
                                            {channelsSummary(note.delivery_channels) && <span>{assignedLabel(note.assigned_to, note.user) ? " · " : ""}Via: {channelsSummary(note.delivery_channels)}</span>}
                                        </div>
                                    )}
                                </div>
                            ))
                        )}
                    </div>

                    {/* Nova nota */}
                    {newNoteForm}
                </>
            )}
        </div>
    );
}

// ---- Simulation Map helpers — moved to @/lib/simulationMap (shared with the
// public bank-choice page). Imported below with the same names.

// FINE auto-analysis: map-column key → { label, bucket }. Backend
// FineFieldMapper produces these exact keys. "rate" columns live in
// scenario.rates, the rest in scenario.expenses.
//
// Note what is NOT here: seguroVida. The life-insurance value of a bank's FINE
// is never used (Excel linha 340) — o seguro de vida aplicado é o nosso, vindo
// do simulador Real Vida. O backend também o remove, isto é a segunda barreira.
const FINE_MAP_FIELDS = {
    valorAquisicao: { label: "Valor de Aquisição", bucket: "expenses" },
    valorEmprestimo: { label: "Valor do empréstimo", bucket: "expenses" },
    prestacao: { label: "Mensalidade (período inicial)", bucket: "expenses" },
    duracao: { label: "Duração (anos)", bucket: "expenses" },
    multirriscos: { label: "Multirriscos", bucket: "expenses" },
    outrasObrigacoes: { label: "Custos Contratuais", bucket: "expenses" },
    custosOperacao: { label: "Despesas de escritura (DPA)", bucket: "expenses" },
    // 08/09: os impostos voltaram a ser de cada banco (o Selo sobre o crédito
    // muda com o montante que cada banco aprova) — a FINE preenche só a sua coluna.
    impostosEscritura: { label: "Impostos de escritura (IMT + Selo)", bucket: "expenses" },
    spread: { label: "Spread", bucket: "rates" },
    euribor: { label: "TAN", bucket: "rates" },
    estruturaTaxa: { label: "Estrutura da taxa", bucket: "rates" },
};

// Build the save payload for the Mapa de Simulações from the in-memory scenarios.
// Pure + deterministic (fixed key order) so its JSON doubles as a dirty-check key.
//
// IMPORTANT — this is the SINGLE SOURCE OF TRUTH for what an auto-save writes.
// Because updateSimulationMap() does delete-then-recreate, EVERY column the
// controller writes MUST be produced here; any column missing here would be
// nulled once a second by the auto-save (see PR #186 HIGH-4). A test
// (SimMapPayloadCoverageTest) asserts this builder covers every column the
// controller writes, so a future field addition that misses this builder fails.
// #190 folded type/scenario_type, expenses.seguroVidaFonte,
// expenses.impostosEscritura and rates.estruturaTaxa into THIS function (and the
// controller) — there is deliberately no second payload path.
function buildSimMapPayload(scenarios) {
    return scenarios.map(s => ({
        name: s.name || null,
        // Um dos cinco cenários de taxa (LF-343); null nos cenários livres.
        type: s.type || null,
        // LF-1467: identidade de um cenário EXTRA do mesmo tipo (null = o de sempre).
        key: s.key || null,
        // Vai SEMPRE vazio desde 08/09: os impostos são de cada coluna e o
        // servidor, sem valor comum, guarda cada célula tal e qual. A chave
        // fica porque o controlador continua a escrevê-la (coverage test).
        impostos_escritura_comum: "",
        // Drop half-added, unnamed bank columns (BLOCKER-2): a "+ Adicionar
        // banco" column with no name yet must never block the rest of the map
        // (the endpoint requires banks.*.name). The column stays in the UI; it
        // simply isn't sent until it has a name. `origIndex` keeps every
        // per-bank value array aligned to the ORIGINAL column position.
        banks: s.banks
            .map((bankName, origIndex) => ({ bankName, origIndex }))
            .filter(({ bankName }) => (bankName || "").trim() !== "")
            .map(({ bankName, origIndex }) => ({
                name: bankName,
                // Valor do empréstimo por banco (guardado na coluna loan_amount).
                loan_amount: s.expenses.valorEmprestimo[origIndex] || "",
                expenses: {
                    valorAquisicao: s.expenses.valorAquisicao[origIndex] || "",
                    valorEmprestimo: s.expenses.valorEmprestimo[origIndex] || "",
                    prestacao: s.expenses.prestacao[origIndex] || "",
                    duracao: s.expenses.duracao[origIndex] || "",
                    seguroVida: s.expenses.seguroVida[origIndex] || "",
                    // Proveniência do seguro de vida (linha 340): "simulador_lf"
                    // quando veio do nosso simulador. Nunca da FINE do banco.
                    seguroVidaFonte: s.expenses.seguroVidaFonte?.[origIndex] || "",
                    // LF-100233 — qual BankFine preencheu esta coluna, se
                    // alguma; permite ao FineReportWriter excluir um banco
                    // cuja FINE foi entretanto apagada.
                    sourceBankFineId: s.expenses.sourceBankFineId?.[origIndex] || "",
                    multirriscos: s.expenses.multirriscos[origIndex] || "",
                    outrasObrigacoes: s.expenses.outrasObrigacoes[origIndex] || "",
                    custosOperacao: s.expenses.custosOperacao[origIndex] || "",
                    // IMT + Selo desta coluna — de cada banco desde 08/09. A flag
                    // "próprio" já não governa nada (vai vazia; ver o comum acima).
                    impostosEscritura: s.expenses.impostosEscritura?.[origIndex] || "",
                    impostosEscrituraProprio: "",
                    // LF-1163: "calculado_lf" quando é o nosso cálculo de IMT + Selo.
                    impostosEscrituraFonte: s.expenses.impostosEscrituraFonte?.[origIndex] || "",
                    // Total mensal recorrente — VAZIO enquanto faltar uma das
                    // parcelas (prestação / seguro de vida / multirriscos). Um
                    // "0,00€" gravado aqui viajava para o relatório FINE (que lê
                    // despesas_totais) como se fosse o custo mensal do banco.
                    despesasTotais: (() => {
                        const total = simTotalValueOrNull(s, origIndex, "mensal");
                        return total === null ? "" : simFmtMoney(total);
                    })(),
                },
                rates: {
                    spread: s.rates.spread[origIndex] || "",
                    euribor: s.rates.euribor[origIndex] || "",
                    // Texto da estrutura da taxa (decisão D2) — nunca uma projeção.
                    estruturaTaxa: s.rates.estruturaTaxa?.[origIndex] || "",
                },
            })),
    }));
}

// Stable string of the payload — two states with the same key are equal, so a
// save is skipped when nothing actually changed (avoids spamming the server and
// prevents any save-loop).
function simMapPayloadKey(scenarios) {
    return JSON.stringify(buildSimMapPayload(scenarios));
}

// Relógio da última gravação — "14:32:07" no próprio dia, "21/08/2026 às 14:32"
// quando a gravação vem de um dia anterior (o carimbo agora sobrevive a um
// refresh, por isso pode ser bem mais antigo do que a sessão atual).
function simMapClock(date) {
    const today = new Date();
    const sameDay = date.getDate() === today.getDate()
        && date.getMonth() === today.getMonth()
        && date.getFullYear() === today.getFullYear();
    if (sameDay) {
        return date.toLocaleTimeString('pt-PT', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }
    return `${date.toLocaleDateString('pt-PT')} às ${date.toLocaleTimeString('pt-PT', { hour: '2-digit', minute: '2-digit' })}`;
}

// Inline auto-save status indicator (no modal, no button): sem "Guardar" a GC
// precisa de ver, sem ambiguidade, que o mapa ficou gravado e a que horas.
function SimMapSaveStatus({ status, lastSavedAt, onRetry, onReload, onForceSave }) {
    if (status === 'saving') {
        return (
            <span className="inline-flex items-center gap-1.5 text-xs text-neutral-600">
                <FaSpinner className="animate-spin" /> A guardar…
            </span>
        );
    }
    if (status === 'conflict') {
        // Optimistic-concurrency conflict (MED-6): another editor saved a newer
        // version. We do NOT overwrite on our own — the auto-save pauses and the
        // GC decides: reload and see theirs, or keep what she has and force it.
        // Both exits must exist; a conflict with only "Recarregar" is a dead end
        // that silently throws away everything typed since.
        return (
            <span className="inline-flex items-center gap-2 text-xs text-warning font-medium">
                Alterado por outro utilizador
                <button type="button" onClick={onReload} className="underline hover:no-underline">Recarregar</button>
                <button type="button" onClick={onForceSave} className="underline hover:no-underline">Guardar assim mesmo</button>
            </span>
        );
    }
    if (status === 'error') {
        return (
            <span className="inline-flex items-center gap-2 text-xs text-danger font-medium">
                Erro ao guardar
                <button type="button" onClick={onRetry} className="underline hover:no-underline">Tentar novamente</button>
            </span>
        );
    }
    if (lastSavedAt) {
        return (
            <span className="inline-flex items-center gap-1.5 text-xs text-success font-medium">
                Última gravação automática efetuada a {simMapClock(lastSavedAt)}
            </span>
        );
    }
    // Nunca gravado (mapa novo): sem botão e sem carimbo, o espaço ficaria vazio
    // e nada diria à GC que o mapa se grava sozinho.
    return (
        <span className="inline-flex items-center gap-1.5 text-xs text-neutral-600">
            As alterações são guardadas automaticamente.
        </span>
    );
}

// Simulation Map Card Component
// LF-100380 — the bank already has a FINE in this scenario: nothing is ever
// deleted just because bank + scenario match, the GC chooses. Shared by the
// analysis review dialog and the manual «Carregar FINE» dialog. Module-level
// on purpose: a component declared inside another remounts on every render
// and the name field would lose focus.
function FineConflictChoice({ conflicts = [], bankName = '', choice = '', replaceFineId = '', offerLabel = '', canBeMain = false, onChange, radioName = 'fine-choice', inputId = 'fine-offer-label', allowNewScenario = false, scenarioName = '', scenarioInputId = 'fine-scenario-name' }) {
    const offerName = fineOfferColumnName(bankName, offerLabel);
    return (
        <fieldset className="mb-3 rounded-lg border border-amber-300 bg-amber-50 p-3" data-testid="fine-conflict-choice">
            <legend className="px-1 text-xs font-semibold text-amber-800">
                Este banco já tem {conflicts.length === 1 ? 'uma FINE' : `${conflicts.length} FINEs`} neste cenário
            </legend>
            <p className="text-xs text-amber-800 mb-2">
                {conflicts.map(f => `«${fineConflictLabel(f, bankName)}»`).join(', ')}.
                {' '}O que é esta FINE?
            </p>
            {canBeMain && (
                <label className="flex items-start gap-2 text-xs sm:text-sm text-neutral-900 mb-2 cursor-pointer">
                    <input
                        type="radio"
                        name={radioName}
                        value="main"
                        checked={choice === 'main'}
                        onChange={() => onChange({ fineChoice: 'main' })}
                        className="mt-0.5 accent-primary"
                    />
                    <span>
                        <strong>Submeter como a FINE principal do banco</strong>
                        <span className="block text-xs text-neutral-700">Este banco não tem FINE principal neste cenário: esta fica na coluna «{bankName}», e as outras mantêm-se.</span>
                    </span>
                </label>
            )}
            <label className="flex items-start gap-2 text-xs sm:text-sm text-neutral-900 mb-2 cursor-pointer">
                <input
                    type="radio"
                    name={radioName}
                    value="replace"
                    checked={choice === 'replace'}
                    onChange={() => onChange({ fineChoice: 'replace' })}
                    className="mt-0.5 accent-primary"
                />
                <span>
                    <strong>Substituir a FINE existente</strong>
                    <span className="block text-xs text-neutral-700">É a versão atualizada da mesma FINE: a anterior é apagada e esta fica no lugar dela, na mesma coluna do mapa.</span>
                </span>
            </label>
            {choice === 'replace' && conflicts.length > 1 && (
                <select
                    aria-label="FINE a substituir"
                    value={replaceFineId || ''}
                    onChange={(e) => onChange({ replaceFineId: e.target.value })}
                    className="w-full rounded-lg px-3 py-2 mb-2 text-sm bg-white text-neutral-900 border border-amber-200 focus:ring-2 focus:ring-primary"
                >
                    <option value="">Escolher a FINE a substituir…</option>
                    {conflicts.map(f => (
                        <option key={f.id} value={String(f.id)}>{fineConflictLabel(f, bankName)}</option>
                    ))}
                </select>
            )}
            <label className="flex items-start gap-2 text-xs sm:text-sm text-neutral-900 cursor-pointer">
                <input
                    type="radio"
                    name={radioName}
                    value="new_offer"
                    checked={choice === 'new_offer'}
                    onChange={() => onChange({ fineChoice: 'new_offer' })}
                    className="mt-0.5 accent-primary"
                />
                <span>
                    <strong>Nova coluna neste cenário</strong>
                    <span className="block text-xs text-neutral-700">É outra oferta do mesmo banco para o mesmo caso: as duas FINEs ficam, em colunas lado a lado, no mesmo cenário.</span>
                </span>
            </label>
            {choice === 'new_offer' && (
                <div className="mt-2 pl-6">
                    <label className="block text-xs font-semibold text-neutral-800 mb-1" htmlFor={inputId}>
                        Nome da nova coluna (cabeçalho)
                    </label>
                    <input
                        id={inputId}
                        type="text"
                        maxLength={60}
                        value={offerLabel || ''}
                        onChange={(e) => onChange({ offerLabel: e.target.value })}
                        className="w-full rounded-lg px-3 py-2 text-sm bg-white text-neutral-900 border border-amber-200 focus:ring-2 focus:ring-primary"
                    />
                    <p className="text-xs text-neutral-700 mt-1">
                        {offerName
                            ? <>A coluna vai chamar-se <strong>«{offerName}»</strong>.</>
                            : <>Escreva o que distingue esta oferta (ex.: «{bankName} – Aquisição + obras»).</>}
                    </p>
                </div>
            )}
            {allowNewScenario && (
                <label className="flex items-start gap-2 text-xs sm:text-sm text-neutral-900 mt-2 cursor-pointer">
                    <input
                        type="radio"
                        name={radioName}
                        value="new_scenario"
                        checked={choice === 'new_scenario'}
                        onChange={() => onChange({ fineChoice: 'new_scenario' })}
                        className="mt-0.5 accent-primary"
                    />
                    <span>
                        <strong>Novo cenário</strong>
                        <span className="block text-xs text-neutral-700">É outro caso (montante ou finalidade diferentes): abre um separador novo no mapa, com tabela própria, onde entram depois as FINEs dos outros bancos para esse caso. A FINE existente mantém-se onde está.</span>
                    </span>
                </label>
            )}
            {allowNewScenario && choice === 'new_scenario' && (
                <div className="mt-2 pl-6">
                    <label className="block text-xs font-semibold text-neutral-800 mb-1" htmlFor={scenarioInputId}>
                        Nome do novo cenário (nome do separador)
                    </label>
                    <input
                        id={scenarioInputId}
                        type="text"
                        maxLength={60}
                        value={scenarioName || ''}
                        onChange={(e) => onChange({ scenarioName: e.target.value })}
                        className="w-full rounded-lg px-3 py-2 text-sm bg-white text-neutral-900 border border-amber-200 focus:ring-2 focus:ring-primary"
                    />
                    <p className="text-xs text-neutral-700 mt-1">
                        Pode mudar o nome mais tarde, no próprio separador.
                    </p>
                </div>
            )}
        </fieldset>
    );
}

export function SimulationMapCard({ processId, proposalId, processNumber = "", clientName = "", initialScenarios = [], initialMapVersion = 0, initialMapSavedAt = null, canEdit = false, defaultLoanCapital = "", fineProcessAmount = "", financingType = "", exclusiveBankColumn = null, defaultAcquisition = "", onRegisterPdf = null, fineExtractionEnabled = false, bankContacts = [], onRegisterFineAnalyzer = null, onFineAnalyzingChange = null, onFineErrorChange = null, lifeQuoteCoverages = "", bankFines = [], dpaCompositions = {}, bankChoice = {} }) {
    // Multiopções (cenários) + coluna "ATUAL" só nas Transferências: o cliente já
    // tem um empréstimo e quer comparar a situação atual com as opções de mudança.
    const isTransfer = financingType === 'Transferência';
    const [saveStatus, setSaveStatus] = useState('idle'); // 'idle' | 'saving' | 'saved' | 'error' | 'conflict'
    // Hora da última gravação. Semeada com o carimbo que vem do servidor para o
    // indicador não desaparecer a cada refresh — sem botão "Guardar", um espaço
    // vazio lê-se como "isto nunca foi gravado".
    const [lastSavedAt, setLastSavedAt] = useState(() => (initialMapSavedAt ? new Date(initialMapSavedAt) : null));
    const [collapsed, setCollapsed] = useCollapseMemory('simulation-map');
    const [view, setView] = useState("primeiroMes");
    const [activeIdx, setActiveIdx] = useState(0);

    const buildScenarios = (scen, capital, acquisition) => {
        if (scen && scen.length > 0) return scen.map(s => simScenarioFromBackend(s, capital, acquisition));
        return [simBlankScenario(0, capital, isTransfer, acquisition, null, exclusiveBankColumn)];
    };

    // LF-1163: os impostos de escritura já pedidos, por separador (identidade
    // estável, não a posição — ver simDeedTaxLedger). O mapa com que a página
    // abre fica registado como está: abrir um processo não recalcula nada.
    const deedTaxLedger = useRef(null);
    if (!deedTaxLedger.current) deedTaxLedger.current = simDeedTaxLedger();
    const [scenarios, setScenarios] = useState(() => {
        const list = buildScenarios(initialScenarios, defaultLoanCapital, defaultAcquisition);
        deedTaxLedger.current.prime(list);
        return list;
    });

    // Auto-save plumbing: refs so the debounce/flush logic always sees the latest
    // state without re-subscribing effects on every keystroke.
    const scenariosRef = useRef(scenarios);
    scenariosRef.current = scenarios;
    const savedKeyRef = useRef(null); // payload key of the last successful save (baseline)
    const savingRef = useRef(false);  // a save request is currently in flight (serialize)
    const doSaveRef = useRef(null);   // always points at the latest doSave closure
    const saveFailuresRef = useRef(0); // consecutive save failures (drives backoff; reset on success)
    const mapVersionRef = useRef(initialMapVersion); // optimistic-concurrency token (max row id)
    // A 409 pauses the auto-save until the GC picks an exit (reload / force).
    // Without this gate every later keystroke re-fires a save that can only 409
    // again, and the card looks broken while quietly dropping the work.
    const conflictRef = useRef(false);
    const conflictVersionRef = useRef(null); // server's current token, from the 409 body
    // Separador que a aplicação de uma FINE quer deixar selecionado. A submissão
    // que vem logo a seguir faz router.reload({ only: ['bankFines'] }) e o efeito
    // aqui em baixo repunha o separador 0, mandando para o PDF e para a página do
    // cliente o cenário antigo (vazio) em vez do que a FINE preencheu — validação
    // #190, secção 4. A ref segura a seleção enquanto as props do servidor
    // estiverem atrás do estado local. { proposalId, idx } — o proposalId evita
    // que uma seleção pendente se aplique a outro processo.
    const pendingActiveIdxRef = useRef(null);

    // Reload from backend when props change (after save / navigation).
    //
    // A comparação é por CONTEÚDO, não por referência: desde que a página se
    // recarrega sozinha quando o servidor muda (LF-1087), `initialScenarios`
    // chega como um array novo em cada atualização de fundo, mesmo quando o
    // mapa não mexeu — e a dependência por referência descartava o que a GC
    // estivesse a escrever na grelha. Só se recomeça quando os dados do
    // servidor são mesmo outros.
    const backendScenariosKey = JSON.stringify([initialScenarios, defaultLoanCapital, defaultAcquisition]);
    useEffect(() => {
        const rebuilt = buildScenarios(initialScenarios, defaultLoanCapital, defaultAcquisition);
        const pending = pendingActiveIdxRef.current;
        const pendingHere = pending !== null && pending.proposalId === proposalId;
        // Props atrasadas em relação ao estado local: o reload parcial da
        // submissão da FINE reentra aqui com os cenários de ANTES da aplicação
        // (o auto-save do mapa ainda vai a caminho). Reconstruir daqui apagava
        // os valores acabados de aplicar e repunha o separador 0 — por isso
        // ignora-se este lote de props e a seleção continua pendente.
        if (pendingHere && simMapPayloadKey(rebuilt) !== simMapPayloadKey(scenariosRef.current)) return;
        pendingActiveIdxRef.current = null;
        // 08/09 (Francisco): "ao adicionar um novo cenário vai buscar sempre o
        // 1.º e substitui". Era este `setActiveIdx(0)`: o auto-save do cenário
        // acabado de criar voltava como props novas e o separador saltava para
        // o primeiro — a GC continuava a escrever, mas no cenário errado. O
        // separador ativo mantém-se pelo cenário que estava aberto (tipo, ou
        // nome; senão a posição), com o índice pendente de uma FINE à frente.
        const previous = scenariosRef.current[activeIdx];
        const keepIdx = pendingHere
            ? pending.idx
            : simMatchingScenarioIndex(rebuilt, previous, activeIdx);
        // LF-1163: o eco de uma gravação são os mesmos separadores (herdam a
        // identidade e os pedidos em curso); outro mapa conta como aberto agora.
        deedTaxLedger.current.carry(rebuilt, scenariosRef.current);
        setScenarios(rebuilt);
        setActiveIdx(Math.min(Math.max(keepIdx, 0), rebuilt.length - 1));
        // Freshly-loaded backend state IS the saved baseline — not dirty.
        savedKeyRef.current = simMapPayloadKey(rebuilt);
        // Resync the concurrency token — but NEVER backwards. The token is the
        // map's MAX(id), so it only ever grows; a props re-run that arrives
        // after the card has saved carries the version the page was RENDERED
        // with, which is older than what we already know. Re-seeding blindly
        // put the token behind the server and the next save — including the
        // flush on the way out — died with a 409, losing the edit. Measured on
        // lf.outsmartis.dev: prop 977 vs server 983.
        mapVersionRef.current = Math.max(mapVersionRef.current ?? 0, initialMapVersion);
        saveFailuresRef.current = 0;
        conflictRef.current = false;
        conflictVersionRef.current = null;
        setLastSavedAt(initialMapSavedAt ? new Date(initialMapSavedAt) : null);
        setSaveStatus('idle');
        // Dependência por CONTEÚDO (backendScenariosKey), não por referência: a
        // live-sync (LF-1087) faz router.reload({ only: [...] }) a cada ~30s e
        // `initialScenarios` chega como um array novo em cada tick de fundo. Uma
        // dep por referência re-corria este efeito e `setScenarios(rebuilt)`
        // apagava as edições em curso da GC. Só se reconstrói quando os dados do
        // servidor mudam mesmo. initialMapVersion/initialMapSavedAt continuam nas
        // deps para ressincronizar o token de concorrência e o carimbo.
    }, [backendScenariosKey, initialMapVersion, initialMapSavedAt]);

    const activeScenario = scenarios[activeIdx] || scenarios[0];
    const acquisitionDrift = simAcquisitionDrift(scenarios, defaultAcquisition);
    const banks = activeScenario.banks;
    const editableInputs = canEdit && view === "mensal";

    // LF-1109 — the client's pick on the public bank-choice page paints that
    // bank's column green in every view of the map, but only on the tab of the
    // scenario the client chose: the server resolves it by fingerprint and, when
    // the tabs were renumbered after the choice, no tab claims it. Column
    // matching is the shared library's (simChosenBankColumn: exact name first,
    // then the canonical bank, never the ATUAL column). bankChoice is in
    // LIVE_SYNC_PROPS, so "Reabrir escolha" clears the highlight without F5.
    const chosenBankColumn = simChosenBankColumn(activeScenario, activeIdx, bankChoice);
    const isChosenBank = (bankIndex) => bankIndex === chosenBankColumn;
    // LF-1596: coluna preenchida por uma FINE com montante diferente do processo.
    // Compara com o montante do aviso (com o fallback para o pedido), NÃO com o
    // defaultLoanCapital, que semeia o mapa e o PDF e não muda (warn-only).
    const amountWarningFor = (bankIndex) => fineColumnAmountWarning(activeScenario, bankIndex, fineProcessAmount);
    const chosenTooltip = chosenBankColumn !== -1
        ? `Cliente escolheu este banco${bankChoice?.selected_at ? ` em ${bankChoice.selected_at}` : ''}`
        : '';
    // Linhas visíveis dependem da vista (1º mês esconde recorrentes; mensal/anual
    // escondem os custos únicos; período mostra tudo). Os custos únicos editam-se
    // na aba "1º Mês"; as restantes linhas editam-se no "Mensal".
    const visibleExpenseRows = simRowsForView(view);
    const rowEditable = (expense) =>
        canEdit && (expense.kind === "onetime" ? view === "primeiroMes" : view === "mensal");

    // LF-100232 — what this bank bundles into its DPA, under the DPA cell. A plain
    // function returning JSX (not an inline component), so inputs keep focus.
    const dpaCompositionHint = (bank) => {
        const parts = simDpaCompositionFor(dpaCompositions, bank);
        if (parts.length === 0) return null;
        const text = simDpaPartsToText(parts);
        return (
            <span
                className="text-xs text-neutral-600 leading-tight text-center"
                title={`O DPA deste banco é a soma de: ${text}. Composição definida pela L&F nas definições do simulador.`}
            >
                {text}
            </span>
        );
    };

    // Mutate the active scenario immutably (data is tiny — clone is cheap).
    const setActive = (mutator) => {
        setScenarios(prev => prev.map((s, i) => {
            if (i !== activeIdx) return s;
            const clone = JSON.parse(JSON.stringify(s));
            mutator(clone);
            return clone;
        }));
    };

    const handleBankNameChange = (index, value) => {
        const next = value.toUpperCase();
        setActive(s => {
            // LF-100233 — renomear a coluna troca-lhe a identidade: o
            // sourceBankFineId apontava para a FINE de um banco que já não é
            // este, e mantê-lo fazia o FineReportWriter tratar a coluna como
            // ainda "herdada" de uma FINE que não lhe pertence.
            // LF-100380: dar nome à coluna de uma oferta («CGD» → «CGD –
            // AQUISIÇÃO») não muda o banco, e a proveniência fica — é ela que
            // separa as duas ofertas do mesmo banco.
            if (s.banks[index] !== next && !simBankMatches(s.banks[index], next) && s.expenses.sourceBankFineId) {
                s.expenses.sourceBankFineId[index] = "";
            }
            s.banks[index] = next;
        });
    };

    const handleAddBank = () => {
        setActive(s => {
            s.banks.push("");
            for (const key in s.expenses) s.expenses[key].push("");
            for (const key in s.rates) s.rates[key].push("");
        });
    };

    const handleRemoveBank = (index) => {
        if (banks.length <= 1) return;
        setActive(s => {
            s.banks.splice(index, 1);
            for (const key in s.expenses) s.expenses[key].splice(index, 1);
            for (const key in s.rates) s.rates[key].splice(index, 1);
        });
    };

    const handleAddScenario = (type = null) => {
        setScenarios(prev => {
            // Herda as colunas de banco da aba atual (como um cenário criado a
            // partir de uma FINE), para não voltar aos bancos por defeito e
            // desalinhar as colunas entre cenários do mesmo processo.
            const source = prev[activeIdx] || prev[0];
            // LF-303: o cenário Multiopções ("o cliente quer pedir mais dinheiro")
            // nasce IDÊNTICO em ESTRUTURA — mesmas colunas de banco e os valores
            // herdados do processo (valor de aquisição / do empréstimo) — mas com
            // as células de oferta VAZIAS, para manter a uniformidade do documento
            // sem publicar números copiados do cenário de cima que não
            // correspondem ao novo valor pedido. A GC preenche a oferta do novo
            // montante. É blankScenarioLike, o mesmo do #190.
            const next = [...prev, source
                ? blankScenarioLike(source, type)
                : simBlankScenario(prev.length, defaultLoanCapital, isTransfer, defaultAcquisition, type, exclusiveBankColumn)];
            setActiveIdx(next.length - 1);
            return next;
        });
    };

    // LF-1467: apagar um cenário extra devolve as suas FINEs ao cenário de sempre
    // (o servidor limpa-lhes a chave ao gravar o mapa) — a GC é avisada antes.
    const [removeScenarioAsk, setRemoveScenarioAsk] = useState(null);
    const handleRemoveScenario = (index) => {
        if (scenarios.length <= 1) return;
        const key = scenarios[index]?.key;
        const count = key ? (bankFines || []).filter(f => f.scenario_key === key).length : 0;
        if (count > 0) {
            setRemoveScenarioAsk({ index, count, label: scenarioLabels[index] });
            return;
        }
        removeScenarioNow(index);
    };
    const removeScenarioNow = (index) => {
        setScenarios(prev => prev.filter((_, i) => i !== index));
        setActiveIdx(prev => (index <= prev && prev > 0 ? prev - 1 : prev));
    };

    // Um cenário novo do mesmo processo: mesmas colunas de banco (ou só as que
    // keepColumn aceita — ver simScenarioLike) e os valores herdados do
    // processo; tudo o resto vazio.
    const blankScenarioLike = (source, type, keepColumn = null) => simScenarioLike(source, type, keepColumn);

    // Tipos de cenário (LF-343) que ainda não existem no mapa.
    const missingScenarioTypes = SIM_SCENARIO_TYPES.filter(t => !scenarios.some(s => s.type === t.key));

    // ---- FINE auto-analysis (LF-1108: upload ÚNICO, sem coluna de destino) ----
    // Um só ponto de upload (o "Adiciona mais FINES" em baixo, na caixa Bancos
    // Mutuantes) corre a extração; a caixa de revisão ganha um dropdown de
    // bancos com o MAIS PROVÁVEL pré-selecionado (BankNameMatcher sobre o
    // mutuante extraído) e a GC pode corrigir antes de aplicar. Nothing touches
    // the map until the GC applies the suggestion — never a silent overwrite.
    //
    // A FINE describes SEVERAL offers (LF-343): taxa variável 6M/12M, mista,
    // fixa, outros. The review is grouped per scenario and each group lands on
    // the map tab of that type, creating the tab when it does not exist yet.
    // Scenarios the FINE does not describe stay empty.
    const fineInputRef = useRef(null);
    const [fineAnalyzing, setFineAnalyzing] = useState(false);
    // { bankName, options, suggestedBank, fineBankName, rawGroups, threshold,
    //   groups: [{ type, label, fields:[{col,label,bucket,proposed,current,confidence,low,checked}] }] }
    const [fineReview, setFineReview] = useState(null);

    const openFinePicker = () => {
        // Reset so re-selecting the same file re-triggers onChange.
        if (fineInputRef.current) fineInputRef.current.value = "";
        fineInputRef.current?.click();
    };

    // O "Adiciona mais FINES" vive noutro cartão (BanksProcessCard); o picker, a
    // extração e o modal de revisão vivem aqui, ao pé do mapa que preenchem.
    // Regista-se o picker no pai a cada render (mesmo padrão do onRegisterPdf).
    useEffect(() => {
        if (onRegisterFineAnalyzer) {
            onRegisterFineAnalyzer(openFinePicker, {
                retry: () => analyzeFineFile(lastFineFileRef.current),
                dismiss: () => setFineError(null),
            });
        }
    });
    useEffect(() => {
        if (onFineAnalyzingChange) onFineAnalyzingChange(fineAnalyzing);
    }, [fineAnalyzing]);

    // Link to a known BankContact by an EXACT normalized-name match, not the
    // lossy short-code (#187 review MED-4): bankShort() collapses everything
    // outside its 9-entry map, so two different columns could resolve to the
    // same code and submit against the wrong bank. The map columns are free
    // text (no <select> to reuse), so exact bankNorm equality is the safe
    // equivalent — no match simply sends no id (a free-text bank).
    const fineContactIdFor = (bankName) => {
        const contact = bankContacts.find((c) => bankNorm(c.bank_name) === bankNorm(bankName));
        return contact?.id ? String(contact.id) : null;
    };

    // Reconstrói os grupos de campos da revisão para o banco ESCOLHIDO no
    // dropdown — o "atual" de cada campo é o da coluna desse banco, por isso
    // mudar a escolha tem de recalcular tudo (e repõe os checks por defeito).
    // LF-100380: `target` é a escolha do diálogo quando o banco já tem FINE
    // neste cenário (substituir uma / nova oferta) — decide QUAL coluna do banco.
    const buildFineGroups = (rawGroups, bankName, threshold, target = { fines: bankFines }, scenarioOpts = {}) => {
        // H-1 (revisão #190): a coluna de destino resolve-se pelo NOME do
        // banco, nunca pelo índice da aba onde a FINE foi analisada. Cada
        // cenário tem a sua própria lista de colunas (adicionar/remover/
        // renomear mexem só na aba ativa), por isso o índice 1 de uma aba
        // pode ser outro banco na aba seguinte — e a oferta vinculativa
        // acabava por baixo do nome errado, no mapa, no PDF e na página do
        // cliente. -1 = o banco ainda não tem coluna nesse cenário; a coluna
        // é criada ao aplicar.
        // "Valor de Aquisição" and "Valor do empréstimo" are SEEDED on every
        // scenario from the process itself (simBlankScenario / simScenarioFromBackend),
        // so their cells are never empty. Treating a seed as "a value the GC typed"
        // meant the FINE's real figures were dropped for every bank after the first
        // — only the first FINE landed while the scenario still had no columns — and
        // the map ended up comparing one real loan against the process placeholder
        // on all the other banks. A cell still holding the seed is nobody's edit.
        const seededFromProcess = {
            valorAquisicao: defaultAcquisition ? simFmtMoney(simParseNum(defaultAcquisition)) : '',
            valorEmprestimo: defaultLoanCapital ? simFmtMoney(simParseNum(defaultLoanCapital)) : '',
        };
        const isUntouchedSeed = (key, current) =>
            Object.prototype.hasOwnProperty.call(seededFromProcess, key)
            && seededFromProcess[key] !== ''
            && String(current).trim() === String(seededFromProcess[key]).trim();

        const buildFields = (mapped, targetScenario) => {
            const col = targetScenario ? fineTargetColumnIndex(targetScenario, bankName, target) : -1;
            return Object.entries(mapped || {}).map(([key, info]) => {
                const meta = FINE_MAP_FIELDS[key] || { label: key, bucket: 'expenses' };
                const current = (col >= 0 ? targetScenario?.[meta.bucket]?.[key]?.[col] : '') || '';
                const conf = info.confidence;
                // LF-100451 — o valor de aquisição do PEDIDO prevalece sobre o da
                // FINE: se divergem, o campo começa desmarcado e a revisão avisa
                // (sem bloquear — a GC pode marcá-lo se a FINE é que está certa).
                const conflict = key === 'valorAquisicao' ? fineAcquisitionConflict(info.value, defaultAcquisition) : null;
                return {
                    col: key,
                    conflict,
                    label: meta.label,
                    bucket: meta.bucket,
                    proposed: info.value,
                    current,
                    confidence: conf,
                    // LF-100212 — o servidor também confere valores e coerência
                    // (FineValueChecks): os motivos vêm em `review`, em pt-PT.
                    review: Array.isArray(info.review) ? info.review : [],
                    // Notas só informativas (montante vs. pedido): sem «Rever».
                    notes: Array.isArray(info.notes) ? info.notes : [],
                    low: conf == null || conf < threshold || (Array.isArray(info.review) && info.review.length > 0),
                    // Default: keep out fields that would overwrite a value the GC
                    // already typed — those start unchecked so nothing is lost by
                    // accident; empty cells, and cells still holding the process
                    // seed, are pre-checked for convenience.
                    checked: !conflict && (current === '' || current == null || isUntouchedSeed(key, current)),
                };
            });
        };

        // Revisão O-1: o separador de cada bloco é o MESMO que applyFineReview
        // usa (fineGroupTargets). O 2.º bloco «Taxa mista» era comparado com o
        // separador mista existente — «(atual: …)», checks desse separador, sem
        // «novo cenário» — mas aplicado num separador novo, e ficava por aplicar
        // sem aviso. Os blocos sem campos saem ANTES, para os destinos serem
        // calculados sobre a mesma lista nos dois sítios.
        const groups = rawGroups.filter(group => Object.keys(group.mapped || {}).length > 0);
        const targets = fineGroupTargets(scenariosRef.current, groups, fineClampActiveIdx(scenarioOpts.activeIdx ?? activeIdx, scenariosRef.current.length), scenarioOpts);
        return groups.map((group, gi) => {
            const target = targets[gi];
            const existing = target.idx >= 0
                ? (scenariosRef.current[target.idx] || (group.type ? null : scenariosRef.current[0]))
                : null;
            return {
                type: group.type || null,
                label: group.label || (group.type ? simScenarioLabel({ type: group.type }, 0) : (activeScenario.name || 'Cenário atual')),
                isNew: !!group.type && target.kind !== 'existing',
                // LF-1467: o bloco que vai para o cenário NOVO mostra o nome dele.
                extra: !!target.extra,
                fields: buildFields(group.mapped, existing),
            };
        });
    };

    // Banco escolhido no dropdown da revisão mudou: recalcular grupos + contacto.
    const changeFineReviewBank = (bankName) => {
        setFineReview(prev => prev ? {
            ...prev,
            bankName,
            bankContactId: fineContactIdFor(bankName),
            // LF-100380: a escolha substituir/nova oferta era sobre o banco
            // anterior — recomeça.
            ...FINE_CHOICE_RESET,
            groups: buildFineGroups(prev.rawGroups, bankName, prev.threshold, undefined, { scenarioType: prev.scenarioType || null, targetKey: prev.scenarioKey || null, activeIdx: prev.activeIdx }),
        } : prev);
    };

    // ---- LF-100380: o banco já tem FINE neste cenário ----
    // Coincidir banco + cenário deixou de apagar a FINE anterior: a GC escolhe
    // substituir UMA delas ou criar um novo cenário de comparação (uma coluna a
    // mais no mapa, com o nome que ela der). `serverConflicts` vem de um 409 —
    // a lista da página estava desatualizada (outra GC submeteu entretanto).
    const FINE_CHOICE_RESET = { fineChoice: '', replaceFineId: '', offerLabel: '', scenarioName: '', serverConflicts: null };
    const fineReviewConflicts = (review) => {
        if (!review?.extractionId || !review.bankName) return [];
        return review.serverConflicts || fineSlotConflicts(bankFines, {
            bankContactId: review.bankContactId,
            bankName: review.bankName,
            scenarioType: review.scenarioType || null,
            // LF-1467: um cenário extra do mesmo tipo é outro lugar.
            scenarioKey: review.scenarioKey || null,
        });
    };
    // LF-1467: o que a GC escolheu para esta FINE, em termos de cenário do mapa
    // (fineGroupTargets): um cenário NOVO, ou um cenário extra que já existe.
    const fineReviewScenarioOpts = (review) => ({
        // LF-1405: o separador ativo QUANDO a FINE foi analisada — pré-visualização e aplicação usam o mesmo.
        activeIdx: review.activeIdx,
        scenarioType: review.scenarioType || null,
        newScenario: review.fineChoice === 'new_scenario' && fineReviewConflicts(review).length > 0,
        targetKey: review.scenarioKey || null,
        scenarioName: review.scenarioName || '',
    });
    // A coluna de destino que a escolha implica (fineTargetColumnIndex).
    const fineReviewTarget = (review) => {
        const conflicts = fineReviewConflicts(review);
        if (!conflicts.length || !review.fineChoice || review.fineChoice === 'main' || review.fineChoice === 'new_scenario') return { fines: bankFines };
        if (review.fineChoice === 'replace') {
            const replaced = conflicts.find(f => String(f.id) === String(review.replaceFineId));
            return { fineId: review.replaceFineId || null, offerLabel: replaced?.offer_label || null, fines: bankFines };
        }
        // Nova oferta: a coluna com esse nome (normalmente ainda não existe).
        return { offerLabel: fineOfferColumnName(review.bankName, review.offerLabel) || '\u0000', fines: bankFines };
    };
    // O lugar só tem ofertas a mais (a principal foi apagada)? Então esta pode
    // ser a FINE principal do banco — sem apagar nenhuma (revisão r8 F2).
    const fineSlotHasMain = (review) => fineReviewConflicts(review).some(f => !f.offer_label);
    // Falta a escolha que o servidor exige? (o botão fica desativado)
    const fineChoiceMissing = (review) => {
        if (!fineReviewConflicts(review).length) return false;
        if (review.fineChoice === 'replace') return !review.replaceFineId;
        if (review.fineChoice === 'new_offer') return !fineOfferColumnName(review.bankName, review.offerLabel);
        if (review.fineChoice === 'new_scenario') return String(review.scenarioName || '').trim() === '';
        if (review.fineChoice === 'main') return fineSlotHasMain(review);
        return true;
    };
    const changeFineChoice = (patch) => {
        setFineReview(prev => {
            if (!prev) return prev;
            const next = { ...prev, ...patch };
            const conflicts = fineReviewConflicts(next);
            if (next.fineChoice === 'replace' && !next.replaceFineId && conflicts.length === 1) {
                next.replaceFineId = String(conflicts[0].id);
            }
            // Suggest a name only when the GC picks «new scenario», never while
            // typing: an emptied field must stay empty so a new name can be written.
            if (patch.fineChoice === 'new_offer' && !next.offerLabel) {
                next.offerLabel = fineDefaultOfferLabel(next.bankName, next.purpose, conflicts);
            }
            // O mesmo para o nome do novo CENÁRIO («<tipo de taxa> <n>»).
            if (patch.fineChoice === 'new_scenario' && !String(next.scenarioName || '').trim()) {
                next.scenarioName = fineDefaultScenarioName(scenariosRef.current, next.scenarioType || null);
            }
            // Escrever o nome não mexe nos checks — salvo quando o nome passa a
            // ser (ou deixa de ser) o de uma coluna que já existe: aí o «atual:
            // …» e os checks têm de ser os dessa coluna (revisão r10 F4). Mudar
            // a escolha muda a coluna comparada, por isso recalcula os blocos.
            const labelCol = fineOfferColumnName(next.bankName, next.offerLabel);
            const hitsColumn = !!labelCol && (scenariosRef.current || []).some(sc => (sc?.banks || []).some(b => simBankNormalize(b) === simBankNormalize(labelCol)));
            const hitChanged = next.fineChoice === 'new_offer' && hitsColumn !== !!prev.offerHitsColumn;
            next.offerHitsColumn = hitsColumn;
            if (patch.fineChoice === undefined && patch.replaceFineId === undefined && !hitChanged) return next;
            return { ...next, groups: buildFineGroups(next.rawGroups, next.bankName, next.threshold, fineReviewTarget(next), fineReviewScenarioOpts(next)) };
        });
    };

    // LF-100211 (U1): uma análise falhada deixava só um toast de ~4 s (o PDF é
    // apagado no servidor). O erro fica também ao pé do «Adiciona mais FINES»,
    // com «Tentar de novo» sobre o MESMO ficheiro, até a GC o fechar ou
    // carregar outra FINE.
    const [fineError, setFineError] = useState(null);
    const lastFineFileRef = useRef(null);
    useEffect(() => {
        if (onFineErrorChange) onFineErrorChange(fineError);
    }, [fineError]);

    const handleFineFileSelected = (e) => analyzeFineFile(e.target.files?.[0]);

    const analyzeFineFile = async (file) => {
        if (!file || !proposalId || fineAnalyzing) return;
        lastFineFileRef.current = file;
        const analysedIdx = activeIdx;
        setFineError(null);

        setFineAnalyzing(true);
        try {
            const fd = new FormData();
            fd.append('fine', file);
            fd.append('scenario_index', String(activeIdx));
            // As colunas do mapa seguem no pedido: a resposta traz a MAIS
            // PROVÁVEL (mutuante da FINE × BankNameMatcher) para pré-selecionar.
            // Revisão O-2: as colunas de TODOS os separadores, não só as do
            // separador aberto (fineBankOptions; o pedido aceita até 50).
            const mapBanks = fineBankOptions(scenariosRef.current, activeIdx, bankFines);
            for (const b of mapBanks.slice(0, 50)) {
                fd.append('bank_options[]', b);
            }

            // ANALYSE ONLY — this does NOT submit the FINE (no BankFine is created,
            // #187 review HIGH-1). Submission happens on confirm, in applyFineReview.
            const { data } = await axios.post(
                route('process.analyze-fine', { id: proposalId }),
                fd,
                { headers: { 'Content-Type': 'multipart/form-data' } }
            );

            const threshold = data?.low_confidence_threshold ?? 0.7;
            // Cenários da FINE; sem eles (extração antiga) trata-se o "mapped"
            // plano como um único cenário sem tipo, aplicado à aba ativa.
            const rawGroups = (data?.scenarios?.length ? data.scenarios : [{ type: null, mapped: data?.mapped || {} }]);

            const fineBankName = data?.fine_bank_name || '';
            const suggestedBank = data?.suggested_bank || '';

            // Opções do dropdown: as colunas do mapa (sem a coluna do
            // empréstimo ATUAL — nem a pseudo-coluna nem uma renomeada tipo
            // "BCP ATUAL": é o empréstimo atual do cliente numa Transferência,
            // não um banco) e, quando a FINE é de um banco AINDA SEM coluna, a
            // opção de criar essa coluna (o código curto do mutuante).
            // applyFineReview já cria a coluna quando ela não existe no
            // separador de destino.
            const columnOptions = mapBanks
                .filter(b => b && !simBankIsCurrentLoan(b))
                .map(b => ({ value: b, label: b, isNew: false }));
            let newColumnOption = null;
            if (fineBankName && !suggestedBank) {
                const code = simBankCanonical(fineBankName);
                if (code && !columnOptions.some(o => simBankMatches(o.value, code))) {
                    newColumnOption = { value: code, label: `${code} (nova coluna)`, isNew: true };
                }
            }
            const options = newColumnOption ? [...columnOptions, newColumnOption] : columnOptions;
            // Pré-seleção: SÓ o banco sugerido pelo matcher. Sem sugestão fica
            // por escolher (aviso âmbar, baixa confiança — a decisão é da GC):
            // um mutuante ilegível/ruído de OCR pré-selecionava a sua própria
            // "(nova coluna)" com um nome de lixo (revisão 28/08). A opção de
            // nova coluna continua no dropdown, mas nunca pré-selecionada.
            const initialBank = suggestedBank || '';

            // Always open the confirm dialog (even with zero prefillable fields):
            // that dialog is the ONLY place the FINE gets submitted, so the GC must
            // reach it to publish. Carry what submitAnalysedFine needs.
            setFineReview({
                bankName: initialBank,
                options,
                suggestedBank,
                fineBankName,
                rawGroups,
                threshold,
                groups: buildFineGroups(rawGroups, initialBank, threshold, undefined, { activeIdx: analysedIdx }),
                activeIdx: analysedIdx,
                extractionId: data?.extraction_id ?? null,
                bankContactId: initialBank ? fineContactIdFor(initialBank) : null,
                // LF-100181 — cada FINE é de UM cenário. O que a extração
                // identificou vem pré-selecionado; a GC confirma ou corrige.
                scenarioType: data?.detected_scenario_type || '',
                scenarioDetected: data?.detected_scenario_type || '',
                // LF-1467 — o cenário EXTRA onde a FINE entra ('' = o de sempre).
                scenarioKey: '',
                // LF-100380 — a finalidade que a FINE indica, para sugerir o
                // nome do novo cenário de comparação; e a escolha, por fazer.
                purpose: data?.fine_purpose || '',
                // LF-100447 — a FINE lida por OCR/imagens pede confirmação com o documento.
                source: data?.source || 'text',
                // LF-1524 — páginas lidas / total: avisa quando ficaram páginas por ler.
                coverage: data?.coverage || null,
                ...FINE_CHOICE_RESET,
            });
        } catch (err) {
            // Nothing was submitted (no BankFine on failure), so there is no list to
            // refresh — just surface the extraction error.
            const message = err?.response?.data?.message || 'Tente novamente.';
            setFineError({ message, fileName: file.name || '' });
            handleToast({
                message: 'Não foi possível analisar a FINE',
                description: message,
                type: 'error',
            });
        } finally {
            setFineAnalyzing(false);
        }
    };

    const toggleFineField = (groupIdx, idx) => {
        setFineReview(prev => prev ? {
            ...prev,
            groups: prev.groups.map((g, gi) => gi !== groupIdx ? g : {
                ...g,
                fields: g.fields.map((f, i) => i === idx ? { ...f, checked: !f.checked } : f),
            }),
        } : prev);
    };

    const [fineSubmitting, setFineSubmitting] = useState(false);
    // LF-100130: fechar o diálogo sem confirmar (Cancelar, ×, fora da caixa)
    // apaga o PDF que a análise já gravou. Falha silenciosa: a limpeza diária
    // do servidor apanha o que este pedido não apagar.
    const closeFineReview = () => {
        if (fineSubmitting) return;
        const extractionId = fineReview?.extractionId;
        setFineReview(null);
        if (extractionId && proposalId) {
            axios.post(route('process.fines.cancel-analysed', { id: proposalId, extractionId })).catch(() => {});
        }
    };
    const applyFineReview = async () => {
        if (!fineReview || fineSubmitting) return;
        const { bankName, groups, extractionId, bankContactId, scenarioType } = fineReview;
        // Sem banco escolhido não há coluna de destino — o botão está
        // desativado, isto é só a rede de segurança.
        if (!bankName) return;
        if (fineChoiceMissing(fineReview)) return;

        // 1) SUBMIT the FINE first — the explicit, confirmed publish (#187 review
        //    HIGH-1). LF-100380: submeter ANTES de tocar no mapa, porque o
        //    servidor pode recusar (409: o banco já tem FINE neste cenário e a
        //    escolha substituir/nova oferta ainda não foi feita) e a coluna de
        //    destino depende da resposta — a nova oferta vive na coluna com o
        //    nome que o servidor gravou. Um envio recusado não mexe no mapa e
        //    o diálogo fica aberto. Sem extração não há nada a submeter.
        const target = fineReviewTarget(fineReview);
        const choiceNow = fineReviewConflicts(fineReview).length ? fineReview.fineChoice : '';
        let data = null;
        if (extractionId) {
            setFineSubmitting(true);
            try {
                const choice = fineReviewConflicts(fineReview).length ? fineReview.fineChoice : '';
                const res = await axios.post(route('process.fines.submit-analysed', { id: proposalId }), {
                    extraction_id: extractionId,
                    bank_contact_id: bankContactId,
                    bank_name: bankName,
                    // "" no seletor = cenário não identificado (NULL no servidor).
                    scenario_type: scenarioType || null,
                    fine_action: choice || null,
                    replace_fine_id: choice === 'replace' ? fineReview.replaceFineId : null,
                    offer_label: choice === 'new_offer' ? fineReview.offerLabel : null,
                    // LF-1467: «Novo cenário» (nome do separador) e o cenário
                    // extra onde a FINE entra, quando não é o de sempre.
                    scenario_name: choice === 'new_scenario' ? fineReview.scenarioName.trim() : null,
                    scenario_key: fineReview.scenarioKey || null,
                });
                data = res.data;
            } catch (err) {
                const res = err?.response;
                if (res?.status === 409 && res.data?.code === 'fine_conflict') {
                    // A lista da página estava desatualizada: mostra a escolha.
                    setFineReview(prev => prev ? { ...prev, ...FINE_CHOICE_RESET, serverConflicts: res.data.existing || [] } : prev);
                    router.reload({ only: ['bankFines'] });
                    handleToast({
                        message: 'Este banco já tem uma FINE neste cenário',
                        description: 'Escolha se a substitui ou se cria um novo cenário de comparação.',
                        type: 'info',
                    });
                } else {
                    // A FINE a substituir já não existe (outra GC apagou-a): o
                    // servidor devolve o lugar tal como está, e a escolha recomeça.
                    if (Array.isArray(res?.data?.existing)) {
                        setFineReview(prev => prev ? { ...prev, ...FINE_CHOICE_RESET, serverConflicts: res.data.existing } : prev);
                        router.reload({ only: ['bankFines'] });
                    }
                    handleToast({
                        message: 'Não foi possível submeter a FINE',
                        description: res?.data?.message || 'Tente novamente.',
                        type: 'error',
                    });
                }
                setFineSubmitting(false);
                return;
            }
        }
        // Revisão F5: aconteça o que acontecer ao aplicar, o botão volta a
        // ficar ativo (um reenvio é idempotente: o mesmo ficheiro devolve a
        // FINE já criada).
        try {
            const newFineId = data?.bank_fine?.id;
            // Onde escreve: a coluna da FINE substituída, a da nova oferta (com o
            // nome gravado pelo servidor), ou a coluna principal do banco.
            const offerLabel = data?.bank_fine?.offer_label || target.offerLabel || null;
            const columnTarget = { ...target, offerLabel: offerLabel === '\u0000' ? null : offerLabel };
            const columnName = columnTarget.offerLabel || bankName;

            // Quantos separadores novos isto criou. Contado no ciclo abaixo, onde a
            // criação acontece de facto: contá-lo à cabeça passou a dar um número a
            // mais desde que um separador vazio é reaproveitado em vez de duplicado.
            let created = 0;

            // 2) Copy the checked values into the map (client-side; the map's own
            //    auto-save persists them — there is no "Guardar" button since #186).
            //    O separador ativo NÃO muda (LF-100211, U2), salvo quando fica vazio
            //    e a FINE caiu noutro: o PDF e a página pública do cliente usam o
            //    cenário ativo, e deixar uma aba vazia selecionada arriscava enviar
            //    um mapa em branco ao cliente (validação #190, achado 3).
            //    A aplicação é calculada FORA do updater do setScenarios: o updater
            //    só corre na fase de render, por isso ler dele o índice aplicado era
            //    uma corrida — o setActiveIdx a seguir podia ainda ver `null` e não
            //    selecionar separador nenhum. `scenariosRef` traz sempre o estado
            //    mais recente, e o resultado é aplicado de uma vez.
            // Revisão L-17: uma coluna que a FINE cria nasce com os valores do
            // processo (aquisição / empréstimo), como qualquer outra coluna — num
            // separador novo só a ATUAL os herdava e o banco da FINE ficava sem eles.
            const fineColumnSeeds = {
                valorAquisicao: defaultAcquisition ? simFmtMoney(simParseNum(defaultAcquisition)) : '',
                valorEmprestimo: defaultLoanCapital ? simFmtMoney(simParseNum(defaultLoanCapital)) : '',
            };
            let appliedIdx = null;
            const appliedIdxs = [];
            let next = [...scenariosRef.current];
            // Uma FINE pode descrever DOIS cenários do mesmo tipo (duas ofertas
            // diferentes caem ambas em "outros"), por isso cada grupo tem de ir
            // para um separador distinto — senão o segundo escrevia por cima do
            // primeiro e a segunda oferta do banco desaparecia.
            // Revisão O-1: os destinos são os da pré-visualização (fineGroupTargets
            // sobre a mesma lista de blocos); um bloco desmarcado não cria nada.
            const newScenarioKey = choiceNow === 'new_scenario' ? (data?.bank_fine?.scenario_key || null) : null;
            // O nome final é o que o servidor gravou (sem repetidos); a versão do mapa
            // acompanha o separador que ele criou, ou o autosave seguinte daria 409 —
            // mas SÓ se o nosso token era a versão de antes desse separador. Se outra
            // GC gravou entretanto, o token fica: o próximo autosave tem de dar 409
            // em vez de apagar as colunas dela (revisão A r2 HIGH-1).
            const newScenarioName = newScenarioKey ? String(data?.scenario?.name || fineReview.scenarioName || '').trim() : '';
            if (newScenarioKey) {
                mapVersionRef.current = simTokenAfterServerTab(mapVersionRef.current, data?.scenario);
            }
            const targetIdx = fineClampActiveIdx(fineReview.activeIdx ?? activeIdx, next.length);
            const targets = fineGroupTargets(next, groups || [], targetIdx, {
                scenarioType: scenarioType || null,
                newScenario: !!newScenarioKey,
                targetKey: fineReview.scenarioKey || null,
            });
            // LF-1127: quando um separador de destino JÁ tinha valores antes desta
            // aplicação, avisa-se depois — só informativo, nada é bloqueado.
            let targetHadValues = false;
            // LF-1099: cada coluna preenchida pela FINE dispara a simulação
            // automática do NOSSO seguro de vida (Real Vida) para essa coluna.
            const autoQuoteTargets = [];
            for (const [gi, group] of (groups || []).entries()) {
                if (!group.fields.some(f => f.checked)) continue;

                const target = targets[gi];
                let idx = target.idx;
                if (target.kind === 'adopt') {
                    // The FINE's scenario type has no tab yet and an untyped tab is
                    // still empty: adopt it instead of appending beside it. Every
                    // process starts with exactly such a tab ("Cenário 1"), and
                    // appending left it behind for good — a permanently empty FIRST
                    // tab that read as "it deleted everything". Clearing the name
                    // lets simScenarioLabel name it after the type.
                    next[idx] = { ...next[idx], type: group.type, name: '' };
                } else if (target.kind === 'new') {
                    // Cenário novo: só a coluna ATUAL (LF-100211 B1) — e numa
                    // Transferência a ATUAL existe sempre (fineNewScenario).
                    // LF-1467: o bloco do «Novo cenário» nasce com a chave e o nome dados.
                    const scenarioExtra = target.extra && newScenarioKey ? { key: newScenarioKey, name: newScenarioName } : {};
                    next = [...next, fineNewScenario(next[targetIdx] || next[0], group.type, { isTransfer, seeds: fineColumnSeeds, scenarios: next, ...scenarioExtra })];
                    idx = next.length - 1;
                    created += 1;
                }

                // LF-1127: o aviso mede o destino ANTES desta aplicação.
                // LF-100211 (U2): a COLUNA deste banco, não o separador — uma FINE
                // numa coluna nova de um separador com outros bancos dizia que
                // tinha substituído valores que nunca existiram.
                const colBefore = fineTargetColumnIndex(next[idx], bankName, columnTarget);
                if (colBefore >= 0 && simColumnIsFilled(next[idx], colBefore)) targetHadValues = true;

                const clone = JSON.parse(JSON.stringify(next[idx]));
                // H-1: a coluna é a do BANCO desta FINE dentro DESTE cenário. Se
                // este separador ainda não tem esse banco, cria-se a coluna em vez
                // de escrever às cegas por cima da coluna de outro banco. Uma FINE
                // escreve SEMPRE numa única coluna por separador — a escolhida no
                // dropdown de revisão (invariante verificado na LF-1127).
                // LF-100380: a coluna da oferta escolhida no diálogo; uma nova
                // oferta nasce aqui, com o nome dela como cabeçalho.
                let col = fineTargetColumnIndex(clone, bankName, columnTarget);
                if (col < 0) col = simAppendBankColumn(clone, columnName, fineColumnSeeds);
                // LF-100233 — a coluna fica a saber que FINE a preencheu.
                if (newFineId) {
                    if (!clone.expenses.sourceBankFineId) clone.expenses.sourceBankFineId = clone.banks.map(() => "");
                    clone.expenses.sourceBankFineId[col] = String(newFineId);
                }
                for (const f of group.fields) {
                    if (!f.checked) continue;
                    // Também os impostos de escritura: a FINE do BPI preenche a
                    // célula do BPI e só essa (08/09 — o Selo sobre o crédito muda
                    // com o montante que cada banco aprova). Para os levar às outras
                    // colunas há a ação "copiar para as outras colunas" na célula.
                    // LF-1163: the bank's deed-tax figure stops being «calculated».
                    simFineApplyCell(clone, f.bucket, f.col, col, f.proposed);
                }
                // Auto-simulação do seguro (LF-1099): com os dados ACABADOS de
                // aplicar nesta coluna. Nunca por cima de um valor que a GC
                // escreveu à mão (fonte vazia + célula preenchida) — recalcular é
                // sempre possível pela ação discreta na célula.
                const manualSeguro = String(clone.expenses.seguroVida?.[col] || '').trim() !== ''
                    && !(clone.expenses.seguroVidaFonte?.[col]);
                if (!manualSeguro) {
                    autoQuoteTargets.push({
                        idx,
                        // LF-100380: pelo CABEÇALHO desta coluna — com duas ofertas
                        // da CGD, o nome do banco apanhava a primeira.
                        columnName: clone.banks[col],
                        loan: clone.expenses.valorEmprestimo?.[col] || '',
                        duracao: clone.expenses.duracao?.[col] || '',
                        spread: clone.rates.spread?.[col] || '',
                        euribor: clone.rates.euribor?.[col] || '',
                    });
                }
                next[idx] = clone;
                if (appliedIdx === null) appliedIdx = idx;
                if (!appliedIdxs.includes(idx)) appliedIdxs.push(idx);
            }
            // LF-1467: «Novo cenário» cria SEMPRE o separador, mesmo que a FINE não
            // tenha bloco do tipo escolhido, ou todos os campos estejam
            // desmarcados — a FINE já ficou gravada nele e sem separador ficava
            // invisível. A coluna do banco nasce vazia, com a FINE carimbada.
            if (newScenarioKey && !next.some(sc => sc?.key === newScenarioKey)) {
                const tab = fineNewScenario(next[activeIdx] || next[0], scenarioType || null, { isTransfer, seeds: fineColumnSeeds, scenarios: next, key: newScenarioKey, name: newScenarioName });
                const col = simAppendBankColumn(tab, columnName, fineColumnSeeds);
                if (newFineId) {
                    if (!tab.expenses.sourceBankFineId) tab.expenses.sourceBankFineId = tab.banks.map(() => "");
                    tab.expenses.sourceBankFineId[col] = String(newFineId);
                }
                next = [...next, tab];
                created += 1;
            }
            setScenarios(next);
            // LF-100211 (U2): a GC fica no separador em que estava — o «Gerar
            // rascunho» e o PDF usam o separador ativo, e mudá-lo sem aviso fazia-os
            // seguir para outro cenário. Exceção, dita no toast: o separador aberto
            // ficou VAZIO e a FINE caiu noutro (validação #190, achado 3).
            let keepIdx = activeIdx;
            if (appliedIdx !== null && !appliedIdxs.includes(activeIdx) && !simScenarioIsFilled(next[activeIdx])) {
                keepIdx = appliedIdx;
            }
            const switchedTab = keepIdx !== activeIdx;
            if (appliedIdx !== null) {
                if (switchedTab) setActiveIdx(keepIdx);
                // Segura a seleção contra o reload parcial que a submissão dispara
                // já a seguir (ver pendingActiveIdxRef).
                pendingActiveIdxRef.current = { proposalId, idx: keepIdx };
            }
            const tabLabels = simScenarioLabels(next);
            const appliedNote = appliedIdxs.length
                ? ` Valores aplicados em: ${appliedIdxs.map(i => `«${tabLabels[i]}»`).join(', ')}.`
                    + (switchedTab ? ` Mudámos para «${tabLabels[keepIdx]}» porque o separador aberto está vazio.` : '')
                : '';
            if (targetHadValues) {
                // LF-1127 — informativo apenas: nada foi apagado sem confirmação
                // (os campos que sobrescrevem valores começam desmarcados), mas a
                // GC deve saber que a coluna deste banco não estava vazia.
                handleToast({
                    message: 'A coluna deste banco já tinha valores',
                    description: 'Os campos assinalados na revisão substituíram os valores da coluna deste banco; os restantes ficaram como estavam.',
                    type: 'info',
                });
            }
            // LF-1596: a FINE é a oferta real do banco e pode diferir do pedido;
            // quando o montante aplicado difere do do processo, avisa-se (nada é
            // bloqueado nem alterado). A coluna fica com o mesmo aviso no mapa.
            const amountField = (groups || []).flatMap(g => g.fields).find(f => f.col === 'valorEmprestimo' && f.checked);
            const amountMismatch = amountField ? fineLoanAmountMismatch(amountField.proposed, fineProcessAmount) : null;
            if (amountMismatch) {
                handleToast({
                    message: 'Montante da FINE diferente do do processo',
                    description: amountMismatch.message,
                    type: 'warning',
                });
            }
            // Dispara as cotações do seguro em fundo — o resultado cai nas células
            // quando chegar; falhas mostram toast e a célula fica manual com
            // "recalcular" (LF-1099).
            runAutoLifeQuotes(autoQuoteTargets);

            if (!extractionId) {
                setFineReview(null);
                handleToast({
                    message: 'Valores aplicados ao mapa',
                    description: (created > 0
                        ? `${created} cenário(s) criado(s) a partir da FINE. Reveja os valores antes de seguirem para o cliente. As alterações são guardadas automaticamente.`
                        : 'Reveja os valores aplicados antes de seguirem para o cliente. As alterações são guardadas automaticamente.') + appliedNote,
                    type: 'success',
                });
                return;
            }

            // Now (and only now) is there a BankFine — refresh "FINEs submetidas".
            router.reload({ only: ['bankFines'] });
            // Reenvio que substitui uma FINE: o servidor apagou-a e devolve os ids
            // substituídos. Toda a coluna que lhes apontava passa para a nova, com
            // ou sem campos marcados — senão reenviar sem marcar nada deixava a
            // coluna «sem FINE válida». (As colunas preenchidas agora já foram
            // carimbadas com a nova FINE acima.)
            const replacedIds = data?.replaced_fine_ids || [];
            if (newFineId && replacedIds.length) {
                setScenarios(prev => simRemapSourceFineIds(prev, replacedIds, newFineId));
            }
            setFineReview(null);
            handleToast({
                message: 'FINE submetida',
                description: (created > 0
                    ? `Adicionada a “FINEs submetidas”. ${created} cenário(s) criado(s) a partir da FINE; reveja os valores antes de seguirem para o cliente.`
                    : 'Adicionada a “FINEs submetidas”. Os valores assinalados foram copiados para o mapa e são guardados automaticamente.')
                    + (data?.bank_fine?.offer_label && !replacedIds.length ? ` Nova coluna neste cenário: «${data.bank_fine.offer_label}».` : '')
                    + (newScenarioKey ? ` Novo cenário: «${newScenarioName}».` : '')
                    + appliedNote,
                type: 'success',
            });
        } finally {
            setFineSubmitting(false);
        }
    };

    // ---- LF-1163: impostos de escritura (IMT + Imposto do Selo) calculados ----
    // A conta é a do simulador de crédito (mesma tabela de IMT, mesmas taxas de
    // Selo, no servidor): este editor só pede e escreve. Pré-preenche as colunas
    // com oferta cuja célula está vazia ou já era nossa, e acompanha a aquisição,
    // o empréstimo e a duração quando mudam; nunca escreve sobre um valor da GC.
    // Só reage a MUDANÇAS feitas nesta sessão (uma FINE aplicada, uma célula
    // editada): abrir um processo não reescreve sozinho um mapa já gravado —
    // que pode já estar na página do cliente. Para esse há «calcular» na célula.
    const [deedTaxInfo, setDeedTaxInfo] = useState({}); // "banco|col" → resposta (pressupostos)
    const [deedTaxBusy, setDeedTaxBusy] = useState(null);
    const requestDeedTaxes = async (target) => {
        const { data } = await axios.post(route('process.deed-taxes', { id: proposalId }), {
            valor_aquisicao: target.valorAquisicao,
            loan_amount: target.valorEmprestimo,
            duracao: target.duracao,
        });
        return data;
    };
    const deedTaxTitle = (info) => [
        'Calculado com a tabela de IMT e as taxas de Imposto do Selo do simulador de crédito.',
        ...(info?.assumptions || []),
        info?.estimated ? 'Tabela ainda por confirmar pela L&F: é uma estimativa.' : null,
        'Pode escrever outro valor por cima.',
    ].filter(Boolean).join(' ');
    // Crédito Pessoal / ao Consumo: sem escritura, nada a calcular (nem sozinho, nem na célula).
    const deedTaxApplies = simFinancingTypeHasDeed(financingType);
    const deedTaxAutoKey = canEdit && proposalId && deedTaxApplies
        ? JSON.stringify(simDeedTaxAutoTargets(activeScenario).map(t => [t.col, t.key]))
        : '[]';
    useEffect(() => {
        if (!canEdit || !proposalId || !activeScenario || !deedTaxApplies) return undefined;
        // Por identidade do separador: apagar um separador já não faz o
        // seguinte herdar os pedidos (e as lacunas) da posição dele.
        const pending = deedTaxLedger.current.pending(activeScenario);
        if (pending.length === 0) return undefined;
        const tabUid = activeScenario[SIM_TAB_UID];
        const timer = setTimeout(async () => {
            for (const t of pending) {
                deedTaxLedger.current.mark(tabUid, t);
                try {
                    const data = await requestDeedTaxes(t);
                    setDeedTaxInfo(prev => ({ ...prev, [`${t.bank}|${t.col}`]: data }));
                    setScenarios(prev => prev.map(sc => {
                        if (sc?.[SIM_TAB_UID] !== tabUid || sc.banks?.[t.col] !== t.bank) return sc;
                        const clone = JSON.parse(JSON.stringify(sc));
                        // Reavaliado à chegada: a GC pode ter escrito entretanto.
                        return simDeedTaxApply(clone, t.col, simFmtMoney(data.total)) ? clone : sc;
                    }));
                } catch {
                    // Sem empréstimo/duração legíveis: a célula fica como está, para a GC.
                }
            }
        }, 600);
        return () => clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [deedTaxAutoKey, activeIdx]);
    // Ação explícita na célula: calcula e escreve, mesmo por cima de um valor à mão.
    const calculateDeedTaxes = async (bankIndex) => {
        if (!proposalId) return;
        const ex = activeScenario.expenses;
        setDeedTaxBusy(bankIndex);
        try {
            const data = await requestDeedTaxes({
                valorAquisicao: ex.valorAquisicao?.[bankIndex] || '',
                valorEmprestimo: ex.valorEmprestimo?.[bankIndex] || '',
                duracao: ex.duracao?.[bankIndex] || '',
            });
            setDeedTaxInfo(prev => ({ ...prev, [`${banks[bankIndex]}|${bankIndex}`]: data }));
            setActive(sc => {
                if (!sc.expenses[SIM_TAX_SOURCE_KEY]) sc.expenses[SIM_TAX_SOURCE_KEY] = sc.banks.map(() => '');
                sc.expenses[SIM_TAX_SOURCE_KEY][bankIndex] = SIM_TAX_SOURCE_CALCULATED;
                simDeedTaxApply(sc, bankIndex, simFmtMoney(data.total));
            });
        } catch (err) {
            handleToast({
                message: 'Não foi possível calcular os impostos',
                description: err?.response?.data?.message || 'Preencha o valor à mão.',
                type: 'error',
            });
        } finally {
            setDeedTaxBusy(null);
        }
    };

    // ---- Seguro de vida: sempre o NOSSO (Excel linha 340) ----
    // O valor da FINE do banco nunca é usado. Desde a LF-1099 a simulação corre
    // AUTOMATICAMENTE quando uma FINE preenche uma coluna (runAutoLifeQuotes);
    // a ação discreta "recalcular" na célula é o caminho de recuperação quando
    // a cotação falha ou a GC edita a célula à mão.
    const [lifeQuoteBank, setLifeQuoteBank] = useState(null);

    // Cotações automáticas depois de aplicar uma FINE (LF-1099): uma por
    // separador preenchido, sequenciais (o SOAP da Real Vida não gosta de
    // rajadas). O resultado escreve-se pela IDENTIDADE do banco dentro do
    // separador de destino — nunca por índice guardado, que podia já ter
    // mudado quando a resposta chega.
    const runAutoLifeQuotes = async (targets) => {
        if (!proposalId || !targets?.length) return;
        let quoted = 0;
        let firstError = null;
        for (const t of targets) {
            try {
                const { data } = await axios.post(route('process.simulate-life-insurance', { id: proposalId }), {
                    loan_amount: t.loan,
                    duracao: t.duracao,
                    spread: t.spread,
                    euribor: t.euribor,
                });
                setScenarios(prev => prev.map((s, i) => {
                    if (i !== t.idx) return s;
                    const clone = JSON.parse(JSON.stringify(s));
                    // Pelo cabeçalho exato da coluna preenchida (LF-100380).
                    const col = (clone.banks || []).indexOf(t.columnName);
                    if (col < 0) return s; // a coluna já não existe — não escrever às cegas
                    // Reavaliado à CHEGADA da resposta, não só ao disparo: se a GC
                    // escreveu um valor à mão durante a ida-e-volta ao segurador
                    // (célula preenchida sem proveniência do simulador), a cotação
                    // não escreve por cima — o invariante é "nunca sobre um valor
                    // posto à mão", em qualquer momento.
                    if (String(clone.expenses.seguroVida?.[col] || '').trim() !== ''
                        && !(clone.expenses.seguroVidaFonte?.[col])) {
                        return s;
                    }
                    clone.expenses.seguroVida[col] = data.value;
                    if (!clone.expenses.seguroVidaFonte) clone.expenses.seguroVidaFonte = clone.banks.map(() => "");
                    clone.expenses.seguroVidaFonte[col] = data.source;
                    return clone;
                }));
                quoted += 1;
            } catch (err) {
                if (!firstError) {
                    firstError = err?.response?.data?.message || 'Preencha à mão o valor do nosso seguro.';
                }
            }
        }
        if (quoted > 0) {
            handleToast({
                message: 'Seguro de vida simulado',
                description: 'Calculado automaticamente pelo nosso simulador (Real Vida) para a coluna preenchida pela FINE.',
                type: 'success',
            });
        }
        if (firstError) {
            handleToast({
                message: 'Não foi possível simular o seguro de vida',
                description: `${firstError} A célula fica para preencher à mão — ou use “recalcular” na linha Seguro de Vida.`,
                type: 'error',
            });
        }
    };

    const quoteLifeInsurance = async (bankIndex) => {
        if (!proposalId) return;
        setLifeQuoteBank(bankIndex);
        try {
            const { data } = await axios.post(route('process.simulate-life-insurance', { id: proposalId }), {
                loan_amount: activeScenario.expenses.valorEmprestimo[bankIndex] || '',
                // A linha "Duração" do mapa está em ANOS (é o que a extração da
                // FINE lá escreve e o que o cabeçalho anuncia). O servidor
                // converte se receber um prazo em meses.
                duracao: activeScenario.expenses.duracao[bankIndex] || '',
                spread: activeScenario.rates.spread[bankIndex] || '',
                euribor: activeScenario.rates.euribor[bankIndex] || '',
            });
            setActive(s => {
                s.expenses.seguroVida[bankIndex] = data.value;
                if (!s.expenses.seguroVidaFonte) s.expenses.seguroVidaFonte = s.banks.map(() => "");
                s.expenses.seguroVidaFonte[bankIndex] = data.source;
            });
            handleToast({
                message: 'Seguro de vida simulado',
                description: 'Valor calculado pelo nosso simulador (Real Vida).',
                type: 'success',
            });
        } catch (err) {
            handleToast({
                message: 'Não foi possível simular o seguro de vida',
                description: err?.response?.data?.message || 'Preencha à mão o valor do nosso seguro.',
                type: 'error',
            });
        } finally {
            setLifeQuoteBank(null);
        }
    };

    // ---- Auto-save (debounced) ----
    // The Mapa de Simulações persists itself ~1s after the last edit — no more
    // relying on the GC clicking a button before navigating away. We use axios
    // (JSON) rather than an Inertia visit on purpose: a background save must NOT
    // reload props / reset the active scenario while the GC is still typing.
    // `finalFlush` marks the save fired while the card is unmounting. There is
    // no UI left to show a conflict on, so a 409 there would be silent by
    // construction — it takes the version the server hands back and writes once.
    const doSave = async ({ finalFlush = false } = {}) => {
        if (!proposalId || !canEdit) return;
        if (conflictRef.current) return; // paused on a conflict until the GC chooses
        let retryFinalFlush = false;
        const scen = scenariosRef.current;
        const key = simMapPayloadKey(scen);
        if (key === savedKeyRef.current) {
            // Nothing changed since the last save — no-op (this is the save-loop guard).
            setSaveStatus(prev => (prev === 'saving' ? 'saved' : prev));
            return;
        }
        if (savingRef.current) return; // serialize: only one request in flight at a time
        savingRef.current = true;
        setSaveStatus('saving');
        let ok = false; // did THIS request persist successfully?
        try {
            const { data } = await axios.patch(
                route('process.update-simulation-map', { id: proposalId }),
                { scenarios: buildSimMapPayload(scen), base_version: mapVersionRef.current }
            );
            savedKeyRef.current = key; // this exact snapshot is now persisted
            // LF-1467: as colunas que o servidor copiou para o separador base (FINEs
            // de um cenário apagado) entram no estado AQUI, antes de se adotar a
            // versão que já as inclui — no mesmo tique, sem nenhum autosave pelo
            // meio. O snapshot gravado + essas colunas é o que o servidor tem.
            const returnedColumns = Array.isArray(data?.returned_columns) ? data.returned_columns : [];
            if (returnedColumns.length > 0) {
                const merged = simMergeReturnedColumns(scenariosRef.current, returnedColumns);
                scenariosRef.current = merged;
                setScenarios(prev => simMergeReturnedColumns(prev, returnedColumns));
                savedKeyRef.current = simMapPayloadKey(simMergeReturnedColumns(scen, returnedColumns));
            }
            if (data && typeof data.version !== 'undefined') {
                mapVersionRef.current = data.version; // keep the concurrency token in sync
            }
            // LF-1467: o servidor acertou o nome de um cenário extra (vazio ou
            // repetido): o separador passa a mostrar o nome gravado.
            const renamed = data?.scenario_names || {};
            if (Object.keys(renamed).length > 0) {
                setScenarios(prev => prev.map(s => (s?.key && renamed[s.key] != null ? { ...s, name: renamed[s.key] } : s)));
            }
            // LF-1467: FINEs de um separador apagado voltaram ao cenário base como
            // ofertas extra (as colunas já foram juntas acima): relê-se só a lista
            // «FINEs submetidas».
            if (Array.isArray(data?.returned_fine_ids) && data.returned_fine_ids.length > 0) {
                router.reload({ only: ['bankFines'] });
            }
            saveFailuresRef.current = 0; // healthy again — clear the backoff
            setLastSavedAt(new Date());
            setSaveStatus('saved');
            ok = true;
        } catch (error) {
            // BLOCKER-1: on failure we STOP — no re-fire. A failing save must
            // never become a hot retry loop; the next edit (debounce) or the
            // "Tentar novamente" link drives the retry, spaced by a backoff.
            saveFailuresRef.current += 1;
            if (error?.response?.status === 409) {
                // MED-6: the stored map is newer than our token. Do not overwrite
                // on our own — pause the auto-save and let the GC choose. Keep
                // the server's token: without it the card can never leave this
                // state, because the token only ever advanced on a SUCCESSFUL
                // save. Any write the server applied but whose response we never
                // saw (a dropped connection, an unload beacon) would otherwise
                // freeze it for good and 409 every later edit.
                const serverVersion = error?.response?.data?.current_version;
                const parsed = typeof serverVersion !== 'undefined' ? Number(serverVersion) : null;
                if (finalFlush && parsed !== null) {
                    // Leaving the page: nobody is left to answer a conflict, and
                    // dropping the edit in silence is the worse outcome. Adopt
                    // the server's version and try once more (not as a final
                    // flush, so a second 409 stops at the conflict state).
                    mapVersionRef.current = parsed;
                    retryFinalFlush = true;
                } else {
                    conflictVersionRef.current = parsed;
                    conflictRef.current = true;
                    setSaveStatus('conflict');
                }
            } else {
                setSaveStatus('error');
            }
        } finally {
            savingRef.current = false;
            // Re-fire ONLY after a successful save, and only if newer edits
            // landed while this request was in flight. On failure we deliberately
            // do not re-enter here (that was the unbounded 566 req/s loop) — the
            // single exception is the unmount flush's one retry above.
            if (retryFinalFlush) {
                doSaveRef.current?.();
            } else if (
                ok && canEdit && proposalId &&
                simMapPayloadKey(scenariosRef.current) !== savedKeyRef.current &&
                doSaveRef.current
            ) {
                doSaveRef.current();
            }
        }
    };
    doSaveRef.current = doSave;

    // LF-100233 — "Gerar rascunho" e "Enviar" gravam o mapa antes de pedir
    // dados ao servidor; `false` = o mapa no ecrã NÃO ficou gravado (conflito,
    // 500, 422, rede) e quem chama aborta. Ver lib/simMapFlush.js.
    const flushPendingSave = () => flushSimMapSave({
        savingRef,
        conflictRef,
        savedKeyRef,
        currentKey: () => simMapPayloadKey(scenariosRef.current),
        canSave: !!(canEdit && proposalId),
        doSave: () => doSaveRef.current?.(),
    });

    // Debounce: fire a save after the last change, and only while the map is
    // both dirty and editable. Typing keeps resetting the timer, so the server
    // sees one save after the pause, not one per keystroke. After consecutive
    // failures we back off exponentially (2s, 4s, 8s… capped at 15s) so a
    // persistently-failing endpoint is not hammered once per keystroke-pause.
    useEffect(() => {
        if (!canEdit || !proposalId) return;
        if (conflictRef.current) return; // paused: a save could only 409 again
        if (simMapPayloadKey(scenarios) === savedKeyRef.current) return; // not dirty
        const fails = saveFailuresRef.current;
        const delay = fails > 0 ? Math.min(1000 * 2 ** fails, 15000) : 1000;
        const t = setTimeout(() => { doSaveRef.current?.(); }, delay);
        return () => clearTimeout(t);
    }, [scenarios, canEdit, proposalId]);

    // Flush any pending debounced change when the card unmounts (Inertia
    // navigation away) — that's the whole point: no silent data loss.
    useEffect(() => {
        return () => { doSaveRef.current?.({ finalFlush: true }); };
    }, []);

    // HIGH-3 — document unload guard. Flush-on-unmount only covers in-app
    // Inertia navigation, NOT a browser reload / tab-close / back-button, so an
    // edit made in the last ~1s before unload would be lost silently. We (a)
    // best-effort flush the pending change with a keepalive POST on pagehide, and (b)
    // warn on beforeunload while the map is still dirty.
    useEffect(() => {
        if (!canEdit || !proposalId) return;

        const isDirty = () => simMapPayloadKey(scenariosRef.current) !== savedKeyRef.current;

        const beacon = () => {
            if (!isDirty() || conflictRef.current) return;
            try {
                // POST alias — o pedido tem de sobreviver ao unload da página, e é
                // por isso que aqui não se usa o axios.
                //
                // Era um `navigator.sendBeacon`, que não deixa pôr cabeçalhos: o
                // token viajava no corpo (`_token`), lido do `<meta>` — ou seja,
                // congelado no carregamento da página e obsoleto a partir da
                // primeira rotação do token da sessão, altura em que este flush
                // passava a 419 em silêncio e a última edição desaparecia
                // (LF-1149). `fetch` com `keepalive` faz o mesmo que o sendBeacon
                // (é assim que o sendBeacon está especificado) e, esse sim, leva
                // cabeçalhos: o token vai no `X-XSRF-TOKEN`, lido do COOKIE que o
                // Laravel refresca em cada resposta. Num browser sem `keepalive` a
                // opção é simplesmente ignorada e o pedido continua a partir — no
                // pior caso fica pelo "best-effort" que já era.
                const url = route('process.update-simulation-map.beacon', { id: proposalId });
                const payload = JSON.stringify({
                    scenarios: buildSimMapPayload(scenariosRef.current),
                    base_version: mapVersionRef.current,
                });
                fetch(url, {
                    method: 'POST',
                    keepalive: true,
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...csrfHeaders(),
                    },
                    body: payload,
                }).catch(() => { /* best-effort only */ });
            } catch (_) { /* best-effort only */ }
        };

        // beforeunload ONLY warns; it must not write. The prompt it raises can be
        // cancelled, and a beacon fired here would already have been applied by
        // the server while the page lives on with a stale token — every later
        // auto-save would then 409 against a "conflict" the GC caused herself.
        // pagehide only fires when the page really is going away, so the flush
        // belongs there (and it is the more reliable of the two anyway).
        const onBeforeUnload = (e) => {
            if (!isDirty()) return;
            e.preventDefault();
            e.returnValue = ''; // triggers the browser's "unsaved changes" prompt
            return '';
        };
        const onPageHide = () => beacon();

        window.addEventListener('beforeunload', onBeforeUnload);
        window.addEventListener('pagehide', onPageHide);
        return () => {
            window.removeEventListener('beforeunload', onBeforeUnload);
            window.removeEventListener('pagehide', onPageHide);
        };
    }, [canEdit, proposalId]);

    // No PDF a ordem é diferente do ecrã: Mensal primeiro, depois 1º Mês, Anual e Período.
    const SIM_PDF_VIEW_ORDER = ["mensal", "primeiroMes", "anual", "final"];
    // Uma vista sem um único valor não gera página: com três ou quatro cenários
    // o documento chegava a dezasseis folhas, muitas delas só com zeros. A tira
    // continua a mostrar as quatro, para o leitor saber o que existe.
    const simViewHasValues = (view) => {
        const rows = [...(view.expenseRows || []), ...(view.totalRows || []), ...(view.rateRows || [])];
        return rows.some(row => (row.values || []).some(v => {
            const t = String(v ?? '').trim();
            if (t === '' || t === '-') return false;
            return simParseNum(t) !== 0;
        }));
    };
    // LF-1090 / anotação #29: o PDF só identifica o cenário quando o processo
    // tem MAIS DO QUE UM cenário preenchido. Num processo com um cenário único
    // (o caso de tudo o que não é transferência) não há "cenários" a mostrar —
    // a regra é o número de cenários preenchidos, não o tipo de processo, para
    // continuar certa agora que as FINEs preenchem vários (LF-343).
    const filledScenarios = simFilledScenarioCount(scenarios);
    // Rótulos das abas, numerados quando dois cenários partilham o tipo.
    const scenarioLabels = simScenarioLabels(scenarios);
    // LF-100233 — bancos do cenário ATIVO cuja FINE de origem já não existe,
    // derivado do estado vivo (scenarios × bankFines, a mesma lista que "FINEs
    // submetidas" usa). Só o cenário ativo: é para ele que o rascunho da Mida
    // é escrito, e o servidor decide por cenário — a mesma CGD pode ter a FINE
    // apagada num separador e viva noutro. Alimenta o aviso junto ao rascunho.
    const orphanedBankNames = simOrphanedBankNames(scenarios[activeIdx] ? [scenarios[activeIdx]] : [], bankFines);
    // Use the PDF generator hook — one PDF per scenario, with the 3 views.
    const { handleDownloadPdf, getPdfBlob, isGenerating } = useSimulationMapPdfGenerator({
        processId,
        // XD header pills (LF-263). processNumber = numero do processo,
        // clientName = 1º titular, financingType = tipo de crédito. loanAmount
        // doubles as the "Valor em dívida" pill. Rendered only when present, so
        // absent fields (e.g. AA's future per-scenario "Taxa") simply don't
        // draw a pill.
        processNumber,
        clientName,
        financingType,
        loanAmount: defaultLoanCapital
            ? formatEuros(defaultLoanCapital)
            : "",
        // TODOS os cenários preenchidos, cada um com as suas vistas — não só o que
        // estava aberto no ecrã. Uma GC que monta três cenários de taxa enviava
        // ao cliente apenas aquele em que por acaso tinha carregado por último.
        //
        // LF-1090 / anotação #29: o cenário só se identifica quando há mais do
        // que um preenchido; com um só, o cabeçalho cai no tipo de financiamento
        // (recurso do ViewPage).
        scenarios: scenarios
            .map((scen, idx) => ({ scen, idx }))
            .filter(({ scen }) => simScenarioIsFilled(scen))
            .map(({ scen, idx }) => {
                // A nota do "total incompleto" distingue os bancos que ainda não
                // enviaram a FINE (nada a completar) dos que a enviaram incompleta.
                // LF-100380: a coluna de uma oferta a mais («CGD – Obras») só
                // tem FINE com a sua; a FINE principal da CGD não conta para ela
                // (a mesma regra da página do cliente).
                const hasFine = (bankName) => fineColumnHasFine(bankFines, bankName, scen);
                const views = SIM_PDF_VIEW_ORDER
                    .map(key => ({ key, ...simBuildView(scen, key, { hasFine }) }))
                    .filter(simViewHasValues);
                return {
                    label: filledScenarios > 1 ? scenarioLabels[idx] : null,
                    // Um cenário cujas vistas ficaram todas vazias mantém a
                    // primeira: melhor uma folha a zeros do que um cenário que a
                    // GC preencheu e não aparece no documento de todo.
                    views: views.length
                        ? views
                        : [{ key: SIM_PDF_VIEW_ORDER[0], ...simBuildView(scen, SIM_PDF_VIEW_ORDER[0], { hasFine }) }],
                };
            }),
    });

    // PDF da simulação do Seguro de Vida (LF-1099): gerado do cenário ATIVO, só
    // com as colunas cujo seguro foi calculado pelo NOSSO simulador
    // (seguroVidaFonte). Sem nenhuma, devolve null — o relatório segue sem o
    // anexo e o email não o promete. Nome no padrão dos anexos manuais das GCs
    // ("…_TxMista3Anos_100000.pdf").
    const getInsurancePdfBlob = async () => {
        const scen = activeScenario;
        const fontes = scen?.expenses?.seguroVidaFonte || [];
        const rows = (scen?.banks || [])
            .map((bank, i) => ({
                bank,
                capital: scen.expenses.valorEmprestimo?.[i] || '',
                duracao: scen.expenses.duracao?.[i] || '',
                premio: scen.expenses.seguroVida?.[i] || '',
            }))
            .filter((row, i) => fontes[i] && String(row.premio).trim() !== '');
        if (!rows.length) return null;
        const blob = await buildInsurancePdfBlob({
            processNumber: processId,
            clientName,
            scenarioLabel: (filledScenarios > 1 || scen.type) ? scenarioLabels[activeIdx] : '',
            rows,
            // LF-1145: o PDF diz o que está coberto e que o valor é o prémio
            // estimado do 1.º ano.
            coveragesLabel: lifeQuoteCoverages,
        });
        if (!blob) return null;
        return {
            blob,
            filename: insurancePdfFilename({
                clientName,
                scenarioLabel: scen.type ? scenarioLabels[activeIdx] : '',
                capital: simParseNum(rows[0].capital),
            }),
        };
    };

    // Expõe ao componente-pai a função que gera o PDF do mapa (Blob), para o
    // relatório ao cliente o poder anexar. Reregista a cada render para usar
    // sempre o estado atual (cenário/edições). O gerador do PDF do seguro de
    // vida (LF-1099) segue no mesmo registo.
    useEffect(() => {
        // The active scenario index rides along: the client report records it
        // so the public bank-choice page shows the scenario the GC sent.
        // LF-100233 — flushPendingSave rides along too, so "Gerar rascunho"
        // can flush the map's autosave before asking the Mida to read it.
        // orphanedBankNames rides along as well, so the "Enviar" card can show
        // the same warning without waiting for a "Gerar rascunho" click.
        // O último argumento lê, no momento do clique em «Enviar», as colunas
        // sem FINE válida de TODOS os cenários que seguem no PDF (LF-100233).
        if (onRegisterPdf) onRegisterPdf(getPdfBlob, activeIdx, getInsurancePdfBlob, flushPendingSave, orphanedBankNames,
            () => simSendFineWarnings(scenarios, bankFines, scenarioLabels));
    });

    // O TEMPLATE não muda: as colunas continuam a repartir o espaço por igual,
    // e por isso o caso de muitos bancos fica exatamente como está hoje.
    //
    // O que muda é um teto na largura do PRÓPRIO grid. Com `1fr repeat(n, 1fr)`
    // sozinho, um mapa de um só banco dava-lhe 672px — uma caixa de texto do
    // tamanho de meio ecrã. O teto limita o conjunto a ~220px por coluna, e só
    // entra em jogo quando é mais apertado do que o espaço disponível: com sete
    // bancos dá 1760px, acima da largura do cartão, portanto não tem efeito
    // nenhum. (Uma pista-esponja `1fr` no fim seria o outro caminho, mas essa
    // roubava espaço às colunas mesmo quando eram muitas — medido: 170px -> 150px.)
    //
    // Piso de legibilidade por coluna: a etiqueta precisa de ~160px para não
    // partir cada palavra, cada banco de ~130px para o input/valor não ficar
    // espremido. Abaixo da soma, a tabela ganha scroll horizontal EM QUALQUER
    // viewport — antes só havia `min-w-[600px]` abaixo de `sm`, por isso entre
    // 640px e a largura natural do mapa as colunas espremiam-se sem scroll
    // (o "desformatado" ao reduzir a janela). O teto de ~220px por coluna
    // mantém-se: com poucos bancos o mapa não estica até às bordas do cartão.
    const LABEL_COL_MIN = 160;
    const BANK_COL_MIN = 130;
    // + os espaços entre colunas (até gap-4 = 16px, em `lg`): sem eles a grelha
    // é mais larga do que o invólucro e o fundo branco do cabeçalho fixo pára
    // antes da última coluna (LF-1143).
    const GAP_MAX = 16;
    const gridMinWidth = LABEL_COL_MIN + Math.max(banks.length, 1) * BANK_COL_MIN + banks.length * GAP_MAX;
    const gridStyle = {
        gridTemplateColumns: `minmax(${LABEL_COL_MIN}px, 1.2fr) repeat(${banks.length}, minmax(${BANK_COL_MIN}px, 1fr))`,
        maxWidth: `${(banks.length + 1) * 220}px`,
        minWidth: `${gridMinWidth}px`,
    };

    // Um total só se mostra quando TODAS as parcelas de que depende estão
    // preenchidas. Faltando alguma, sai "—" com o que falta ao lado: a GC é
    // quem tem de reparar que a coluna ainda não é comparável, antes de o mapa
    // seguir para o cliente (a página pública recusa-se a somar em branco, e o
    // portão de publicação recusa-se a enviar um cenário sem uma única coluna
    // comparável). Uma célula EM BRANCO não é zero; um 0 escrito à mão é.
    const renderTotal = (bankIndex, keys, value) => {
        if (value !== null) return simFmtMoney(value);
        const missing = simMissingLabels(activeScenario, bankIndex, keys);
        return (
            <span className="flex flex-col items-center leading-tight" title={`Falta: ${missing.join(', ')}`}>
                <span>—</span>
                <span className="text-xs font-normal opacity-80">falta {missing.join(', ')}</span>
            </span>
        );
    };

    return (
        <div className="p-4 sm:p-6">
            {/* Title */}
            <div className="flex justify-between items-center mb-4">
                <h2 className="text-xl font-bold text-neutral-900">
                    Mapa de simulações
                </h2>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            <div className={collapsed ? 'hidden' : ''}>
            {/* Separadores de cenário. Dois conceitos convivem aqui:
                 - cenários de TAXA (LF-343): os cinco que as FINEs descrevem,
                   em qualquer tipo de processo, preenchidos pela análise da FINE;
                 - cenários LIVRES "multiopções" (LF-303): comparação de pedir
                   mais dinheiro, só em Transferência de Crédito.
                A barra aparece quando há mais do que um cenário ou quando a GC
                pode criar um. */}
            {(scenarios.length > 1 || canEdit) && (
            <div className="flex flex-wrap items-center gap-2 mb-4">
                {scenarios.map((sc, idx) => (
                    <div
                        key={idx}
                        className={`flex items-center gap-1 rounded-lg px-3 py-1.5 text-xs sm:text-sm font-medium cursor-pointer transition-colors ${
                            idx === activeIdx ? 'bg-primary text-white' : 'bg-neutral-100 text-neutral-700 hover:bg-neutral-200'
                        }`}
                        onClick={() => {
                            // A escolha à mão manda: descarta a seleção que a
                            // aplicação de uma FINE tenha deixado pendente.
                            pendingActiveIdxRef.current = null;
                            setActiveIdx(idx);
                        }}
                        title={simScenarioIsFilled(sc) ? undefined : 'Cenário ainda por preencher'}
                    >
                        <span>{scenarioLabels[idx]}</span>
                        {!simScenarioIsFilled(sc) && (
                            <span className={`text-xs uppercase tracking-wide ${idx === activeIdx ? 'text-white/70' : 'text-neutral-600'}`}>vazio</span>
                        )}
                        {canEdit && scenarios.length > 1 && (
                            <button
                                onClick={(e) => { e.stopPropagation(); handleRemoveScenario(idx); }}
                                title="Remover cenário"
                                className={`text-base font-bold leading-none ${idx === activeIdx ? 'text-white/80 hover:text-white' : 'text-neutral-600 hover:text-danger-hover'}`}
                            >
                                ×
                            </button>
                        )}
                    </div>
                ))}
                {canEdit && missingScenarioTypes.length > 0 && (
                    <select
                        value=""
                        onChange={(e) => { if (e.target.value) handleAddScenario(e.target.value); }}
                        className={cn(fieldClass(), "w-auto")}
                    >
                        <option value="">+ Cenário de taxa</option>
                        {missingScenarioTypes.map(t => (
                            <option key={t.key} value={t.key}>{t.label}</option>
                        ))}
                    </select>
                )}
                {canEdit && isTransfer && (
                    <Button variant="secondary" size="sm"
                        onClick={() => handleAddScenario(null)}
                        title="Multiopções — o cliente quer pedir mais dinheiro (só Transferência de Crédito). Cria um cenário com a mesma estrutura para preencheres a oferta do novo montante."

                    >
                        + Multiopções
                    </Button>
                )}
            </div>
            )}

            {/* Header: nome do cenário livre (só Transferência) + seletor de vista.
                O valor do empréstimo passou a ser editável por banco (linha na tabela). */}
            <div className="flex flex-wrap items-center gap-3 mb-6">
                {canEdit && ((isTransfer && !activeScenario.type) || activeScenario.key) && (
                    <input
                        type="text"
                        maxLength={60}
                        aria-label="Nome do cenário"
                        onBlur={() => {
                            // LF-1467: o nome de um cenário extra nunca fica vazio nem
                            // repete o de outro extra do mesmo tipo, nem o do base
                            // («Taxa mista», o rótulo do tipo — revisão A r2 MED-1).
                            if (!activeScenario.key) return;
                            const others = scenarios.filter((_, i) => i !== activeIdx);
                            const norm = simBankNormalize(activeScenario.name || '');
                            const clash = norm === simBankNormalize(simScenarioTypeLabel(activeScenario.type) || 'Cenário')
                                || others.some(sc => sc.key && sc.type === activeScenario.type && simBankNormalize(sc.name || '') === norm);
                            if (norm === '' || clash) {
                                setActive(s => { s.name = fineDefaultScenarioName(others, s.type || null); });
                            }
                        }}
                        value={activeScenario.name}
                        onChange={(e) => setActive(s => { s.name = e.target.value; })}
                        placeholder="Nome do cenário"
                        className={cn(fieldClass(), "w-40")}
                    />
                )}
                {activeScenario.type && !(canEdit && activeScenario.key) && (
                    <span className="rounded-lg px-3 py-2 text-xs sm:text-sm font-semibold text-neutral-800 bg-primary/10">
                        {scenarioLabels[activeIdx]}
                    </span>
                )}
                <div className="flex items-center gap-1 ml-auto bg-neutral-100 rounded-lg p-1">
                    {SIM_VIEWS.map(v => (
                        <button
                            key={v.key}
                            onClick={() => setView(v.key)}
                            className={`rounded-full px-3 py-1 text-xs font-medium transition-colors ${
                                view === v.key ? 'bg-primary text-white' : 'text-neutral-700 hover:text-neutral-900'
                            }`}
                        >
                            {v.label}
                        </button>
                    ))}
                </div>
            </div>
            {view !== 'mensal' && (
                <p className="text-xs text-neutral-600 mb-3 -mt-3">
                    Valores calculados automaticamente a partir da vista Mensal. Para editar, muda para “Mensal”.
                </p>
            )}

            {/* Numa Transferência a 1.ª coluna não é uma proposta — é o que o
                cliente já paga hoje. O cenário nasce com «ATUAL» lá escrito, mas
                nada impedia que fosse apagado, e um mapa sem essa palavra imprime
                o crédito atual do cliente no meio das ofertas, como se fosse mais
                uma. O aviso só aparece quando a palavra falta: quem já a tem não
                precisa de o ler. */}
            {/* LF-100451 — o valor de aquisição fica gravado por coluna: mudar o
                valor no pedido (ou aplicar uma FINE que leu outro) deixa o mapa
                com um valor que já não é o do pedido, e ninguém dava por isso. */}
            {acquisitionDrift.length > 0 && (
                <div className="mb-3 -mt-1 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs leading-relaxed text-amber-800 sm:text-xs">
                    <strong>O Valor de Aquisição do mapa está desatualizado.</strong> O pedido tem{' '}
                    {simFmtMoney(simParseNum(defaultAcquisition))}, mas {acquisitionDrift.length === 1 ? 'uma coluna tem' : `${acquisitionDrift.length} colunas têm`} outro
                    valor{acquisitionDrift.length === 1 && acquisitionDrift[0].bank ? ` («${acquisitionDrift[0].bank}»: ${acquisitionDrift[0].value})` : ''}.
                    {canEdit && (
                        <button
                            type="button"
                            onClick={() => setScenarios(prev => simApplyAcquisition(prev, defaultAcquisition))}
                            className="ml-2 font-semibold underline"
                        >
                            Usar o valor do pedido em todas as colunas
                        </button>
                    )}
                </div>
            )}

            {isTransfer && !simBankIsCurrentLoan(scenarios[activeIdx]?.banks?.[0] || '') && (
                <p className="mb-3 -mt-1 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs leading-relaxed text-amber-800 sm:text-xs">
                    <strong>A 1.ª coluna é o empréstimo que o cliente tem hoje</strong>, não uma proposta.
                    Mantém a palavra <strong>ATUAL</strong> no nome dela (por exemplo «BCP ATUAL») — é assim
                    que o PDF a separa das opções de transferência, em vez de a imprimir como mais uma oferta.
                </p>
            )}

            {/* Mapa de Simulações — despesas + taxas NUM SÓ scroll horizontal:
                uma única região de scroll para as colunas dos bancos nunca se
                desalinharem (antes cada tabela rolava por si). */}
            {/* LF-1143: o scroll é DESTE contentor (horizontal e vertical, com teto de
                altura) e não da página: a 1.ª coluna (rótulos) fica fixa à esquerda e
                a linha dos bancos fixa em cima — com 6-8 bancos nunca se perde o
                banco a que uma célula pertence. Todas as linhas da grelha são filhas
                diretas do invólucro, por isso o seletor cobre-as sem tocar em cada
                uma. */}
            <div
                data-testid="sim-map-scroll"
                className="mb-6 overflow-auto max-h-[75vh] -mx-4 sm:-mx-6 px-4 sm:px-6"
            >
                <div
                    style={{ minWidth: gridMinWidth }}
                    className="[&_.grid>*:first-child]:sticky [&_.grid>*:first-child]:left-0 [&_.grid>*:first-child]:z-10 [&_.grid>*:first-child]:bg-white [&_.grid>*:first-child]:pr-2 [&_.grid>*:first-child]:before:content-[''] [&_.grid>*:first-child]:before:absolute [&_.grid>*:first-child]:before:right-full [&_.grid>*:first-child]:before:top-0 [&_.grid>*:first-child]:before:h-full [&_.grid>*:first-child]:before:w-4 sm:[&_.grid>*:first-child]:before:w-6 [&_.grid>*:first-child]:before:bg-white"
                >
                    {/* Table Header */}
                    <div className="grid gap-2 sm:gap-3 lg:gap-4 pb-3 pt-1 sticky top-0 z-20 bg-white" style={gridStyle}>
                        <div className="text-xs sm:text-sm md:text-base font-bold text-neutral-700 flex items-center">Bancos</div>
                        {banks.map((bank, index) => (
                            <div key={index} className={`flex flex-col items-center justify-center rounded-lg ${isChosenBank(index) ? 'bg-green-50 ring-2 ring-green-500 p-1' : ''}`}>
                                {isChosenBank(index) && (
                                    <span
                                        title={chosenTooltip}
                                        className="mb-1 inline-flex max-w-full items-center justify-center gap-1 rounded-full bg-green-600 text-white text-[9px] sm:text-[10px] font-semibold leading-tight text-center px-2 py-0.5"
                                    >
                                        <FaCheck className="w-2.5 h-2.5 flex-shrink-0" /> Escolha do cliente
                                    </span>
                                )}
                                {canEdit ? (
                                    /* LF-1108: os botões de análise de FINE por coluna saíram —
                                       o upload de FINEs é ÚNICO, em baixo ("Adiciona mais
                                       FINES"), e a extração sugere o banco na revisão. */
                                    <div className="flex flex-col items-stretch gap-1 w-full">
                                        <div className="flex items-center gap-1 w-full">
                                            <input
                                                type="text"
                                                value={bank}
                                                title={bank || undefined}
                                                onChange={(e) => handleBankNameChange(index, e.target.value)}
                                                className="rounded-lg px-2 py-1 text-xs md:text-sm font-medium text-neutral-700 bg-neutral-100 border-none focus:outline-none focus:ring-2 focus:ring-primary w-full text-center"
                                                placeholder="Banco"
                                            />
                                            {banks.length > 1 && (
                                                <button
                                                    onClick={() => handleRemoveBank(index)}
                                                    title="Remover banco"
                                                    className="text-neutral-600 hover:text-danger-hover text-base font-bold leading-none flex-shrink-0"
                                                >
                                                    ×
                                                </button>
                                            )}
                                        </div>
                                        {/* LF-100380: two columns of one bank — say which offer this is. */}
                                        {fineColumnOfferCaption(banks, index) && (
                                            <span className="text-xs font-semibold text-primary text-center truncate" title={bank} data-testid="bank-offer-caption">
                                                {fineColumnOfferCaption(banks, index)}
                                            </span>
                                        )}
                                        {amountWarningFor(index) && (
                                            <span className="text-xs text-fg-caution text-center" data-testid="fine-amount-warning">{amountWarningFor(index)}</span>
                                        )}
                                    </div>
                                ) : (
                                    <span className="flex flex-col items-center text-xs md:text-sm font-medium text-neutral-700 text-center" title={bank || undefined}>
                                        {bank}
                                        {fineColumnOfferCaption(banks, index) && (
                                            <span className="text-xs font-semibold text-primary truncate" data-testid="bank-offer-caption">{fineColumnOfferCaption(banks, index)}</span>
                                        )}
                                        {amountWarningFor(index) && (
                                            <span className="text-xs text-fg-caution" data-testid="fine-amount-warning">{amountWarningFor(index)}</span>
                                        )}
                                    </span>
                                )}
                            </div>
                        ))}
                    </div>

                    {/* Expense Rows */}
                    {visibleExpenseRows.map((expense) => (
                        <div key={expense.key} className="grid gap-2 sm:gap-3 lg:gap-4 mb-2" style={gridStyle}>
                            <div className="text-xs md:text-sm font-medium text-neutral-700 flex items-center flex-wrap">
                                {expense.label}
                                {view === "final" && expense.kind === "onetime" && (
                                    <span className="text-xs text-neutral-600 ml-1">(uma vez, na escritura)</span>
                                )}
                                {expense.key === "seguroVida" && (
                                    <span
                                        className="text-xs text-neutral-600 ml-1"
                                        title="O seguro de vida da FINE do banco não é usado — o seguro aplicado é o nosso (Real Vida)."
                                    >
                                        (o nosso)
                                    </span>
                                )}
                            </div>
                            {banks.map((bank, bankIndex) => (
                                rowEditable(expense) ? (
                                    <div key={bankIndex} className="flex flex-col gap-1">
                                    <input
                                        type="text"
                                        value={activeScenario.expenses[expense.key][bankIndex]}
                                        onChange={(e) => setActive(s => {
                                            s.expenses[expense.key][bankIndex] = e.target.value;
                                            // Escrito à mão deixa de ser "do nosso simulador".
                                            if (expense.key === 'seguroVida' && s.expenses.seguroVidaFonte) {
                                                s.expenses.seguroVidaFonte[bankIndex] = '';
                                            }
                                            // LF-1163: e deixa de ser o nosso cálculo de IMT + Selo.
                                            if (expense.key === SIM_TAX_KEY && s.expenses[SIM_TAX_SOURCE_KEY]) {
                                                s.expenses[SIM_TAX_SOURCE_KEY][bankIndex] = '';
                                            }
                                        })}
                                        onBlur={expense.kind === 'duration' ? undefined : () => setActive(s => {
                                            const v = s.expenses[expense.key][bankIndex];
                                            if (v === '' || v == null) return;
                                            const formatted = simFmtMoney(simParseNum(v));
                                            s.expenses[expense.key][bankIndex] = formatted;
                                        })}
                                        className={`rounded-lg px-2 sm:px-3 py-1.5 sm:py-2 text-xs md:text-sm text-neutral-700 border-none focus:outline-none focus:ring-2 focus:ring-primary w-full ${isChosenBank(bankIndex) ? 'bg-green-50' : 'bg-neutral-100'}`}
                                    />
                                    {/* Impostos de escritura: de cada banco (08/09 — o Selo
                                        sobre o crédito muda com o montante aprovado por cada
                                        um). O que fica do LF-1150 é a comodidade: um clique
                                        leva o valor desta célula às outras colunas. */}
                                    {expense.key === SIM_TAX_KEY
                                        && banks.length > 1
                                        && String(activeScenario.expenses[SIM_TAX_KEY]?.[bankIndex] || '').trim() !== '' && (
                                        <button
                                            type="button"
                                            onClick={() => setActive(s => simTaxCopyToOthers(s, bankIndex))}
                                            title="Copiar este valor de IMT + Imposto do Selo para as outras colunas do cenário. Cada coluna continua editável depois."
                                            className="self-center text-xs text-neutral-600 hover:text-neutral-900 underline underline-offset-2"
                                        >
                                            copiar para as outras colunas
                                        </button>
                                    )}
                                    {/* LF-1163: o valor calculado diz que o é (e com que
                                        pressupostos); senão, a ação para o calcular. */}
                                    {expense.key === SIM_TAX_KEY && proposalId && !simBankIsCurrentLoan(bank) && !deedTaxApplies && (
                                        <span
                                            className="text-xs text-neutral-500 text-center"
                                            title={`Num ${financingTypeLabel(financingType)} não há escritura de imóvel: os impostos de escritura não se calculam.`}
                                            data-testid="deed-tax-no-deed"
                                        >
                                            sem escritura
                                        </span>
                                    )}
                                    {expense.key === SIM_TAX_KEY && proposalId && !simBankIsCurrentLoan(bank) && deedTaxApplies && (
                                        activeScenario.expenses[SIM_TAX_SOURCE_KEY]?.[bankIndex] === SIM_TAX_SOURCE_CALCULATED ? (
                                            <span
                                                className="text-xs text-success bg-green-50 rounded-lg px-1.5 py-0.5 text-center"
                                                title={deedTaxTitle(deedTaxInfo[`${bank}|${bankIndex}`])}
                                                data-testid="deed-tax-calculated"
                                            >
                                                calculado (IMT + Selo)
                                            </span>
                                        ) : (
                                            <button
                                                type="button"
                                                onClick={() => calculateDeedTaxes(bankIndex)}
                                                disabled={deedTaxBusy != null}
                                                title="Calcular o IMT e o Imposto do Selo com o Valor de Aquisição, o Valor do empréstimo e a Duração desta coluna (tabela do simulador de crédito)"
                                                className="self-center text-xs text-neutral-600 hover:text-neutral-900 underline underline-offset-2 disabled:opacity-50 inline-flex items-center gap-1"
                                            >
                                                {deedTaxBusy === bankIndex ? (<><FaSpinner className="animate-spin" /> a calcular…</>) : 'calcular'}
                                            </button>
                                        )
                                    )}
                                    {expense.key === 'custosOperacao' && dpaCompositionHint(bank)}
                                    {/* Seguro de vida: calculado pelo NOSSO simulador (Real
                                        Vida), nunca copiado da FINE do banco (linha 340).
                                        LF-1099: a simulação corre sozinha quando uma FINE
                                        preenche a coluna; aqui fica só o caminho de
                                        recuperação — a ação discreta "recalcular" para
                                        quando a cotação falhou ou a célula foi editada. */}
                                    {expense.key === 'seguroVida' && proposalId && (
                                        activeScenario.expenses.seguroVidaFonte?.[bankIndex] ? (
                                            <span
                                                className="text-xs text-success bg-green-50 rounded-lg px-1.5 py-0.5 text-center"
                                                title={`Valor ESTIMADO: prémio mensal do 1.º ano calculado pelo nosso simulador (Real Vida) com a data de nascimento dos titulares, o montante e o prazo desta coluna.${lifeQuoteCoverages ? ` Coberturas: ${lifeQuoteCoverages}.` : ''} A Real Vida recalcula o prémio todos os anos com a idade e o capital em dívida.`}
                                            >
                                                estimado pelo nosso simulador
                                            </span>
                                        ) : (
                                            <button
                                                type="button"
                                                onClick={() => quoteLifeInsurance(bankIndex)}
                                                disabled={lifeQuoteBank != null}
                                                title="Recalcular o nosso seguro de vida (Real Vida) com os dados do processo e desta coluna"
                                                className="self-center text-xs text-neutral-600 hover:text-neutral-900 underline underline-offset-2 disabled:opacity-50 inline-flex items-center gap-1"
                                            >
                                                {lifeQuoteBank === bankIndex ? (<><FaSpinner className="animate-spin" /> a simular…</>) : 'recalcular'}
                                            </button>
                                        )
                                    )}
                                    </div>
                                ) : (
                                    <div key={bankIndex} className="flex flex-col gap-1">
                                    <div
                                        className={`rounded-lg px-2 sm:px-3 py-1.5 sm:py-2 text-xs md:text-sm w-full min-h-[30px] sm:min-h-[36px] flex items-center ${isChosenBank(bankIndex) ? 'bg-green-100 text-green-900' : 'bg-neutral-200 text-neutral-700'}`}
                                    >
                                        {expense.kind === 'duration'
                                            ? (activeScenario.expenses.duracao[bankIndex] || '—')
                                            : (() => {
                                                // Célula em branco → "—", nunca "0,00€".
                                                const v = simCellValueOrNull(activeScenario, expense.key, expense.kind, bankIndex, view);
                                                return v === null ? '—' : simFmtMoney(v);
                                            })()}
                                    </div>
                                    {expense.key === 'custosOperacao' && dpaCompositionHint(bank)}
                                    </div>
                                )
                            ))}
                        </div>
                    ))}

                    {/* Totais. No "período completo" a decomposição vem em 3 linhas:
                        recorrentes + custos de escritura (uma vez) = custo total da operação. */}
                    {view === "final" ? (
                        <>
                            <div className="grid gap-2 sm:gap-3 lg:gap-4 mt-4" style={gridStyle}>
                                <div className="text-xs md:text-sm font-semibold text-neutral-700 flex items-center">
                                    Despesas recorrentes (período completo)
                                </div>
                                {banks.map((bank, bankIndex) => (
                                    <div key={bankIndex} className={`rounded-lg px-2 sm:px-3 lg:px-4 py-2 sm:py-3 text-xs md:text-sm font-semibold text-center flex items-center justify-center min-h-[32px] sm:min-h-[40px] w-full ${isChosenBank(bankIndex) ? 'bg-green-100 text-green-900' : 'bg-neutral-200 text-neutral-800'}`}>
                                        {renderTotal(bankIndex, SIM_RECURRING_FINAL_KEYS, simRecurringTotalOrNull(activeScenario, bankIndex, "final"))}
                                    </div>
                                ))}
                            </div>
                            <div className="grid gap-2 sm:gap-3 lg:gap-4 mt-2" style={gridStyle}>
                                <div className="text-xs md:text-sm font-semibold text-neutral-700 flex items-center">
                                    {/* "impostos incluídos" é literal: inclui IMT + Selo,
                                        ao contrário do "Valor aproximado a pagar de
                                        Escritura" do relatório por email, que só soma
                                        Custos Contratuais + DPA. */}
                                    Custos de escritura, impostos incluídos (uma vez)
                                </div>
                                {banks.map((bank, bankIndex) => (
                                    <div key={bankIndex} className={`rounded-lg px-2 sm:px-3 lg:px-4 py-2 sm:py-3 text-xs md:text-sm font-semibold text-center flex items-center justify-center min-h-[32px] sm:min-h-[40px] w-full ${isChosenBank(bankIndex) ? 'bg-green-100 text-green-900' : 'bg-neutral-200 text-neutral-800'}`}>
                                        {renderTotal(bankIndex, SIM_ESCRITURA_TOTAL_KEYS, simOnetimeTotalOrNull(activeScenario, bankIndex))}
                                    </div>
                                ))}
                            </div>
                            <div className="grid gap-2 sm:gap-3 lg:gap-4 mt-2" style={gridStyle}>
                                <div className="text-xs md:text-sm font-bold text-neutral-700 flex items-center">
                                    Custo total da operação
                                </div>
                                {banks.map((bank, bankIndex) => (
                                    <div key={bankIndex} title={isChosenBank(bankIndex) ? chosenTooltip : undefined} className={`rounded-lg px-2 sm:px-3 lg:px-4 py-2 sm:py-3 lg:py-4 text-xs md:text-sm font-bold text-center flex items-center justify-center min-h-[36px] sm:min-h-[44px] md:min-h-[48px] w-full ${isChosenBank(bankIndex) ? 'bg-green-600 text-white' : 'bg-accent text-neutral-900'}`}>
                                        {renderTotal(bankIndex, simTotalKeysForView("final"), simTotalValueOrNull(activeScenario, bankIndex, "final"))}
                                    </div>
                                ))}
                            </div>
                        </>
                    ) : (
                        <div className="grid gap-2 sm:gap-3 lg:gap-4 mt-4" style={gridStyle}>
                            <div className="text-xs md:text-sm font-bold text-neutral-700 flex items-center">
                                Despesas Totais
                            </div>
                            {banks.map((bank, bankIndex) => (
                                <div
                                    key={bankIndex}
                                    title={isChosenBank(bankIndex) ? chosenTooltip : undefined}
                                    className={`rounded-lg px-2 sm:px-3 lg:px-4 py-2 sm:py-3 lg:py-4 text-xs md:text-sm font-bold text-center flex items-center justify-center min-h-[36px] sm:min-h-[44px] md:min-h-[48px] w-full ${isChosenBank(bankIndex) ? 'bg-green-600 text-white' : 'bg-accent text-neutral-900'}`}
                                >
                                    {renderTotal(bankIndex, simTotalKeysForView(view), simTotalValueOrNull(activeScenario, bankIndex, view))}
                                </div>
                            ))}
                        </div>
                    )}
                    {/* Rates — na MESMA região de scroll das despesas: Spread, TAN e
                        estrutura acompanham sempre as colunas dos bancos. */}
                    {/* Sem invólucro: as linhas têm de ser irmãs das outras para a
                        1.ª coluna fixa as apanhar (LF-1143). */}
                    <>
                        {SIM_RATE_ROWS.map((rate, rateIdx) => (
                            <div key={rate.key} className={`grid gap-2 sm:gap-3 lg:gap-4 mb-2 ${rateIdx === 0 ? 'mt-6' : ''}`} style={gridStyle}>
                                <div className="text-xs md:text-sm font-medium text-neutral-700 flex items-center flex-wrap">
                                    {rate.label}
                                    {rate.key === 'estruturaTaxa' && (
                                        <span
                                            className="text-xs text-neutral-600 ml-1"
                                            title="A prestação futura em taxa variável não é calculada nem apresentada — a Euribor a 2-3 anos é desconhecida. Comunica-se o spread e a estrutura da taxa."
                                        >
                                            (em vez de prestações futuras)
                                        </span>
                                    )}
                                </div>
                                {banks.map((bank, bankIndex) => (
                                    editableInputs ? (
                                        <input
                                            key={bankIndex}
                                            type="text"
                                            value={activeScenario.rates[rate.key]?.[bankIndex] || ''}
                                            onChange={(e) => setActive(s => { s.rates[rate.key][bankIndex] = e.target.value; })}
                                            // LF-100484: o spread que o campo tinha ao entrar fica no
                                            // próprio input; ao sair, o texto da estrutura acompanha-o.
                                            onFocus={rate.key === 'spread' ? (e) => { e.currentTarget.dataset.focusValue = e.currentTarget.value; } : undefined}
                                            // A estrutura da taxa é texto livre; as outras linhas
                                            // são percentagens e formatam-se ao sair do campo.
                                            onBlur={rate.kind === 'text' ? undefined : (e) => {
                                                const onFocusValue = e.currentTarget.dataset.focusValue;
                                                setActive(s => {
                                                    if (rate.key === 'spread' && s.rates.estruturaTaxa && onFocusValue !== undefined) {
                                                        s.rates.estruturaTaxa[bankIndex] = simSyncRateStructure(s.rates.estruturaTaxa[bankIndex], onFocusValue, s.rates.spread[bankIndex]);
                                                    }
                                                    s.rates[rate.key][bankIndex] = simFmtPct(s.rates[rate.key][bankIndex]);
                                                });
                                                delete e.currentTarget.dataset.focusValue;
                                            }}
                                            placeholder={rate.kind === 'text' ? 'Ex.: Fixa 24 meses a 3,1%, depois Euribor 6M + 0,9%' : undefined}
                                            className={`rounded-lg px-2 sm:px-3 py-1.5 sm:py-2 text-xs md:text-sm text-neutral-700 border-none focus:outline-none focus:ring-2 focus:ring-primary w-full ${isChosenBank(bankIndex) ? 'bg-green-50' : 'bg-neutral-100'}`}
                                        />
                                    ) : (
                                        <div
                                            key={bankIndex}
                                            className={`rounded-lg px-2 sm:px-3 py-1.5 sm:py-2 text-xs md:text-sm w-full min-h-[30px] sm:min-h-[36px] flex items-center ${isChosenBank(bankIndex) ? 'bg-green-100 text-green-900' : 'bg-neutral-200 text-neutral-700'}`}
                                        >
                                            {activeScenario.rates[rate.key]?.[bankIndex] || ''}
                                        </div>
                                    )
                                ))}
                            </div>
                        ))}
                    </>
                </div>
            </div>

            {/* #190 review H-2 — a vista "Até fim do empréstimo" multiplica a
                mensalidade do PERÍODO INICIAL por todo o prazo. Num cenário misto
                ou variável isso é uma projeção à taxa de hoje; a GC vê aqui o
                mesmo pressuposto que o cliente vê no PDF e na página pública.
                Suprimir a vista para cenários variáveis é decisão de produto.
                (Fora da região de scroll: texto corrido a largura total.) */}
            {view === "final" && (
                <p className="text-xs text-neutral-600 bg-neutral-50 border border-neutral-200 rounded-lg px-3 py-2 mb-6 -mt-2">
                    Os totais até ao fim do empréstimo assumem que a mensalidade do período
                    inicial se mantém durante todo o prazo. Em taxa variável ou mista a
                    prestação muda quando o período inicial termina, conforme a Euribor em
                    vigor nessa data — que hoje é desconhecida.
                </p>
            )}

            {/* Action Buttons */}
            <div className="flex flex-wrap gap-3">
                {/* Num produto vendido através de um único banco não há nada
                    para acrescentar: só se pode simular com esse banco, e o
                    servidor recusa a escolha de qualquer outro. O × da coluna já
                    não aparece quando só existe uma (banks.length > 1), portanto
                    a coluna também não se perde. */}
                {canEdit && !exclusiveBankColumn && (
                    <Button variant="secondary"
                        onClick={handleAddBank}

                    >
                        + Adicionar banco
                    </Button>
                )}
                {/* Sem botão "Guardar": o mapa grava-se sozinho. Só fica o estado
                    da gravação automática (pedido da Margarida, 21/08). */}
                {canEdit && proposalId && (
                    <div className="flex items-center">
                        <SimMapSaveStatus
                            status={saveStatus}
                            lastSavedAt={lastSavedAt}
                            onRetry={() => doSaveRef.current?.()}
                            onReload={() => router.reload({ only: ['proposal'] })}
                            onForceSave={() => {
                                // Keep what is on screen and write over the stored
                                // map: adopt the server's token, lift the pause and
                                // save. Only ever reached by an explicit click.
                                if (conflictVersionRef.current !== null) {
                                    mapVersionRef.current = conflictVersionRef.current;
                                }
                                conflictVersionRef.current = null;
                                conflictRef.current = false;
                                saveFailuresRef.current = 0;
                                doSaveRef.current?.();
                            }}
                        />
                    </div>
                )}
                <Button
                    onClick={handleDownloadPdf}
                    disabled={isGenerating}
                    variant="dark" size="md"
                >
                    {isGenerating ? (
                        <>
                            <FaSpinner className="animate-spin" />
                            A gerar PDF...
                        </>
                    ) : (
                        "Faz Download do PDF"
                    )}
                </Button>
            </div>
            </div>

            {/* FINE auto-analysis: hidden file input (shared by all bank columns). */}
            {fineExtractionEnabled && (
                <input
                    ref={fineInputRef}
                    type="file"
                    accept="application/pdf,.pdf"
                    className="hidden"
                    onChange={handleFineFileSelected}
                />
            )}

            <Modal
                show={!!removeScenarioAsk}
                onClose={() => setRemoveScenarioAsk(null)}
                maxWidth="md"
                labelledBy="remove-scenario-title"
                panelClassName="p-6"
            >
                {removeScenarioAsk && (
                    <div data-testid="remove-scenario-confirm">
                        <h2 id="remove-scenario-title" className="text-xl font-bold text-neutral-900 mb-3">Remover o cenário «{removeScenarioAsk.label}»?</h2>
                        <p className="text-sm text-neutral-700 mb-4">
                            Este cenário tem {removeScenarioAsk.count === 1 ? '1 FINE' : `${removeScenarioAsk.count} FINEs`}: voltam ao cenário base do mesmo tipo de taxa
                            como ofertas extra («banco – {removeScenarioAsk.label}»), sem tocar nas colunas que lá estão: a
                            coluna de cada uma passa para o cenário base com os seus valores; uma FINE sem valores neste
                            separador fica como oferta extra (sem coluna). O resto da tabela deste separador é apagado.
                        </p>
                        <div className="flex justify-end gap-2">
                            <Button type="button" variant="secondary" onClick={() => setRemoveScenarioAsk(null)}>
                                Cancelar
                            </Button>
                            <Button type="button" variant="danger" onClick={() => { const i = removeScenarioAsk.index; setRemoveScenarioAsk(null); removeScenarioNow(i); }}>
                                Remover cenário
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>

            {/* FINE review modal — GC confirms the suggestion before it hits the map. */}
            <Modal
                show={!!fineReview}
                onClose={closeFineReview}
                maxWidth="lg"
                labelledBy="fine-review-title"
                panelClassName="my-auto"
            >
            {fineReview && (
                    <div className="max-h-[85vh] overflow-y-auto p-5 sm:p-6">
                        <div className="flex items-start justify-between mb-1">
                            <h2 id="fine-review-title" className="text-xl font-bold text-neutral-900">
                                Análise da FINE{fineReview.bankName ? ` — ${fineReview.bankName}` : ''}
                            </h2>
                            <button type="button" onClick={closeFineReview} aria-label="Fechar" className="text-neutral-600 hover:text-neutral-700 text-lg leading-none">×</button>
                        </div>

                        <FineSourceWarning source={fineReview.source} />
                        <FineCoverageWarning coverage={fineReview.coverage} />

                        {/* LF-1108 — o banco desta FINE. O mais provável (BankNameMatcher
                            sobre o mutuante da Secção 1) vem pré-selecionado; a GC pode
                            corrigir. Sem sugestão com confiança, fica por escolher. */}
                        <div className="mb-3">
                            <label className="block text-xs font-semibold text-neutral-700 mb-1">
                                Banco desta FINE
                            </label>
                            <select
                                value={fineReview.bankName || ''}
                                onChange={(e) => changeFineReviewBank(e.target.value)}
                                className={cn(fieldClass(), "w-full")}
                            >
                                <option value="">Escolher o banco…</option>
                                {fineReview.options.map((o) => (
                                    <option key={o.value} value={o.value}>{o.label}</option>
                                ))}
                            </select>
                            {fineReview.suggestedBank ? (
                                <p className="text-xs text-neutral-600 mt-1">
                                    Banco detetado na FINE: <strong>{fineReview.fineBankName || fineReview.suggestedBank}</strong> — pré-selecionado automaticamente. Corrija se não for o certo.
                                </p>
                            ) : (
                                <p className="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-2 py-1.5 mt-1">
                                    {fineReview.fineBankName
                                        ? <>A FINE identifica o mutuante <strong>«{fineReview.fineBankName}»</strong>, que não corresponde com confiança a nenhuma coluna do mapa — confirme a escolha do banco.</>
                                        : <>Não foi possível identificar o banco desta FINE com confiança — escolha o banco manualmente.</>}
                                </p>
                            )}
                            {/* Aviso NÃO bloqueante quando a escolha manual contradiz o
                                mutuante da FINE — a troca é por vezes intencional. */}
                            {fineReview.bankName && fineReview.fineBankName
                                && !simBankMatches(fineReview.fineBankName, fineReview.bankName) && (
                                <p className="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-2 py-1.5 mt-1">
                                    Esta FINE parece ser do <strong>«{fineReview.fineBankName}»</strong>, mas vai ser
                                    aplicada na coluna <strong>«{fineReview.bankName}»</strong>. Confirme que é o banco certo.
                                </p>
                            )}
                        </div>
                        {/* LF-100181 — o cenário desta FINE. Um banco que oferece
                            três cenários manda TRÊS FINEs, e é este campo que as
                            distingue: sem ele, a segunda substituía a primeira. */}
                        <div className="mb-3">
                            <label className="block text-xs font-semibold text-neutral-700 mb-1">
                                Cenário desta FINE
                            </label>
                            <select
                                value={fineReview.scenarioType || ''}
                                onChange={(e) => setFineReview(prev => {
                                    if (!prev) return prev;
                                    const next = {
                                        ...prev,
                                        scenarioType: e.target.value,
                                        // LF-1467: o cenário extra era de outro tipo.
                                        scenarioKey: '',
                                        // LF-100380: outro cenário, outras FINEs em conflito.
                                        ...FINE_CHOICE_RESET,
                                    };
                                    // LF-1405: a pré-visualização sai do estado NOVO (tipo, chave e
                                    // escolha já repostos), tal como a aplicação o vai ler.
                                    return { ...next, groups: buildFineGroups(next.rawGroups, next.bankName, next.threshold, undefined, fineReviewScenarioOpts(next)) };
                                })}
                                className={cn(fieldClass(), "w-full")}
                            >
                                {simFineScenarioOptions().map((o) => (
                                    <option key={o.value || 'none'} value={o.value}>{o.label}</option>
                                ))}
                            </select>
                            <p className="text-xs text-neutral-600 mt-1">
                                {fineReview.scenarioDetected
                                    ? <>Cenário detetado na FINE: <strong>{simFineScenarioLabel(fineReview.scenarioDetected)}</strong> — pré-selecionado automaticamente. Corrija se não for o certo.</>
                                    : <>A extração não identificou o cenário desta FINE — escolha-o para o cliente a ver na coluna certa.</>}
                            </p>
                        </div>
                        {/* LF-1467 — dois ou mais cenários do mesmo tipo: em qual entra esta FINE. */}
                        {fineReview.scenarioType && fineTargetScenarioOptions(scenarios, fineReview.scenarioType).length > 1 && (
                            <div className="mb-3">
                                <label className="block text-xs font-semibold text-neutral-800 mb-1" htmlFor="fine-target-scenario">
                                    Separador onde esta FINE entra
                                </label>
                                <select
                                    id="fine-target-scenario"
                                    value={fineReview.scenarioKey || ''}
                                    onChange={(e) => setFineReview(prev => {
                                        if (!prev) return prev;
                                        const next = { ...prev, scenarioKey: e.target.value, ...FINE_CHOICE_RESET };
                                        return { ...next, groups: buildFineGroups(next.rawGroups, next.bankName, next.threshold, undefined, fineReviewScenarioOpts(next)) };
                                    })}
                                    className="w-full rounded-lg px-3 py-2 text-sm bg-neutral-50 text-neutral-900 border-0 focus:ring-2 focus:ring-primary"
                                >
                                    {fineTargetScenarioOptions(scenarios, fineReview.scenarioType).map(({ key, idx }) => (
                                        <option key={key || 'default'} value={key}>{scenarioLabels[idx]}</option>
                                    ))}
                                </select>
                            </div>
                        )}
                        {/* LF-100380 — o banco já tem FINE neste cenário: a GC escolhe. */}
                        {fineReviewConflicts(fineReview).length > 0 && (
                            <FineConflictChoice
                                conflicts={fineReviewConflicts(fineReview)}
                                bankName={fineReview.bankName}
                                choice={fineReview.fineChoice}
                                replaceFineId={fineReview.replaceFineId}
                                offerLabel={fineReview.offerLabel}
                                canBeMain={!fineSlotHasMain(fineReview)}
                                onChange={changeFineChoice}
                                allowNewScenario
                                scenarioName={fineReview.scenarioName}
                            />
                        )}
                        <p className="text-xs text-neutral-600 mb-2">
                            {fineReview.groups.length > 0 ? (
                                <>Valores extraídos automaticamente, um bloco por cenário descrito na FINE.
                                Reveja, assinale os que quer aplicar (os campos com baixa confiança estão
                                marcados para revisão) e clique em “Aplicar e submeter FINE”. Nenhum valor
                                entra no mapa sem essa confirmação. </>
                            ) : (
                                <>Não foram encontrados campos preenchíveis nesta FINE. </>
                            )}
                            Ao confirmar, a FINE é <strong>submetida em “FINEs submetidas”</strong> e fica
                            disponível ao cliente; os valores assinalados são copiados para o mapa e guardados
                            automaticamente.
                        </p>
                        <p className="text-xs text-neutral-600 mb-4">
                            Não são extraídas prestações futuras em taxa variável: a Euribor daqui a
                            2-3 anos é desconhecida, por isso comunica-se o <strong>spread</strong> e a
                            <strong> estrutura da taxa</strong>. O <strong>seguro de vida</strong> da FINE
                            também não é usado — o seguro aplicado é o nosso.
                        </p>

                        <div className="space-y-4 mb-5">
                            {fineReview.groups.map((group, gi) => (
                            <div key={gi}>
                                <div className="flex items-center gap-2 mb-2">
                                    <span className="text-xs sm:text-sm font-bold text-neutral-800">{group.extra && String(fineReview.scenarioName || '').trim() ? fineReview.scenarioName.trim() : group.label}</span>
                                    {group.isNew && (
                                        <span className="text-xs font-bold text-neutral-800 bg-primary/10 rounded-lg px-1.5 py-0.5">
                                            novo cenário
                                        </span>
                                    )}
                                </div>
                                <div className="space-y-2">
                            {group.fields.map((f, idx) => (
                                <label
                                    key={f.col}
                                    className={`flex items-start gap-3 rounded-lg border p-3 cursor-pointer transition-colors ${
                                        f.low ? 'border-amber-300 bg-amber-50' : 'border-neutral-200 bg-neutral-50'
                                    }`}
                                >
                                    <input
                                        type="checkbox"
                                        checked={f.checked}
                                        onChange={() => toggleFineField(gi, idx)}
                                        className="mt-0.5 h-4 w-4 accent-primary flex-shrink-0"
                                    />
                                    <div className="flex-1 min-w-0">
                                        <div className="flex items-center gap-2 flex-wrap">
                                            <span className="text-xs sm:text-sm font-semibold text-neutral-800">{f.label}</span>
                                            {f.low ? (
                                                <span className="text-xs font-bold text-amber-700 bg-amber-200 rounded-lg px-1.5 py-0.5">
                                                    Rever{f.confidence != null ? ` · ${Math.round(f.confidence * 100)}%` : ''}
                                                </span>
                                            ) : (
                                                <span className="text-xs font-bold text-success bg-green-100 rounded-lg px-1.5 py-0.5">
                                                    {f.confidence != null ? `${Math.round(f.confidence * 100)}%` : 'OK'}
                                                </span>
                                            )}
                                        </div>
                                        <div className="text-xs text-neutral-700 mt-1">
                                            <span className="text-neutral-800 font-medium">{f.proposed}</span>
                                            {f.current ? (
                                                <span className="text-neutral-600"> (atual: {f.current})</span>
                                            ) : null}
                                        </div>
                                        {f.conflict && (
                                            <p className="mt-1 text-xs text-amber-700">
                                                A FINE indica {f.conflict.fine}; o pedido tem {f.conflict.process} — fica o do pedido.
                                                Assinale este campo só se a FINE é que está certa.
                                            </p>
                                        )}
                                        {f.review?.map((reason, ri) => (
                                            <p key={ri} className="mt-1 text-xs text-amber-700">{reason}. Confirme com a FINE.</p>
                                        ))}
                                        {f.notes?.map((note, ni) => (
                                            <p key={`n${ni}`} className="mt-1 text-xs text-neutral-600">{note.endsWith('.') ? note : `${note}.`}</p>
                                        ))}
                                    </div>
                                </label>
                            ))}
                                </div>
                            </div>
                            ))}
                        </div>

                        <div className="flex justify-end gap-3">
                            <Button variant="secondary"
                                onClick={closeFineReview}
                                disabled={fineSubmitting}

                            >
                                Cancelar
                            </Button>
                            <Button
                                onClick={applyFineReview}
                                disabled={fineSubmitting || !fineReview.bankName || fineChoiceMissing(fineReview)}
                                title={!fineReview.bankName
                                    ? 'Escolha primeiro o banco desta FINE'
                                    : (fineChoiceMissing(fineReview) ? 'Escolha substituir a FINE existente ou criar um novo cenário de comparação' : undefined)}
                                variant="primary" size="md"
                            >
                                {fineSubmitting ? (<><FaSpinner className="animate-spin" /> A submeter…</>) : 'Aplicar e submeter FINE'}
                            </Button>
                        </div>
                    </div>
            )}
            </Modal>
        </div>
    );
}

// Details Card Component
// The list lives in @/lib/financingTypes — one source shared with the public
// form and both emission wizards, so a label can never drift from its stored
// value again. Must stay in step with the Rule::in of
// ProcessManagementController::updateFundingDetails: the card re-submits the
// stored type on every save, so a type missing there blocks the whole card.

export function DetailsCard({ details, onEdit, proposalId, canEdit = false, canEditAcquisition = false, docsRequest = {}, typeChangeHistory = [], currentStage = null, typeLockedReason = null }) {
    const [isEditing, setIsEditing] = useState(false);
    const [isSaving, setIsSaving] = useState(false);
    const [collapsed, setCollapsed] = useCollapseMemory('details');
    const [resendModalOpen, setResendModalOpen] = useState(false);
    const [isResending, setIsResending] = useState(false);
    const [historyExpanded, setHistoryExpanded] = useState(false);
    // The financing type as it was BEFORE this save — captured so the resend
    // history note records the real previous value (Inertia refreshes props on
    // save success, so `details.financingType` is already the new value by the
    // time the modal's resend fires).
    const [prevTypeForResend, setPrevTypeForResend] = useState("");
    const [formData, setFormData] = useState({
        financingType: details.financingType || "",
        notes: details.notes || "",
        downPayment: details.downPayment || "",
        loanCapital: details.loanCapital || "",
        acquisitionValue: details.acquisitionValue || "",
        companyName: details.companyName || "",
        companyNif: details.companyNif || "",
        companyEmail: details.companyEmail || "",
    });

    // LF-1494: a company type is chosen on creation and never switched; the
    // company is edited here, on the same card, by the credit-management roles
    // only (others receive masked values and must not send them back).
    const isCompany = isCompanyFinancingType(details.financingType);
    const companyPayload = () => (isCompany && canEditAcquisition ? {
        company_name: formData.companyName,
        company_nif: formData.companyNif,
        company_email: formData.companyEmail,
    } : {});
    const typeOptions = financingTypesFor({ current: details.financingType })
        .filter((t) => !!t.company === isCompany);

    // Whether the client had already submitted (or had docs approved) for the
    // previous type — drives the reinforced modal copy and the reopen behaviour.
    const docsAlreadySubmitted = !!(docsRequest?.submitted_at_formatted || docsRequest?.approved_at_formatted);

    // Legacy process in the docs phase but without the online docs-request system
    // (no token). Here a type change can't auto-resend — staff must contact the
    // client manually. We surface a note while editing so it's not a surprise.
    const isLegacyDocsNoResend = currentStage === 'Documentos requisitados' && !docsRequest?.has_token;

    const handleEdit = () => {
        setIsEditing(true);
    };

    // Format numbers to max 2 decimal places (shared by save and revert).
    const formatToTwoDecimals = (value) => {
        if (!value) return null;
        const num = parseFloat(value.toString().replace(/\s/g, '').replace(',', '.'));
        if (isNaN(num)) return null;
        return Math.round(num * 100) / 100;
    };

    // Confirm: reopen + resend the documents request with the new type's list.
    const handleResendForTypeChange = () => {
        if (!proposalId) return;
        setIsResending(true);
        router.post(route('process.docs-request.resend-type-change', { proposalId }), {
            old_financing_type: prevTypeForResend,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setResendModalOpen(false);
                handleToast({ message: 'Pedido de documentos reenviado ao cliente.', type: 'success' });
            },
            onError: (errors) => {
                const firstError = Object.values(errors)[0];
                handleToast({
                    type: 'error',
                    message: 'Não foi possível reenviar',
                    description: firstError || 'Tente novamente.',
                });
            },
            onFinish: () => setIsResending(false),
        });
    };

    // Cancel: revert ONLY the financing_type to its previous value, so the
    // change is never left half-done (type changed but client not re-notified).
    // Either we change the type AND resend, or nothing changes at all.
    const handleCancelTypeChange = () => {
        // No previous type to revert to (legacy/first-time) — just close; keeping
        // the new type is correct since a type is mandatory anyway.
        if (!proposalId || !prevTypeForResend) {
            setResendModalOpen(false);
            return;
        }
        setIsResending(true);
        router.patch(route('process.update-funding-details', { id: proposalId }), {
            financing_type: prevTypeForResend,
            notes: formData.notes,
            down_payment: formatToTwoDecimals(formData.downPayment),
            loan_capital: formatToTwoDecimals(formData.loanCapital),
            acquisition_value: formatToTwoDecimals(formData.acquisitionValue),
            ...companyPayload(),
            log_type_change: false, // a revert/cancel is never logged
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setResendModalOpen(false);
                setFormData((f) => ({ ...f, financingType: prevTypeForResend }));
                handleToast({ message: 'Alteração do tipo cancelada', type: 'success' });
            },
            onError: () => {
                handleToast({ type: 'error', message: 'Não foi possível cancelar a alteração do tipo' });
            },
            onFinish: () => setIsResending(false),
        });
    };

    const handleSave = async () => {
        if (!proposalId) return;

        // Financing type is mandatory — there must always be a type so the
        // documents request targets the correct list.
        if (!formData.financingType) {
            handleToast({
                type: 'error',
                message: 'Tipo de financiamento obrigatório',
                description: 'Selecione um tipo de financiamento antes de guardar.',
            });
            return;
        }

        setIsSaving(true);
        // Capture the previous type before the save refreshes the props.
        const previousType = details.financingType || "";
        const typeChanged = previousType !== (formData.financingType || "");
        const willPromptResend = typeChanged && docsRequest?.has_token && docsRequest?.rgpd_accepted;
        try {
            await router.patch(route('process.update-funding-details', { id: proposalId }), {
                financing_type: formData.financingType,
                notes: formData.notes,
                down_payment: formatToTwoDecimals(formData.downPayment),
                loan_capital: formatToTwoDecimals(formData.loanCapital),
                acquisition_value: formatToTwoDecimals(formData.acquisitionValue),
                ...companyPayload(),
                // Log the change now only if it's final (no resend modal will follow,
                // which would log its own entry).
                log_type_change: typeChanged && !willPromptResend,
            }, {
                preserveScroll: true,
                onSuccess: () => {
                    setIsEditing(false);
                    handleToast({ message: 'Detalhes guardados', type: 'success' });
                    // Only prompt to resend when the documents request already
                    // went out AND RGPD is currently accepted by all holders.
                    // Before acceptance (or if consent was withdrawn) we never
                    // resend/advance — the correct list is sent automatically
                    // when the client (re)accepts RGPD, reading the current type.
                    if (willPromptResend) {
                        setPrevTypeForResend(previousType);
                        setResendModalOpen(true);
                    }
                },
                onError: (errors) => {
                    const firstError = Object.values(errors)[0];
                    handleToast({
                        type: 'error',
                        message: 'Não foi possível guardar',
                        description: firstError || 'Verifique os dados introduzidos e tente novamente.',
                    });
                },
                onFinish: () => {
                    setIsSaving(false);
                }
            });
        } catch (error) {
            handleToast({
                type: 'error',
                message: 'Não foi possível guardar',
                description: 'Ocorreu um erro inesperado. Tente novamente.',
            });
            setIsSaving(false);
        }
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm relative">
            <div className="flex justify-between items-center mb-6">
                <h2 className="text-xl font-bold text-neutral-900">Detalhes</h2>
                <div className="flex items-center gap-2">
                    {canEdit && (
                        <Button
                            onClick={isEditing ? handleSave : handleEdit}
                            disabled={isSaving}
                            variant="primary" size="md"
                        >
                            {isSaving ? "A guardar..." : (isEditing ? "Guardar" : "Editar")}
                        </Button>
                    )}
                    <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}>
                        <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                    </button>
                </div>
            </div>

            <div className={`space-y-4 ${collapsed ? 'hidden' : ''}`}>
                <div>
                    <label className="block text-sm font-bold text-neutral-700 mb-2">
                        Tipo de Financiamento
                    </label>
                    {isEditing && (
                        <select
                            value={formData.financingType}
                            onChange={(e) => setFormData({ ...formData, financingType: e.target.value })}
                            required
                            disabled={!!typeLockedReason || isCompany}
                            title={typeLockedReason || undefined}
                            className={cn(fieldClass(), "w-full")}
                        >
                            <option value="" disabled>Selecione o tipo de financiamento</option>
                            {typeOptions.map((t) => (
                                <option key={t.value} value={t.value}>{t.label}</option>
                            ))}
                        </select>
                    )}
                    {/* LF-100475: sem o direito de etapa o tipo não muda depois da
                        documentação submetida (o servidor também recusa). */}
                    {isEditing && typeLockedReason && (
                        <p className="mt-2 text-xs text-neutral-700">{typeLockedReason}</p>
                    )}
                    {isEditing && isCompany && !typeLockedReason && (
                        <p className="mt-2 text-xs text-gray-600">
                            O tipo de um crédito a empresa é escolhido ao criar o processo e não pode ser trocado.
                        </p>
                    )}
                    {isEditing && isLegacyDocsNoResend && (
                        <p className="mt-2 text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                            ⚠️ Processo anterior ao pedido de documentos online. Ao alterar o tipo, o pedido
                            de documentos <strong>não é reenviado automaticamente</strong> — contacte o cliente
                            para atualizar a documentação.
                        </p>
                    )}
                    {!isEditing && (
                        <div className="w-full px-4 py-2 bg-neutral-100 rounded-lg text-neutral-700 min-h-[38px] flex items-center">
                            {financingTypeLabel(details.financingType) || '\u00A0'}
                        </div>
                    )}
                </div>

                {isCompany && (
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                        {[
                            { key: 'companyName', label: 'Empresa', type: 'text' },
                            { key: 'companyNif', label: 'NIF da empresa', type: 'text', inputMode: 'numeric', maxLength: 9 },
                            { key: 'companyEmail', label: 'Email da empresa', type: 'email' },
                        ].map(({ key, label, ...input }) => (
                            <div key={key} className="min-w-0">
                                <label htmlFor={`details-${key}`} className="block text-sm font-bold text-gray-700 mb-2">
                                    {label}
                                </label>
                                {isEditing && canEditAcquisition ? (
                                    <input
                                        id={`details-${key}`}
                                        {...input}
                                        value={formData[key]}
                                        onChange={(e) => setFormData({
                                            ...formData,
                                            [key]: key === 'companyNif' ? e.target.value.replace(/\D/g, '').slice(0, 9) : e.target.value,
                                        })}
                                        className="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary"
                                    />
                                ) : (
                                    <div className={`w-full px-4 py-2 bg-gray-100 rounded-lg text-gray-700 min-h-[38px] flex items-center ${key === 'companyEmail' ? 'break-all' : 'break-words'}`}>
                                        {details[key] || '\u00A0'}
                                    </div>
                                )}
                            </div>
                        ))}
                    </div>
                )}

                <div>
                    <label className="block text-sm font-bold text-neutral-700 mb-2">
                        Notas sobre o processo
                    </label>
                    {isEditing ? (
                        <textarea
                            value={formData.notes}
                            onChange={(e) => setFormData({ ...formData, notes: e.target.value })}
                            rows={4}
                            className={cn(fieldClass({ multiline: true }), "w-full")}
                        />
                    ) : (
                        <div className="w-full px-4 py-2 bg-neutral-100 rounded-lg text-neutral-700 min-h-[100px] flex items-start">
                            {details.notes || '\u00A0'}
                        </div>
                    )}
                </div>

                <div className="mb-4">
                    <label className="block text-sm font-bold text-neutral-700 mb-2">
                        Valor de Aquisição
                    </label>
                    {isEditing && canEditAcquisition ? (
                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            value={formData.acquisitionValue}
                            onChange={(e) => {
                                let value = e.target.value;
                                if (value.includes('.')) {
                                    const parts = value.split('.');
                                    if (parts[1] && parts[1].length > 2) {
                                        value = parts[0] + '.' + parts[1].substring(0, 2);
                                    }
                                }
                                setFormData({ ...formData, acquisitionValue: value });
                            }}
                            className={cn(fieldClass(), "w-full")}
                        />
                    ) : (
                        <div className="w-full px-4 py-2 bg-neutral-100 rounded-lg text-neutral-700 min-h-[38px] flex items-center">
                            {formatEuros(details.acquisitionValue, '\u00A0')}
                        </div>
                    )}
                    {isEditing && !canEditAcquisition && (
                        <p className="text-xs text-neutral-600 mt-1">Só editável pela Gestão de Crédito.</p>
                    )}
                    {details.acquisitionValueSubmitted && (
                        <p className="text-xs text-neutral-600 mt-1">
                            Submetido pelo consultor: {formatEuros(details.acquisitionValueSubmitted)}
                        </p>
                    )}
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label className="block text-sm font-bold text-neutral-700 mb-2">
                            Valor de Entrada
                        </label>
                        {isEditing ? (
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                value={formData.downPayment}
                                onChange={(e) => {
                                    let value = e.target.value;
                                    // Limit to 2 decimal places
                                    if (value.includes('.')) {
                                        const parts = value.split('.');
                                        if (parts[1] && parts[1].length > 2) {
                                            value = parts[0] + '.' + parts[1].substring(0, 2);
                                        }
                                    }
                                    setFormData({ ...formData, downPayment: value });
                                }}
                                className={cn(fieldClass(), "w-full")}
                            />
                        ) : (
                        <div className="w-full px-4 py-2 bg-neutral-100 rounded-lg text-neutral-700 min-h-[38px] flex items-center">
                            {formatEuros(details.downPayment, '\u00A0')}
                        </div>
                        )}
                    </div>

                    <div>
                        <label className="block text-sm font-bold text-neutral-700 mb-2">
                            Capital de Empréstimo
                        </label>
                        {isEditing ? (
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                value={formData.loanCapital}
                                onChange={(e) => {
                                    let value = e.target.value;
                                    // Limit to 2 decimal places
                                    if (value.includes('.')) {
                                        const parts = value.split('.');
                                        if (parts[1] && parts[1].length > 2) {
                                            value = parts[0] + '.' + parts[1].substring(0, 2);
                                        }
                                    }
                                    setFormData({ ...formData, loanCapital: value });
                                }}
                                className={cn(fieldClass(), "w-full")}
                            />
                        ) : (
                            <div className="w-full px-4 py-2 bg-neutral-100 rounded-lg text-neutral-700 min-h-[38px] flex items-center">
                                {formatEuros(details.loanCapital, '\u00A0')}
                            </div>
                        )}
                    </div>
                </div>
            </div>

            {/* History of financing-type changes — kept on the process page so
                there's always a record of when/who changed the type. Collapsed by
                default; only shown when there's at least one change. */}
            {typeChangeHistory.length > 0 && (
                <div className="mt-6 pt-4 border-t border-neutral-100">
                    <button
                        type="button"
                        onClick={() => setHistoryExpanded((v) => !v)}
                        aria-expanded={historyExpanded}
                        className="w-full flex items-center justify-between text-left text-sm font-bold text-neutral-700 hover:text-neutral-900"
                    >
                        <span>Histórico de alterações ({typeChangeHistory.length})</span>
                        <FaChevronDown className={`w-3 h-3 text-neutral-600 transition-transform ${historyExpanded ? 'rotate-180' : ''}`} />
                    </button>
                    {historyExpanded && (
                        <ul className="space-y-2 mt-3">
                            {typeChangeHistory.map((h, i) => (
                                <li key={i} className="text-sm text-neutral-700 flex flex-col sm:flex-row sm:items-center sm:gap-2">
                                    <span className="text-xs text-neutral-600 whitespace-nowrap">
                                        {h.at_formatted}{h.by_name ? ` · ${h.by_name}` : ''}
                                    </span>
                                    <span className="text-neutral-800">
                                        {h.label && <span className="text-xs font-semibold text-neutral-600 mr-1">{h.label}:</span>}
                                        {(h.from || '—')} <span className="text-neutral-600">→</span> <strong>{h.to || '—'}</strong>
                                        {h.resent && (
                                            <span className="ml-2 text-xs text-neutral-600">(documentos reenviados)</span>
                                        )}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}

            {/* Confirm resending the docs request after a financing-type change.
                Mandatory outcome: either change the type AND resend, or cancel and
                revert the type — never leave it half-done. Backdrop click does not
                dismiss (must choose). */}
            {/* closeable={false}: nem o Esc nem o clique fora fecham — é preciso
                escolher uma das duas saídas. */}
            <Modal
                show={resendModalOpen}
                closeable={false}
                maxWidth="lg"
                labelledBy="type-change-resend-title"
            >
                    <div className="p-6 sm:p-8">
                        <h2 id="type-change-resend-title" className="text-xl font-bold text-neutral-900 mb-2">Tipo de financiamento alterado</h2>
                        <p className="text-sm text-neutral-700 mb-4">
                            {docsAlreadySubmitted ? (
                                <>O cliente já tinha submetido documentos para o tipo anterior. Ao confirmar,
                                o pedido será <strong>reaberto</strong> e reenviado, e o cliente terá de submeter a
                                lista de documentos atualizada para o novo tipo. Se cancelar, o tipo volta ao valor
                                anterior e nada muda.</>
                            ) : (
                                <>O pedido de documentos já tinha sido enviado ao cliente com a lista do tipo
                                anterior. Ao confirmar, é reenviado com a <strong>lista atualizada</strong> para o
                                novo tipo. Se cancelar, o tipo volta ao valor anterior e nada muda.</>
                            )}
                        </p>
                        <div className="flex justify-end gap-2 mt-4">
                            <Button variant="secondary"
                                type="button"
                                onClick={handleCancelTypeChange}
                                disabled={isResending}

                            >
                                Cancelar
                            </Button>
                            <Button
                                type="button"
                                onClick={handleResendForTypeChange}
                                disabled={isResending}
                                variant="primary" size="md"
                            >
                                {isResending ? 'A processar…' : 'Confirmar e reenviar'}
                            </Button>
                        </div>
                    </div>
            </Modal>
        </div>
    );
}

// Registry of every email sent for this process (requests, reminders,
// rejections, approvals — client-facing and internal). Fed by the
// proposal_email_logs ledger; newest first.
function EmailLogCard({ logs = [] }) {
    const [expanded, setExpanded] = useState(false);
    const [collapsed, setCollapsed] = useCollapseMemory('email-log');
    const visibleLogs = expanded ? logs : logs.slice(0, 5);

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            <div className="flex items-center justify-between mb-4">
                <h2 className="text-xl font-bold text-neutral-900">Emails enviados</h2>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>
            {!collapsed && (logs.length === 0 ? (
                <p className="text-sm text-neutral-600">
                    Ainda não foi registado o envio de emails neste processo. (O registo abrange apenas emails enviados após a ativação desta funcionalidade.)
                </p>
            ) : (
                <>
                    <div className="space-y-2">
                        {visibleLogs.map((log) => (
                            <div key={log.id} className={`flex flex-col sm:flex-row sm:items-start gap-1 sm:gap-3 rounded-lg px-3 py-2 ${
                                log.failed ? 'bg-red-50 border border-red-200' : 'bg-neutral-50'
                            }`}>
                                <span className="text-xs text-neutral-600 whitespace-nowrap sm:w-28">{log.sent_at_formatted}</span>
                                <div className="flex-1 min-w-0">
                                    <p className="text-sm font-semibold text-neutral-800 truncate">{log.type_name}</p>
                                    {/* Qual foi o email, não só de que tipo era
                                        (LF-1085) — é este registo que a Mida lê
                                        para saber o que já foi comunicado. */}
                                    {log.subject && (
                                        <p className="text-xs font-medium text-neutral-700 truncate" title={log.subject}>{log.subject}</p>
                                    )}
                                    {/* O mesmo leitor da Comunicação com os Bancos
                                        (LF-100174): o resumo tem agora até 1000
                                        caracteres com parágrafos, e um line-clamp-2
                                        só os mostrava no tooltip do rato. */}
                                    <MessagePreview text={log.body_preview} className="text-xs text-neutral-600" />
                                    <p className="text-xs text-neutral-600 truncate">
                                        Para: {log.recipient_name ? `${log.recipient_name} — ` : ''}{log.recipient_email}
                                    </p>
                                    {/* Porque é que NÃO saiu — mensagem do relay,
                                        endereço inválido, ou o tipo desligado nas
                                        Definições de Email. Um "Falhou" sem motivo
                                        obriga a GC a adivinhar; com o motivo ela
                                        sabe se corrige o email do titular, se liga
                                        ao cliente, ou se é configuração. */}
                                    {log.failed && log.error && (
                                        <p className="text-xs font-medium text-danger break-words" title={log.error}>
                                            Não foi enviado: {log.error}
                                            {log.attempts > 1 ? ` (${log.attempts} tentativas)` : ''}
                                        </p>
                                    )}
                                    {/* LF-1146 — no relatório ao cliente, qual
                                        simulação de seguro seguiu: a que a GC
                                        carregou (Real Vida) ou a que geramos a
                                        partir do mapa. Sem isto dois envios do
                                        mesmo processo liam-se igual. */}
                                    {log.insurance_attachment && log.insurance_attachment !== 'none' && (
                                        <p className="text-xs text-neutral-600 truncate"
                                            title={log.insurance_attachment_name || undefined}>
                                            Simulação de seguro: {log.insurance_attachment === 'uploaded'
                                                ? `ficheiro carregado pela Gestora de Crédito${log.insurance_attachment_name ? ` (${log.insurance_attachment_name})` : ''}`
                                                : 'gerada pelo sistema a partir do mapa'}
                                        </p>
                                    )}
                                    {log.insurance_attachment === 'none' && (
                                        <p className="text-xs text-neutral-600 truncate">Sem simulação de seguro em anexo.</p>
                                    )}
                                </div>
                                {/* Um envio que não saiu (LF-1118) não pode
                                    ler-se como mais um email enviado. */}
                                {log.failed && (
                                    <span className="text-xs font-bold px-2 py-1 rounded-full whitespace-nowrap bg-red-100 text-danger">
                                        Falhou
                                    </span>
                                )}
                                {/* Um lembrete disparado pela equipa não tem
                                    calendário, por isso só sai o dia. */}
                                {(log.is_manual || log.reminder_day != null) && (
                                    <span className={`text-xs font-bold px-2 py-1 rounded-full whitespace-nowrap ${
                                        log.is_manual ? 'bg-blue-100 text-blue-700'
                                            : log.is_final_day ? 'bg-red-100 text-danger'
                                            : 'bg-amber-100 text-amber-700'
                                    }`}>
                                        {log.is_manual
                                            ? 'Manual'
                                            : log.is_final_day
                                                ? 'Último dia'
                                                : `Dia ${log.reminder_day}${log.days_left != null ? ` · faltam ${log.days_left} ${log.days_left === 1 ? 'dia' : 'dias'}` : ''}`}
                                    </span>
                                )}
                            </div>
                        ))}
                    </div>
                    {logs.length > 5 && (
                        <button
                            type="button"
                            onClick={() => setExpanded((v) => !v)}
                            className="mt-3 text-sm font-semibold text-neutral-800 hover:underline"
                        >
                            {expanded ? 'Mostrar menos' : `Mostrar todos (${logs.length})`}
                        </button>
                    )}
                </>
            ))}
        </div>
    );
}

// "Conversa WhatsApp" — the two-way thread of the process (LF-152 Phase 2):
// outbound sends carry a per-message delivery/read status reconciled from
// Meta's status webhooks; inbound client replies arrive via the webhook and
// render on the left, chat-style. The reply box only accepts free text inside
// Meta's 24h customer-service window (anchored on the client's last message) —
// outside it, only pre-approved templates are allowed, and the hint says so.
const WHATSAPP_STATUS_STYLES = {
    queued:    { label: 'Em fila',   className: 'bg-neutral-100 text-neutral-700' },
    sent:      { label: 'Enviado',   className: 'bg-blue-100 text-blue-700' },
    delivered: { label: 'Entregue',  className: 'bg-emerald-100 text-success' },
    read:      { label: 'Lido',      className: 'bg-green-100 text-success' },
    failed:    { label: 'Falhou',    className: 'bg-red-100 text-danger' },
    not_sent_test: { label: 'Não enviado (ambiente de testes)', className: 'bg-amber-100 text-amber-700' },
};

// Hints for every reply_state except 'ok' (server-computed; the server is the
// gate — this is only the explanation shown instead of the reply box).
function whatsappReplyHint(meta, nouns = holderNounsFor(null)) {
    switch (meta?.reply_state) {
        case 'disabled':
            return 'O envio por WhatsApp está desligado nas Definições de Email.';
        case 'not_configured':
            return 'A integração WhatsApp está ativa mas ainda faltam as credenciais Meta.';
        // Nenhum destes textos nomeia modelos. A lista que aqui estava — oito
        // identificadores Meta, iguais em todos os processos — respondia a "que
        // modelos estão aprovados?", uma pergunta de integração, e não à que a
        // gestora tem à frente: "não posso escrever ao cliente, e agora?".
        //
        // Não havia sequer como agir sobre ela: a única rota de envio manual é
        // a resposta em texto livre, e um modelo nunca se dispara daqui. Traduzir
        // os keys para português deixava a lista legível e na mesma inútil.
        case 'no_conversation':
            return `O cliente ainda não escreveu neste processo. Só é possível escrever-lhe texto livre nas 24 horas seguintes a uma mensagem dele — é uma regra da Meta, não uma definição nossa. As mensagens automáticas do processo continuam a sair normalmente; para falar com ele agora, usa o email ou o telefone no cartão do ${nouns.one}.`;
        case 'window_closed':
            return `A janela de 24 horas fechou${meta?.window_expires_at_formatted ? ` (terminou a ${meta.window_expires_at_formatted})` : ''} e só reabre quando o cliente voltar a escrever. As mensagens automáticas do processo continuam a sair normalmente; para falar com ele agora, usa o email ou o telefone no cartão do ${nouns.one}.`;
        // Escreveu o 2.º titular, e só ele. O canal fala com o 1.º titular, por
        // isso não há para onde responder aqui — mas a mensagem está no fio e
        // tem de ser respondida por alguma via.
        case 'second_holder_only':
            return `Quem escreveu foi o ${nouns.second}. O WhatsApp do processo é o do ${nouns.first}, por isso a resposta não pode sair por aqui — responde-lhe por email ou telefone, pelo cartão do ${nouns.one}.`;
        case 'no_opt_in':
            return `O cliente ainda não autorizou o WhatsApp, por isso não é possível responder-lhe aqui. Pode autorizar ao assinar o RGPD; se te deu autorização por outra via, regista-a no cartão do ${nouns.one}.`;
        // A conversa foi aberta por um número que não é o contacto atual do
        // titular — ou o contacto foi corrigido depois de o cliente escrever,
        // ou a mensagem nunca foi do cliente. Responder por ali mandaria os
        // dados do processo para o telemóvel errado.
        case 'phone_mismatch':
            return `O número que iniciou esta conversa não corresponde ao telefone do ${nouns.one} no processo, por isso a resposta está bloqueada — para não responder à pessoa errada. Confirma o contacto no cartão do ${nouns.one}.`;
        default:
            return null;
    }
}

// O aviso «este número está noutro processo» da conversa WhatsApp, para a
// timeline única (LF-100452): a mesma frase e a mesma razão do WhatsAppLogCard.
function WhatsAppSamePhoneNotice({ meta = null }) {
    const others = meta?.other_processes_same_phone || [];
    if (others.length === 0) return null;
    return (
        <div className="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
            <span className="font-bold">Este número está noutro{others.length > 1 ? "s" : ""} processo{others.length > 1 ? "s" : ""} em curso.</span>{" "}
            Confirma de qual o cliente está a falar antes de responder:{" "}
            {others.map((p, i) => (
                <span key={p.id}>
                    {i > 0 && ", "}
                    <a href={creditRoute("process.detail", { processId: p.key || p.id })} className="font-bold underline underline-offset-2">{p.number}</a>{" "}
                    ({p.stage})
                </span>
            ))}
            .
        </div>
    );
}

// Read-only thread. Writing to the client lives in "Notas sobre o processo"
// (LF-152): the recipient and the delivery channel are chosen together there,
// next to Email and Site, instead of in a second composer hidden inside this
// panel. What stays here is the explanation of WHY the channel is unavailable,
// which is the question this panel can answer and the notes card cannot.
function WhatsAppLogCard({ logs = [], meta = null, proposalId = null, userId = null, saveCategoryOptions = [], holderOptions = [] }) {
    const holderNouns = useHolderNouns();
    const [expanded, setExpanded] = useState(false);
    // LF-1477: painel minimizável; preferência por utilizador (todos os processos).
    const [panelCollapsed, setPanelCollapsed] = useState(() => loadCollapsed(typeof window !== 'undefined' ? window.localStorage : null, userId, logs.length));
    const seenIds = useRef(new Set(logs.map((l) => l.id)));
    useEffect(() => { if (!panelCollapsed) seenIds.current = new Set(logs.map((l) => l.id)); }, [panelCollapsed, logs]);
    const unseen = panelCollapsed ? unseenInbound(logs, seenIds.current) : 0;
    const togglePanel = () => {
        const next = !panelCollapsed;
        setPanelCollapsed(next);
        saveCollapsed(typeof window !== 'undefined' ? window.localStorage : null, userId, next);
    };
    const countLabel = `${logs.length} ${logs.length === 1 ? 'mensagem' : 'mensagens'}`;
    // Thread is oldest→newest; when collapsed show the most recent 10.
    const visibleLogs = expanded ? logs : logs.slice(-10);
    const hint = whatsappReplyHint(meta, holderNouns);

    // LF-1462: o sino liga a #conversa-whatsapp — a conversa fica bem abaixo do
    // topo do processo. Só ao montar, e só se o endereço pedir este painel.
    useEffect(() => {
        if (typeof window === 'undefined' || window.location.hash !== '#conversa-whatsapp') return;
        const el = document.getElementById('conversa-whatsapp');
        if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }, []);

    return (
        <div id="conversa-whatsapp" className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            <div className={`flex items-center justify-between gap-2 ${panelCollapsed ? '' : 'mb-4'}`}>
                <h2 className="text-xl font-bold text-neutral-900">
                    Conversa WhatsApp
                    {logs.length > 0 && (
                        <span className="ml-2 text-xs font-normal text-gray-500">
                            {panelCollapsed && logs[logs.length - 1]?.sent_at_formatted ? `${logs[logs.length - 1].sent_at_formatted} · ` : ''}{countLabel}
                        </span>
                    )}
                    {unseen > 0 && (
                        <span className="ml-2 rounded-full bg-emerald-600 px-2 py-0.5 text-[11px] font-bold text-white" data-testid="whatsapp-unseen">
                            {unseen} {unseen === 1 ? 'nova' : 'novas'}
                        </span>
                    )}
                </h2>
                <button type="button" onClick={togglePanel} className="text-accent p-1" title={panelCollapsed ? 'Expandir' : 'Recolher'} aria-expanded={!panelCollapsed} aria-controls="conversa-whatsapp-corpo">
                    <FaChevronDown className={`transition-transform ${panelCollapsed ? '-rotate-90' : ''}`} />
                </button>
            </div>
            <div id="conversa-whatsapp-corpo" hidden={panelCollapsed}>

            {/* O mesmo número em mais do que um processo aberto — o cliente que
                volta para um segundo crédito, ou um casal com um telemóvel. A
                mensagem foi atribuída a UM deles (pela mensagem que o cliente
                citou, se citou; pelo processo aberto mais recente, se não), e
                até aqui nada no ecrã dizia que tinha havido escolha. Quem lê a
                conversa é quem consegue perceber de que processo se trata. */}
            {meta?.other_processes_same_phone?.length > 0 && (
                <div className="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                    <span className="font-bold">Este número está noutro{meta.other_processes_same_phone.length > 1 ? "s" : ""} processo{meta.other_processes_same_phone.length > 1 ? "s" : ""} em curso.</span>{" "}
                    Confirma de qual o cliente está a falar antes de responder:{" "}
                    {meta.other_processes_same_phone.map((p, i) => (
                        <span key={p.id}>
                            {i > 0 && ", "}
                            <a href={creditRoute("process.detail", { processId: p.key || p.id })} className="font-bold underline underline-offset-2">
                                {p.number}
                            </a>{" "}
                            ({p.stage})
                        </span>
                    ))}
                    .
                </div>
            )}
            {logs.length === 0 ? (
                <p className="text-sm text-neutral-600">
                    Ainda não há mensagens WhatsApp neste processo. (Requer a integração ativa e o consentimento do cliente.)
                </p>
            ) : (
                <>
                    {logs.length > 10 && (
                        <button
                            type="button"
                            onClick={() => setExpanded((v) => !v)}
                            className="mb-3 text-sm font-semibold text-neutral-800 hover:underline"
                        >
                            {expanded ? 'Mostrar menos' : `Mostrar conversa completa (${logs.length})`}
                        </button>
                    )}
                    <div className="space-y-2">
                        {visibleLogs.map((log) => {
                            const isInbound = log.direction === 'inbound';
                            const status = WHATSAPP_STATUS_STYLES[log.status] || WHATSAPP_STATUS_STYLES.queued;
                            // Quem escreveu, não só "o cliente": num processo com
                            // dois titulares ambos podem escrever, e a equipa lê
                            // este fio para decidir o passo seguinte. É também o
                            // que torna legível a regra de resposta — só o 1.º
                            // titular tem canal de WhatsApp.
                            const who = [log.holder_label, log.holder_name].filter(Boolean).join(' · ');
                            const heading = isInbound
                                ? (who || 'Cliente')
                                : (log.type_key === 'manual_reply' ? 'Resposta manual' : log.type_name);
                            return (
                                <div key={log.id} className={`flex ${isInbound ? 'justify-start' : 'justify-end'}`}>
                                    <div className={`max-w-[85%] sm:max-w-[70%] rounded-2xl px-3 py-2 ${isInbound ? 'bg-neutral-100' : 'bg-emerald-50'}`}>
                                        <p className="text-xs font-bold text-neutral-600 mb-0.5">
                                            {heading}
                                            {!isInbound && who && <span className="font-normal"> (para {who})</span>}
                                            <span className="font-normal"> · {log.phone}</span>
                                        </p>
                                        {log.body ? (
                                            <p className="text-sm text-neutral-800 whitespace-pre-wrap break-words">{log.body}</p>
                                        ) : log.media ? null : (
                                            <p className="text-sm text-neutral-600 italic">{isInbound ? 'Mensagem sem texto' : `Modelo: ${log.type_name || log.type_key}`}</p>
                                        )}
                                        {/* O ficheiro da mensagem (LF-100371). */}
                                        <WhatsAppMedia
                                            media={log.media}
                                            messageId={log.id}
                                            proposalId={proposalId}
                                            categoryOptions={saveCategoryOptions}
                                            holderOptions={holderOptions}
                                        />
                                        <p className="text-xs text-neutral-600 mt-1 flex items-center gap-2 justify-end">
                                            <span>{log.sent_at_formatted}</span>
                                            {!isInbound && (
                                                <span className={`font-bold px-1.5 py-0.5 rounded-full ${status.className}`}>
                                                    {status.label}
                                                </span>
                                            )}
                                        </p>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </>
            )}

            {/* The window is open: say so and point to where one writes. */}
            {meta?.reply_state === 'ok' ? (
                <p className="mt-4 border-t border-neutral-100 pt-4 text-xs text-neutral-600">
                    Podes escrever ao cliente em <strong>Notas sobre o processo</strong>, atribuindo
                    a nota ao Cliente e escolhendo a via <strong>WhatsApp</strong>
                    {meta?.can_attach ? ' (com um PDF ou uma imagem em anexo, se quiseres)' : ''}
                    {meta?.window_expires_at_formatted
                        ? ` — a janela de 24 horas está aberta até ${meta.window_expires_at_formatted}.`
                        : '.'}
                </p>
            ) : hint ? (
                <p className="mt-4 border-t border-neutral-100 pt-4 text-xs text-neutral-600">{hint}</p>
            ) : null}
            </div>
        </div>
    );
}

// DEV-ONLY card to simulate "day N" of the RGPD / documents reminder windows.
// Backdates the real anchor timestamps and runs the real scheduled commands
// scoped to this proposal. The backend route 404s in production.
function DevReminderDebugCard({ proposalId }) {
    const [window_, setWindow] = useState('rgpd');
    const [day, setDay] = useState(2);
    const [reset, setReset] = useState(false);
    const [running, setRunning] = useState(false);
    const [output, setOutput] = useState(null);

    const run = async () => {
        if (running) return;
        setRunning(true);
        setOutput(null);
        try {
            const { data } = await axios.post(
                route('process.dev.simulate-reminder-day', { proposalId }),
                { window: window_, day: Number(day), reset }
            );
            setOutput(data.output || 'OK');
            handleToast({ message: `Simulado dia ${day} (${window_ === 'rgpd' ? 'RGPD' : 'documentos'}).`, type: 'success' });
            router.reload({ only: ['proposal'] });
        } catch (e) {
            const msg = e?.response?.data?.message || 'Falha ao simular o dia.';
            setOutput(msg);
            handleToast({ message: msg, type: 'error' });
        } finally {
            setRunning(false);
        }
    };

    return (
        <div className="bg-amber-50 border-2 border-dashed border-amber-400 rounded-2xl p-4 sm:p-6">
            <h2 className="text-xl font-bold text-neutral-900 mb-1">
                🛠️ DEV — Simulador de lembretes
            </h2>
            <p className="text-xs text-amber-700 mb-4">
                Recua a data de envio ({window_ === 'rgpd' ? 'consentimentos RGPD pendentes' : 'pedido de documentos'}) para simular o dia N da janela e corre os comandos reais de lembrete/expiração para este processo. Apenas visível fora de produção.
            </p>
            <div className="flex flex-wrap items-end gap-3">
                <label className="text-xs font-bold text-amber-800">
                    Janela
                    <select
                        value={window_}
                        onChange={(e) => setWindow(e.target.value)}
                        className={cn(fieldClass(), "mt-1 w-full max-w-full")}
                    >
                        <option value="rgpd">RGPD (7 dias — lembretes 2, 4, 6, 7; expira ≥ 8)</option>
                        <option value="docs">Documentos (30 dias a contar do pedido — lembretes 5,10,15,20,25 + 26–30; cancela ≥ 31, incluindo submissões parciais, exceto documentação completa à espera de validação)</option>
                    </select>
                </label>
                <label className="text-xs font-bold text-amber-800">
                    Dia
                    <input
                        type="number"
                        min="0"
                        max="60"
                        value={day}
                        onChange={(e) => setDay(e.target.value)}
                        className={cn(fieldClass(), "mt-1 w-24")}
                    />
                </label>
                <label className="flex items-center gap-2 text-xs font-bold text-amber-800 pb-2">
                    <input
                        type="checkbox"
                        checked={reset}
                        onChange={(e) => setReset(e.target.checked)}
                        className="rounded-none border-amber-300"
                    />
                    Limpar registo de lembretes desta janela (permite repetir dias)
                </label>
                <Button
                    type="button"
                    onClick={run}
                    disabled={running}
                    variant="primary" size="md"
                >
                    {running ? 'A correr…' : 'Simular dia e disparar'}
                </Button>
            </div>
            {output && (
                <pre className="mt-4 text-xs leading-relaxed bg-amber-100 text-amber-900 rounded-lg p-3 whitespace-pre-wrap">{output}</pre>
            )}
        </div>
    );
}

// Gestão dos Bancos Mutuantes (Fase 3): a matrix of the banks' commercial-manager
// details (columns match the Mapa de Simulações), the submitted FINES and the
// client report. Placed right after the Simulation Map. Replaces the former SendToBanksCard (dead code, removed in LF-100178).
const FINE_BANK_SHORT = {
    "caixa geral de depositos": "CGD",
    "banco bpi": "BPI",
    "bpi": "BPI",
    "santander": "SANTANDER",
    "banco santander": "SANTANDER",
    "uci": "UCI",
    "credito agricola": "CA",
    "ca credito agricola": "CA",
    "bankinter": "BANKINTER",
    // Sem estas duas, uma FINE registada como "Novo Banco" normalizava para
    // "NOVO BANCO" e não casava com a coluna "NOVOBANCO" do mapa — a FINE
    // ficava sem coluna, que é exatamente o que este mapa existe para evitar.
    "novobanco": "NOVOBANCO",
    "novo banco": "NOVOBANCO",
};
const bankNorm = (s) => (s || "").toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/\s+/g, " ").trim();
const bankShort = (name) => FINE_BANK_SHORT[bankNorm(name)] || (name || "").toUpperCase();
const BANK_COL_ORDER = ["CGD", "BPI", "SANTANDER", "UCI", "CA", "BANKINTER", "NOVOBANCO"];

// Marca uma célula cujo valor foi definido NESTE processo (override) em vez de
// vir da camada de baixo (padrão da gestora ou predefinição da empresa). Com
// permissão de edição é um botão que repõe o contacto INTEIRO da camada de baixo
// (LF-1102: o contacto vale por inteiro); sem ela, é só a etiqueta.
function GestorOverrideMark({ onReset = null }) {
    const label = "definido neste processo";
    if (!onReset) {
        return <div className="mt-1 text-xs text-accent-ink text-center truncate" title={label}>{label}</div>;
    }
    return (
        <button
            type="button"
            onClick={onReset}
            title="Repor o contacto habitual deste banco (padrão da gestora ou predefinição da empresa)"
            className="mt-1 w-full text-xs text-accent-ink hover:text-accent-ink text-center truncate"
        >
            {label} ✕
        </button>
    );
}

// LF-1102 — origem do contacto resolvido (BankManagerPrecedence::SOURCE_*).
const BANK_CONTACT_SOURCE_LABEL = {
    process: 'definido neste processo',
    gc: 'padrão da gestora',
    company: 'predefinição da empresa',
};

function GestorPill({ value, placeholder, overridden = false }) {
    return (
        <div>
            <div className={`rounded-lg px-3 py-2 text-center text-sm truncate ${value ? "bg-neutral-100 text-neutral-800" : "bg-neutral-100 text-accent-ink"}`} title={value || ""}>
                {value || placeholder}
            </div>
            {overridden && <GestorOverrideMark />}
        </div>
    );
}

// Campo editável do Gestor Responsável (Nome / Email / Contacto). Grava POR
// PROCESSO (proposal_bank_managers) ao sair do campo (blur) — não toca no padrão
// da gestora nem nas predefinições da empresa. O contacto do processo manda por
// inteiro (LF-1102, BankManagerPrecedence); apagar um campo devolve-lhe o valor
// da camada de baixo e o ✕ repõe o contacto todo. Só editável pela gestão de
// crédito; caso contrário mostra o valor em leitura.
function GestorCell({ proposalId, bank, field, placeholder, type = "text", canManage }) {
    const [val, setVal] = useState(bank[field] || "");
    const [saving, setSaving] = useState(false);
    const overridden = !!bank.overrides?.[field];
    useEffect(() => { setVal(bank[field] || ""); }, [bank[field]]);

    if (!canManage) return <GestorPill value={bank[field]} placeholder={placeholder} overridden={overridden} />;

    const persist = (next) => {
        if ((bank[field] || "") === (next || "")) return; // sem alteração
        setSaving(true);
        // Vazio vai como null: '' não passa a regra `email` e deixaria a célula
        // presa ao override antigo.
        router.patch(route('process.update-bank-manager', { id: proposalId }), { bank_name: bank.bank_name, [field]: next || null }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => handleToast({ message: next ? 'Gestor atualizado.' : 'Reposto o valor habitual.', type: 'success' }),
            onError: (e) => handleToast({ message: 'Não foi possível guardar', description: Object.values(e)[0] || 'Tenta novamente.', type: 'error' }),
            onFinish: () => setSaving(false),
        });
    };

    // LF-1102: repõe o contacto inteiro deste banco (os três campos).
    const reset = () => {
        setSaving(true);
        router.patch(route('process.update-bank-manager', { id: proposalId }), { bank_name: bank.bank_name, reset: true }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => handleToast({ message: 'Reposto o contacto habitual deste banco.', type: 'success' }),
            onError: (e) => handleToast({ message: 'Não foi possível repor', description: Object.values(e)[0] || 'Tenta novamente.', type: 'error' }),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <div>
            <input
                type={type}
                value={val}
                onChange={(e) => setVal(e.target.value)}
                onBlur={() => persist(val.trim())}
                placeholder={placeholder}
                disabled={saving}
                className={`w-full rounded-lg px-3 py-2 text-center text-sm text-neutral-800 border-0 focus:ring-2 focus:ring-accent placeholder-accent/60 disabled:opacity-60 ${overridden ? "bg-accent/10 ring-1 ring-accent/30" : "bg-neutral-100"}`}
            />
            {overridden && <GestorOverrideMark onReset={reset} />}
        </div>
    );
}

// LF-1100 — emails em CC deste banco NESTE processo (um ou mais, separados por
// vírgula). Seguem em todos os envios do processo para o banco: documentos,
// envios agendados e lembretes automáticos. Grava ao sair do campo; vazio limpa.
// Não há CC no cadastro do banco, por isso não há valor global a repor.
function BankCcCell({ proposalId, bankName, emails = [], canManage }) {
    const joined = (emails || []).join(", ");
    const [val, setVal] = useState(joined);
    const [saving, setSaving] = useState(false);
    useEffect(() => { setVal(joined); }, [joined]);

    if (!canManage) return <GestorPill value={joined} placeholder="Sem CC" />;

    const persist = (next) => {
        if (normaliseCcInput(next) === normaliseCcInput(joined)) return; // sem alteração
        setSaving(true);
        router.patch(route('process.update-bank-manager-cc', { id: proposalId }), { bank_name: bankName, cc: next || null }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => handleToast({ message: next ? 'CC do banco atualizado.' : 'CC do banco limpo.', type: 'success' }),
            onError: (e) => {
                setVal(joined);
                handleToast({ message: 'Não foi possível guardar o CC', description: Object.values(e)[0] || 'Tenta novamente.', type: 'error' });
            },
            onFinish: () => setSaving(false),
        });
    };

    return (
        <input
            type="text"
            value={val}
            onChange={(e) => setVal(e.target.value)}
            onBlur={() => persist(val.trim())}
            placeholder="email1, email2"
            aria-label={`Emails em CC — ${bankName}`}
            disabled={saving}
            className={`w-full rounded-lg px-3 py-2 text-center text-sm text-neutral-800 border-0 focus:ring-2 focus:ring-accent placeholder-accent/60 disabled:opacity-60 ${joined ? "bg-accent/10 ring-1 ring-accent/30" : "bg-neutral-100"}`}
        />
    );
}

function BanksProcessCard({ proposalId, banks = [], fines = [], clientReport = {}, bankChoice = {}, canManage = false, getMapPdfBlob = null, getActiveScenarioIndex = null, aiEnabled = false, onAnalyzeFine = null, fineAnalyzing = false, getInsurancePdfBlob = null, fineError = null, onRetryFine = null, onDismissFineError = null, flushMapSave = null, orphanedBankNames = [], getSendFineWarnings = null }) {
    const [showReport, setShowReport] = useState(false);
    // LF-1100 — CC por banco deste processo, lido da página (prop processBankCc).
    const bankCc = usePage().props.processBankCc || {};
    // LF-100233 — colunas sem FINE válida à espera de confirmação no «Enviar»
    // (null = diálogo fechado).
    const [sendFineWarnings, setSendFineWarnings] = useState(null);
    // LF-100233 — `excluded_banks` da última geração NESTA sessão; `null` quando
    // o rascunho mostrado veio da base de dados (não se sabe o que excluiu).
    const [draftExcludedBanks, setDraftExcludedBanks] = useState(null);
    const draftFineNotice = simDraftFineNotice(orphanedBankNames, draftExcludedBanks);
    // LF-100211 (R1): com o serviço de IA no limite, a análise pode esperar
    // até ~2 min pela quota — o botão di-lo em vez de um spinner mudo.
    const [fineSlow, setFineSlow] = useState(false);
    useEffect(() => {
        if (!fineAnalyzing) {
            setFineSlow(false);
            return undefined;
        }
        const timer = setTimeout(() => setFineSlow(true), 15000);
        return () => clearTimeout(timer);
    }, [fineAnalyzing]);
    const [body, setBody] = useState(clientReport?.body || "");
    const [busy, setBusy] = useState(false);
    // LF-100091 — Mida escreve o relatório. O rascunho da IA vive numa coluna
    // SEPARADA (ai_draft); nunca sobrescreve o body. A GC lê-o e decide se e o
    // que insere no relatório dela.
    const [aiDraft, setAiDraft] = useState(clientReport?.ai_draft || "");
    const [aiBusy, setAiBusy] = useState(false);
    // Revisão L-18: o rascunho espera pelo 429 como a FINE (até ~2 min) — o
    // botão di-lo em vez de um «A gerar…» mudo.
    const [aiSlow, setAiSlow] = useState(false);
    useEffect(() => {
        if (!aiBusy) {
            setAiSlow(false);
            return undefined;
        }
        const timer = setTimeout(() => setAiSlow(true), 15000);
        return () => clearTimeout(timer);
    }, [aiBusy]);
    const [aiError, setAiError] = useState("");
    // Revisão C-5: depois de um «Gerar de novo» rejeitado, o rascunho que fica
    // à vista é o ANTERIOR — marcado, para a GC não o inserir a julgar que é novo.
    const [aiDraftIsPrevious, setAiDraftIsPrevious] = useState(false);
    const [uploading, setUploading] = useState(false);
    const [collapsed, setCollapsed] = useCollapseMemory('banks-process');
    // FINE escolhida no picker, à espera que a GC diga a que banco pertence.
    const [pendingFine, setPendingFine] = useState(null);
    const [pendingFineBankId, setPendingFineBankId] = useState('');
    // LF-100181 — o cenário da FINE carregada à mão (o caminho sem extração).
    const [pendingFineScenario, setPendingFineScenario] = useState('');
    // LF-100380 — the replace / new-scenario choice when that bank already has a
    // FINE in that scenario (same rules as the analysis review dialog).
    const NO_FINE_CHOICE = { fineChoice: '', replaceFineId: '', offerLabel: '' };
    const [pendingFineChoice, setPendingFineChoice] = useState(NO_FINE_CHOICE);
    const fileRef = useRef(null);
    // LF-1146 — a simulação de seguro emitida pela Real Vida que a GC pode
    // carregar. Vive NO PROCESSO (disco privado, rota autenticada), não no
    // formulário: fechar e reabrir a caixa, ou enviar noutro dia, não a perde.
    const insuranceFileRef = useRef(null);
    const [insuranceBusy, setInsuranceBusy] = useState(false);
    const uploadedInsurance = clientReport?.insurance_pdf || null;

    const ordered = [...banks].sort((a, b) => {
        const ia = BANK_COL_ORDER.indexOf(bankShort(a.bank_name));
        const ib = BANK_COL_ORDER.indexOf(bankShort(b.bank_name));
        return (ia < 0 ? 99 : ia) - (ib < 0 ? 99 : ib);
    });

    // O banco da FINE tem de ser escolhido no upload: é por ele que a página
    // pública de escolha liga o botão "Ver FINE" à coluna do banco. Sem isto a
    // linha ficava com bank_name NULL e o cliente nunca via a FINE.
    const askFineBank = (file) => {
        if (!file) return;
        setPendingFine(file);
        setPendingFineBankId(ordered[0]?.id ? String(ordered[0].id) : '');
        setPendingFineScenario('');
        setPendingFineChoice(NO_FINE_CHOICE);
    };

    // LF-100380 — the FINEs already in the slot this upload would take.
    const pendingFineBankName = ordered.find((b) => String(b.id) === String(pendingFineBankId))?.bank_name || '';
    const pendingFineConflicts = pendingFineBankId
        ? fineSlotConflicts(fines, { bankContactId: pendingFineBankId, bankName: pendingFineBankName, scenarioType: pendingFineScenario || null })
        : [];
    const pendingFineCanBeMain = !pendingFineConflicts.some((f) => !f.offer_label);
    const pendingFineChoiceMissing = (() => {
        if (!pendingFineConflicts.length) return false;
        const { fineChoice, replaceFineId, offerLabel } = pendingFineChoice;
        if (fineChoice === 'replace') return !(replaceFineId || pendingFineConflicts.length === 1);
        if (fineChoice === 'new_offer') return !fineOfferColumnName(pendingFineBankName, offerLabel);
        if (fineChoice === 'main') return !pendingFineCanBeMain;
        return true;
    })();
    const changePendingFineChoice = (patch) => setPendingFineChoice((prev) => {
        const next = { ...prev, ...patch };
        // As in the review dialog: suggest a name only when the option is picked.
        if (patch.fineChoice === 'new_offer' && !next.offerLabel) {
            next.offerLabel = fineDefaultOfferLabel(pendingFineBankName, '', pendingFineConflicts);
        }
        return next;
    });

    const addFine = () => {
        const file = pendingFine;
        if (!file || pendingFineChoiceMissing) return;
        setUploading(true);
        const payload = { file };
        if (pendingFineBankId) payload.bank_contact_id = pendingFineBankId;
        if (pendingFineScenario) payload.scenario_type = pendingFineScenario;
        if (pendingFineConflicts.length && pendingFineChoice.fineChoice) {
            payload.fine_action = pendingFineChoice.fineChoice;
            if (pendingFineChoice.fineChoice === 'replace') {
                payload.replace_fine_id = pendingFineChoice.replaceFineId || String(pendingFineConflicts[0].id);
            }
            if (pendingFineChoice.fineChoice === 'new_offer') payload.offer_label = pendingFineChoice.offerLabel;
        }
        router.post(route('process.fines.upload', { id: proposalId }), payload, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                handleToast({ message: 'FINE submetida.', type: 'success' });
                setPendingFine(null);
                setPendingFineChoice(NO_FINE_CHOICE);
                if (fileRef.current) fileRef.current.value = '';
            },
            // A refusal (e.g. the slot changed meanwhile) keeps the dialog open.
            onError: (e) => handleToast({ message: 'Falha no upload', description: Object.values(e)[0] || 'A FINE tem de ser um ficheiro PDF.', type: 'error' }),
            onFinish: () => setUploading(false),
        });
    };

    const cancelFine = () => {
        setPendingFine(null);
        setPendingFineScenario('');
        setPendingFineChoice(NO_FINE_CHOICE);
        if (fileRef.current) fileRef.current.value = '';
    };

    const removeFine = (id) => {
        router.delete(route('process.fines.delete', { fineId: id }), {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'FINE removida.', type: 'success' }),
        });
    };

    // LF-1146 — carregar/substituir a simulação de seguro da Real Vida.
    // preserveState: a caixa do relatório está aberta por cima; sem isto o
    // Inertia remonta a página e o modal fecha-se a meio do trabalho da GC.
    const uploadInsurance = (file) => {
        if (!file) return;
        setInsuranceBusy(true);
        router.post(route('process.client-report.insurance.upload', { id: proposalId }), { file }, {
            forceFormData: true,
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => handleToast({ message: 'Simulação de seguro carregada.', description: 'Segue no relatório em vez da simulação gerada pelo sistema.', type: 'success' }),
            onError: (e) => handleToast({ message: 'Não foi possível carregar', description: Object.values(e)[0] || 'PDF, máx. 20MB.', type: 'error' }),
            onFinish: () => {
                setInsuranceBusy(false);
                if (insuranceFileRef.current) insuranceFileRef.current.value = '';
            },
        });
    };

    const removeInsurance = () => {
        setInsuranceBusy(true);
        router.delete(route('process.client-report.insurance.delete', { id: proposalId }), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => handleToast({ message: 'Simulação de seguro removida.', description: 'Volta a seguir a simulação gerada pelo sistema.', type: 'success' }),
            onError: (e) => handleToast({ message: 'Não foi possível remover', description: Object.values(e)[0] || 'Tenta novamente.', type: 'error' }),
            onFinish: () => setInsuranceBusy(false),
        });
    };

    // Associar/corrigir o banco de uma FINE já submetida (LF-1092): sem banco,
    // a FINE não aparece na página de escolha do cliente.
    const assignFineBank = (fineId, bankContactId) => {
        router.patch(route('process.fines.assign-bank', { id: proposalId, fineId }), { bank_contact_id: bankContactId || null }, {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'FINE associada ao banco.', type: 'success' }),
            onError: (e) => handleToast({ message: 'Não foi possível associar', description: Object.values(e)[0] || 'Tenta novamente.', type: 'error' }),
        });
    };

    // Corrigir o cenário de uma FINE já submetida (LF-100181), pelo mesmo
    // caminho que corrige o banco. "" = não identificado (NULL no servidor).
    const assignFineScenario = (fineId, scenarioType) => {
        router.patch(route('process.fines.assign-bank', { id: proposalId, fineId }), { scenario_type: scenarioType || null }, {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'Cenário da FINE atualizado.', type: 'success' }),
            onError: (e) => handleToast({ message: 'Não foi possível atualizar o cenário', description: Object.values(e)[0] || 'Tenta novamente.', type: 'error' }),
        });
    };

    const finesWithoutBank = fines.filter((f) => !f.bank_name);

    // Reabrir a escolha do banco (LF-100065) — dialog da app, nunca window.confirm.
    const [reopenChoiceOpen, setReopenChoiceOpen] = useState(false);
    const reopenChoice = () => {
        setReopenChoiceOpen(false);
        router.post(route('process.bank-choice.reopen', { id: proposalId }), {}, {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'Escolha do banco reaberta.', type: 'success' }),
            onError: (e) => handleToast({ message: 'Não foi possível reabrir', description: Object.values(e)[0], type: 'error' }),
        });
    };

    // Pede à Mida um rascunho gerado a partir do mapa de simulações APROVADO
    // (não do PDF da FINE). Escreve só a coluna ai_draft no servidor; aqui
    // apenas mostramos o texto para a GC comparar e, se quiser, inserir.
    const generateAiDraft = async () => {
        setAiBusy(true);
        setAiError("");
        try {
            // LF-100233 — espera que o autosave do mapa (debounce ~1s) termine
            // antes de pedir o rascunho: sem isto, uma edição/limpeza feita
            // mesmo antes de gerar podia ainda não estar gravada no servidor,
            // e a Mida lia o mapa como estava ANTES dessa edição. Um conflito
            // de gravação concorrente (409) impede a garantia — aborta em vez
            // de pedir o rascunho sobre dados possivelmente desatualizados.
            if (flushMapSave && !(await flushMapSave())) {
                setAiError('Não foi possível gravar o mapa (conflito ou erro de gravação) — resolve-o antes de gerar o rascunho.');
                return;
            }
            // O cenário ativo é o que o cliente vai ver na página de escolha do
            // banco — o relatório é escrito para ESSE cenário (como o "Enviar").
            const scenarioIndex = getActiveScenarioIndex ? (getActiveScenarioIndex() ?? 0) : 0;
            // axios, como os outros 5 pedidos deste ficheiro — e NÃO `fetch` com o
            // token do `<meta name="csrf-token">`. O `<meta>` é escrito uma vez, no
            // carregamento da página, e fica obsoleto assim que o Laravel roda o
            // token da sessão (basta autenticar noutro separador): a sessão continua
            // viva, mas este pedido levava 419 e nem chegava ao controlador — por
            // isso nem log deixava. Em produção foram 7x 419 no processo 5009,
            // enquanto o POST vizinho do Inertia, 13s depois, deu 302 (LF-1149).
            // O axios (ver `bootstrap.js`, `withCredentials`) envia o
            // `X-XSRF-TOKEN` a partir do COOKIE, que o Laravel refresca em cada
            // resposta.
            const { data } = await axios.post(
                route('process.client-report.ai-draft', { id: proposalId }),
                { scenario_index: scenarioIndex }
            );
            if (data?.success) {
                setAiDraft(data.ai_draft || "");
                setAiDraftIsPrevious(false);
                // LF-100233 — os bancos que o servidor excluiu DESTE rascunho.
                // Só estes se podem dizer «excluídos»; um órfão que o rascunho
                // não excluiu (rascunho anterior, ou FINE apagada depois de
                // gerar) aparece como «gera de novo» (simDraftFineNotice).
                setDraftExcludedBanks(Array.isArray(data.excluded_banks) ? data.excluded_banks : []);
                handleToast({ message: 'Rascunho da Mida gerado.', type: 'success' });
            } else {
                setAiDraftIsPrevious(true);
                setAiError(data?.message || 'Não foi possível gerar o rascunho.');
            }
        } catch (e) {
            // O axios rejeita em qualquer resposta != 2xx, ao contrário do `fetch`.
            // Se HOUVE resposta do servidor (tipicamente o 422 com a mensagem de
            // domínio: mapa vazio, o modelo recomendou outro banco…) mostra-se essa
            // mensagem, com o mesmo fallback de antes. Sem resposta é falha de rede.
            setAiDraftIsPrevious(true);
            if (e?.response) {
                setAiError(e.response.data?.message || 'Não foi possível gerar o rascunho.');
            } else {
                setAiError('Falha ao contactar a Mida. Tenta novamente.');
            }
        } finally {
            setAiBusy(false);
        }
    };

    // Insere o rascunho da Mida no corpo do relatório da GC. É SEMPRE um ato
    // explícito da GC — nunca substituímos o body automaticamente.
    const insertAiDraft = () => {
        if (!aiDraft) return;
        setBody((prev) => (prev && prev.trim() ? prev.trimEnd() + "\n\n" + aiDraft : aiDraft));
        handleToast({ message: 'Rascunho inserido no relatório. Revê antes de enviar.', type: 'success' });
    };

    // LF-100233 — «Enviar» pede confirmação enquanto algum cenário que segue no
    // PDF tiver colunas cuja FINE de origem já foi apagada. O aviso é só para a
    // GC: o PDF anexado ao email do cliente não leva texto nenhum sobre isto.
    const requestSend = () => {
        const warnings = getSendFineWarnings ? (getSendFineWarnings() || []) : [];
        if (warnings.length) {
            setSendFineWarnings(warnings);
            return;
        }
        saveReport('send');
    };

    const confirmSendWithoutFine = () => {
        setSendFineWarnings(null);
        saveReport('send');
    };

    const saveReport = async (action) => {
        setBusy(true);
        // LF-100233 — a mesma corrida que "Gerar rascunho" já fecha: sem
        // esperar o autosave do mapa terminar, uma edição mesmo antes de
        // "Enviar" podia não estar gravada quando o servidor volta a ler o
        // mapa (para validar o cenário e definir o que a página pública do
        // cliente mostra) e quando o PDF anexado é gerado a seguir. Um
        // conflito de gravação concorrente impede a garantia — aborta em vez
        // de enviar sobre dados possivelmente desatualizados.
        if (action === 'send' && flushMapSave && !(await flushMapSave())) {
            handleToast({
                message: 'Não foi possível enviar',
                description: 'Não foi possível gravar o mapa (conflito ou erro de gravação) — resolve-o antes de enviar.',
                type: 'error',
            });
            setBusy(false);
            return;
        }
        const payload = { body, action };
        // LF-1146 — qual das duas simulações de seguro vai seguir, para a
        // confirmação não prometer um anexo que não existe.
        let insuranceSource = uploadedInsurance ? 'uploaded' : 'none';
        if (action === 'send') {
            // O cenário ativo do mapa fica registado no processo: é o que a
            // página pública de escolha do banco vai mostrar ao cliente.
            payload.scenario_index = getActiveScenarioIndex ? (getActiveScenarioIndex() ?? 0) : 0;
        }
        // Ao ENVIAR, anexa o PDF do mapa de simulações (gerado no browser). As FINES
        // são anexadas pelo backend (já estão no servidor).
        if (action === 'send' && getMapPdfBlob) {
            try {
                const blob = await getMapPdfBlob();
                if (blob) payload.map_pdf = new File([blob], 'mapa_simulacoes.pdf', { type: 'application/pdf' });
            } catch (e) { /* segue sem o mapa se falhar a geração */ }
        }
        // LF-1099: PDF da simulação do Seguro de Vida (também gerado no
        // browser, mesmo pipeline do mapa). null quando o cenário ativo não tem
        // seguros calculados pelo nosso simulador — o email só menciona o anexo
        // quando ele segue mesmo.
        //
        // LF-1146: se a GC carregou a simulação da Real Vida, é ESSA que segue —
        // nem se gera o PDF do nosso simulador. (O servidor decide o mesmo, a
        // partir do que está guardado no processo; isto só evita gerar e enviar
        // um ficheiro que ele ia deitar fora.)
        if (action === 'send' && getInsurancePdfBlob && !uploadedInsurance) {
            try {
                const ins = await getInsurancePdfBlob();
                if (ins?.blob) {
                    payload.insurance_pdf = new File([ins.blob], ins.filename || 'Simulacao_Seguro_de_Vida.pdf', { type: 'application/pdf' });
                    insuranceSource = 'generated';
                }
            } catch (e) { /* segue sem o seguro se falhar a geração */ }
        }
        router.post(route('process.client-report.save', { id: proposalId }), payload, {
            forceFormData: action === 'send',
            preserveScroll: true,
            onSuccess: () => {
                handleToast({
                    message: action === 'send' ? 'Relatório enviado ao cliente.' : 'Rascunho guardado.',
                    // LF-1146 — a confirmação diz QUAL simulação de seguro seguiu.
                    description: action === 'send'
                        ? (insuranceSource === 'uploaded'
                            ? 'Seguiu a simulação de seguro que carregaste.'
                            : insuranceSource === 'generated'
                                ? 'Seguiu a simulação de seguro gerada pelo sistema.'
                                : 'Sem simulação de seguro em anexo.')
                        : undefined,
                    type: 'success',
                });
                if (action === 'send') setShowReport(false);
            },
            onError: (e) => handleToast({ message: 'Não foi possível guardar', description: Object.values(e)[0] || 'Tenta novamente.', type: 'error' }),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <div className="p-4 sm:p-6 border-t border-neutral-100">
            <div className="flex justify-between items-center mb-4">
                <h2 className="text-xl font-bold text-neutral-900">Bancos Mutuantes</h2>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            <div className={collapsed ? 'hidden' : ''}>
            {/* Dados do Gestor Responsável — matriz por banco (colunas = Mapa de
                Simulações). Estes valores são DESTE processo e mandam sobre o
                cadastro global do banco (que a caixa "Comunicação com os Bancos"
                edita). O #190 tinha tirado a matriz daqui, o que deixou os
                overrides sem forma de os ver ou limpar — voltou por decisão do
                produto, agora com a marca "definido neste processo". */}
            <div className="overflow-x-auto">
                {/* Mesmo teto do Mapa de Simulações, e pela mesma razão: com
                    um banco só a sua coluna esticava para 1184px. Sem efeito
                    quando há muitos — aí o teto fica acima do espaço disponível. */}
                <table className="w-full border-collapse" style={{ maxWidth: `${(ordered.length + 1) * 220}px` }}>
                    <thead>
                        <tr>
                            <th className="text-left align-bottom font-bold text-neutral-900 pb-3 pr-4 w-44">Dados do Gestor Responsável</th>
                            {ordered.map((b) => (
                                <th key={b.id} className="text-center font-bold text-neutral-900 pb-3 px-2 min-w-[110px]">
                                    {bankShort(b.bank_name)}
                                    {/* LF-1102 — de que camada vem o contacto. */}
                                    <span className="block text-xs font-normal text-neutral-600">{BANK_CONTACT_SOURCE_LABEL[b.source] || ''}</span>
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {/* LF-1755: o número da L&F em cada banco (Bancos Mutuantes), só leitura. */}
                        <tr>
                            <td className="text-sm text-neutral-700 py-2 pr-4 whitespace-nowrap">Nº interno L&amp;F</td>
                            {ordered.map((b) => (<td key={b.id} className="px-2 py-2 align-top text-sm font-semibold text-neutral-900">{b.lf_internal_number || <span className="font-normal text-neutral-500">—</span>}</td>))}
                        </tr>
                        <tr>
                            <td className="text-sm text-neutral-700 py-2 pr-4 whitespace-nowrap">Nome</td>
                            {ordered.map((b) => (<td key={b.id} className="px-2 py-2 align-top"><GestorCell proposalId={proposalId} bank={b} field="gestor_nome" placeholder="Nome Apelido" canManage={canManage} /></td>))}
                        </tr>
                        <tr>
                            <td className="text-sm text-neutral-700 py-2 pr-4">Email</td>
                            {ordered.map((b) => (<td key={b.id} className="px-2 py-2 align-top"><GestorCell proposalId={proposalId} bank={b} field="email" type="email" placeholder="Email" canManage={canManage} /></td>))}
                        </tr>
                        <tr>
                            <td className="text-sm text-neutral-700 py-2 pr-4 whitespace-nowrap">Contacto Telefónico</td>
                            {ordered.map((b) => (<td key={b.id} className="px-2 py-2 align-top"><GestorCell proposalId={proposalId} bank={b} field="gestor_contacto" placeholder="Contacto" canManage={canManage} /></td>))}
                        </tr>
                        <tr>
                            <td className="text-sm text-neutral-700 py-2 pr-4 whitespace-nowrap">CC (um ou mais emails)</td>
                            {ordered.map((b) => (<td key={b.id} className="px-2 py-2 align-top"><BankCcCell proposalId={proposalId} bankName={b.bank_name} emails={bankCc?.[b.bank_name] || []} canManage={canManage} /></td>))}
                        </tr>
                    </tbody>
                </table>
                <p className="mt-2 text-xs text-neutral-600">
                    Preenchido a partir do padrão da gestora do processo ou, sem ele, das predefinições da empresa (Bancos Mutuantes). O que escreveres aqui vale só neste processo.
                </p>
            </div>

            {/* FINES submetidas */}
            <div className="mt-8 border-t border-neutral-100 pt-6">
                <div className="flex items-center gap-3 mb-4">
                    <h3 className="text-base font-bold text-neutral-900">FINES submetidas</h3>
                    <span className="inline-flex items-center justify-center min-w-[24px] h-6 px-1.5 rounded-full bg-accent text-accent-foreground text-xs font-bold">{fines.length}</span>
                </div>
                <div className="flex flex-wrap gap-4">
                    {fines.map((f) => (
                        <div key={f.id} className="relative w-28 group">
                            <a href={f.url} target="_blank" rel="noreferrer" className="block bg-white border border-neutral-200 rounded-2xl p-3 hover:shadow-lg transition-shadow">
                                <div className="flex items-center justify-center h-14 mb-2">
                                    <FaFile className="text-accent-ink w-9 h-9" />
                                </div>
                                <div className="text-center text-xs font-semibold text-neutral-800 truncate" title={f.original_name}>{(f.original_name || 'FINE').replace(/\.pdf$/i, '')}</div>
                                <div className="text-center text-xs text-neutral-600 truncate">{f.bank_name ? bankShort(f.bank_name) : 'Sem banco'}</div>
                                {/* LF-100181 — duas FINEs do mesmo banco só se
                                    distinguem pelo cenário; a lista tem de o dizer. */}
                                <div className="text-center text-xs text-neutral-600 truncate" title={simFineScenarioLabel(f.scenario_type)}>
                                    {f.scenario_label || 'Sem cenário'}{f.scenario_name ? ` · ${f.scenario_name}` : ''}
                                </div>
                                {/* LF-100380 — uma oferta a mais do mesmo banco no
                                    mesmo cenário: o nome da coluna dela no mapa. */}
                                {f.offer_label && (
                                    <div className="text-center text-xs font-semibold text-primary truncate" title={f.offer_label}>
                                        {f.offer_label}
                                    </div>
                                )}
                            </a>
                            {canManage && (
                                <select
                                    value={f.scenario_type || ''}
                                    onChange={(e) => assignFineScenario(f.id, e.target.value)}
                                    title="Corrigir o cenário desta FINE"
                                    className="mt-1 w-full rounded-lg px-1 py-1 text-xs bg-neutral-100 text-neutral-700 border-0 focus:ring-2 focus:ring-accent"
                                >
                                    {simFineScenarioOptions().map((o) => (
                                        <option key={o.value || 'none'} value={o.value}>{o.label}</option>
                                    ))}
                                </select>
                            )}
                            {canManage && (
                                <button type="button" onClick={() => removeFine(f.id)} title="Remover" className="absolute -top-2 -right-2 bg-white border border-neutral-200 rounded-full w-5 h-5 flex items-center justify-center text-neutral-600 hover:text-danger-hover opacity-0 group-hover:opacity-100 transition-opacity">
                                    <FaTimes size={10} />
                                </button>
                            )}
                        </div>
                    ))}
                    {canManage && (
                        /* LF-1108 — upload ÚNICO de FINEs: com a extração ligada,
                           este botão corre a análise automática (extração +
                           sugestão do banco + revisão) através do picker do Mapa
                           de Simulações; sem ela, mantém o upload direto antigo. */
                        <button
                            type="button"
                            onClick={() => (onAnalyzeFine ? onAnalyzeFine() : fileRef.current?.click())}
                            disabled={uploading || fineAnalyzing}
                            title={onAnalyzeFine ? 'Carregar uma FINE: os valores são extraídos e o banco é sugerido automaticamente' : undefined}
                            className="w-28 border-2 border-dashed border-accent/60 rounded-full p-3 hover:bg-accent/5 transition-colors disabled:opacity-50"
                        >
                            <div className="flex items-center justify-center h-14 mb-2 text-accent-ink">
                                {(uploading || fineAnalyzing) ? <FaSpinner className="animate-spin w-8 h-8" /> : <FaPlus className="w-8 h-8" />}
                            </div>
                            <div className="text-center text-xs font-semibold text-accent-ink leading-tight">
                                {fineAnalyzing
                                    ? (fineSlow ? <>A aguardar<br />o serviço de IA…</> : <>A analisar<br />a FINE…</>)
                                    : <>Adiciona<br />mais FINES</>}
                            </div>
                            <div className="text-center text-xs text-accent-ink">Pdf</div>
                        </button>
                    )}
                    <input ref={fileRef} type="file" accept="application/pdf" className="hidden" onChange={(e) => askFineBank(e.target.files?.[0])} />
                </div>

                {/* LF-100211 (U1): o erro da análise fica aqui até a GC o fechar
                    ou carregar outra FINE — o toast desaparece em ~4 s. */}
                {canManage && fineError && (
                    <div role="alert" data-testid="fine-analyze-error" className="mt-3 flex items-start gap-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-danger">
                        <div className="flex-1 min-w-0">
                            <p className="font-semibold">Não foi possível analisar a FINE{fineError.fileName ? ` «${fineError.fileName}»` : ''}</p>
                            <p className="break-words">{fineError.message}</p>
                        </div>
                        {onRetryFine && (
                            <Button variant="secondary" size="sm" className="text-danger shrink-0"
                                type="button"
                                onClick={onRetryFine}
                                disabled={fineAnalyzing}
                            >
                                {fineAnalyzing ? 'A analisar…' : 'Tentar de novo'}
                            </Button>
                        )}
                        {onDismissFineError && (
                            <button type="button" onClick={onDismissFineError} title="Fechar" aria-label="Fechar aviso" className="shrink-0 p-1 text-neutral-600 hover:text-danger-hover">
                                <FaTimes size={10} />
                            </button>
                        )}
                    </div>
                )}

                {/* LF-1092: uma FINE sem banco associado NÃO aparece na página de
                    escolha do cliente. Em vez de falhar em silêncio, avisa e deixa
                    associar aqui mesmo. */}
                {finesWithoutBank.length > 0 && (
                    <div className="mt-4 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3">
                        <p className="text-sm text-amber-800 font-semibold mb-2">
                            {finesWithoutBank.length === 1
                                ? '1 FINE sem banco associado — não aparece ao cliente.'
                                : `${finesWithoutBank.length} FINES sem banco associado — não aparecem ao cliente.`}
                        </p>
                        {finesWithoutBank.map((f) => (
                            <div key={f.id} className="flex flex-wrap items-center gap-2 mb-1">
                                <span className="text-xs text-amber-900 truncate max-w-[220px]" title={f.original_name}>{f.original_name || `FINE ${f.id}`}</span>
                                {canManage && (
                                    <select
                                        defaultValue=""
                                        onChange={(e) => { if (e.target.value) assignFineBank(f.id, e.target.value); }}
                                        className={cn(fieldClass(), "w-auto")}
                                    >
                                        <option value="">Associar a um banco…</option>
                                        {ordered.map((b) => (
                                            <option key={b.id} value={String(b.id)}>{bankShort(b.bank_name)}</option>
                                        ))}
                                    </select>
                                )}
                            </div>
                        ))}
                    </div>
                )}
            </div>

            {/* Relatório para o cliente */}
            {canManage && (
                <div className="mt-8">
                    <Button variant="primary" className="w-full" type="button" onClick={() => setShowReport(true)}>
                        <FaEnvelope /> Escrever relatório para enviar ao cliente
                    </Button>
                    {clientReport?.status === 'sent' && (
                        <p className="text-xs text-success mt-2 font-semibold text-center">✓ Relatório já enviado ao cliente.</p>
                    )}

                    {/* Escolha do banco pelo cliente (página pública — LF-100065). */}
                    {bankChoice?.selected_bank_name ? (
                        <div className="mt-3 flex flex-wrap items-center gap-2 bg-green-50 border border-green-200 rounded-2xl px-4 py-3">
                            <span className="w-2.5 h-2.5 rounded-full bg-green-500 shrink-0" />
                            <p className="text-sm text-success flex-1 min-w-0">
                                Cliente escolheu <strong>{bankChoice.selected_bank_name}</strong>
                                {bankChoice.selected_at ? <> em <strong>{bankChoice.selected_at}</strong></> : null}.
                            </p>
                            <button type="button" onClick={() => setReopenChoiceOpen(true)}
                                className="text-xs font-semibold text-success hover:underline shrink-0">
                                Reabrir escolha
                            </button>
                        </div>
                    ) : bankChoice?.sent_at ? (
                        <div className="mt-3 flex flex-wrap items-center gap-2 bg-neutral-50 border border-neutral-200 rounded-2xl px-4 py-3">
                            <p className="text-sm text-neutral-700 flex-1 min-w-0">
                                Aguarda a escolha do banco pelo cliente (link enviado em {bankChoice.sent_at}).
                            </p>
                            {bankChoice.url && (
                                <button type="button"
                                    onClick={() => { navigator.clipboard?.writeText(bankChoice.url); handleToast({ message: 'Link de escolha copiado.', type: 'success' }); }}
                                    className="text-xs font-semibold text-neutral-700 hover:underline shrink-0">
                                    Copiar link
                                </button>
                            )}
                        </div>
                    ) : null}
                </div>
            )}

            {/* A que banco pertence a FINE acabada de escolher. */}
            {/* Esc/clique fora = Cancelar, mas não a meio do envio (como antes). */}
            <Modal
                show={!!pendingFine}
                onClose={cancelFine}
                closeable={!uploading}
                maxWidth="lg"
                labelledBy="pending-fine-title"
            >
            {pendingFine && (
                    <div className="p-6">
                        <h2 id="pending-fine-title" className="text-xl font-bold text-neutral-900 mb-3">A que banco e cenário corresponde esta FINE?</h2>
                        <p className="text-sm text-neutral-700 mb-4">
                            <strong>{pendingFine.name}</strong> — o banco escolhido é o que liga esta FINE à coluna
                            correspondente na página de simulações do cliente, e o cenário é o que a coloca no
                            separador certo (um banco com três cenários manda três FINEs).
                        </p>
                        <select
                            value={pendingFineBankId}
                            onChange={(e) => { setPendingFineBankId(e.target.value); setPendingFineChoice(NO_FINE_CHOICE); }}
                            disabled={uploading}
                            className={cn(fieldClass(), "w-full mb-5")}
                        >
                            {ordered.map((b) => (
                                <option key={b.id} value={String(b.id)}>{bankShort(b.bank_name)}</option>
                            ))}
                            <option value="">Sem banco associado (não aparece ao cliente)</option>
                        </select>
                        <select
                            value={pendingFineScenario}
                            onChange={(e) => { setPendingFineScenario(e.target.value); setPendingFineChoice(NO_FINE_CHOICE); }}
                            disabled={uploading}
                            className={cn(fieldClass(), "w-full mb-5")}
                        >
                            {simFineScenarioOptions().map((o) => (
                                <option key={o.value || 'none'} value={o.value}>{o.label}</option>
                            ))}
                        </select>
                        {pendingFineConflicts.length > 0 && (
                            <FineConflictChoice
                                conflicts={pendingFineConflicts}
                                bankName={pendingFineBankName}
                                choice={pendingFineChoice.fineChoice}
                                replaceFineId={pendingFineChoice.replaceFineId}
                                offerLabel={pendingFineChoice.offerLabel}
                                canBeMain={pendingFineCanBeMain}
                                onChange={changePendingFineChoice}
                                radioName="fine-upload-choice"
                                inputId="fine-upload-offer-label"
                            />
                        )}
                        <div className="flex justify-end gap-2">
                            <Button variant="secondary" type="button" onClick={cancelFine} disabled={uploading}
>
                                Cancelar
                            </Button>
                            <Button type="button" onClick={addFine} disabled={uploading || pendingFineChoiceMissing}
                                title={pendingFineChoiceMissing ? 'Escolha substituir a FINE existente ou criar um novo cenário de comparação' : undefined}
                                variant="primary" size="md">
                                {uploading ? (<><FaSpinner className="animate-spin" /> A enviar…</>) : 'Submeter FINE'}
                            </Button>
                        </div>
                    </div>
            )}
            </Modal>

            {/* Confirmação de reabertura da escolha do banco. */}
            <Modal
                show={reopenChoiceOpen}
                onClose={() => setReopenChoiceOpen(false)}
                maxWidth="lg"
                labelledBy="reopen-bank-choice-title"
            >
                    <div className="p-6">
                        <h2 id="reopen-bank-choice-title" className="text-xl font-bold text-neutral-900 mb-3">Reabrir a escolha do banco?</h2>
                        <p className="text-sm text-neutral-700 mb-4">
                            A escolha registada (<strong>{bankChoice?.selected_bank_name}</strong>) é apagada e a página pública volta a
                            aceitar uma nova escolha do cliente. A etapa do processo não é alterada — ajusta-a no seletor de etapas se for preciso.
                        </p>
                        <div className="flex justify-end gap-2">
                            <Button variant="secondary" type="button" onClick={() => setReopenChoiceOpen(false)}
>
                                Cancelar
                            </Button>
                            <Button type="button" onClick={reopenChoice}
                                variant="dark" size="md">
                                Reabrir escolha
                            </Button>
                        </div>
                    </div>
            </Modal>
            </div>

            {/* Editor do relatório (modal) */}
            {/* Esc/clique fora fecham, mas não a meio de um pedido (como antes).
                max-w-4xl + scroll próprio (LF-100174): o relatório é o texto mais
                longo que a GC escreve no processo, e com o rascunho da Mida por
                baixo o modal já não cabia num portátil sem scroll. */}
            <Modal
                show={showReport}
                onClose={() => setShowReport(false)}
                closeable={!busy}
                maxWidth="4xl"
                labelledBy="client-report-title"
                panelClassName="my-auto max-h-[92vh] overflow-y-auto"
            >
                    <div className="p-6">
                        <h2 id="client-report-title" className="text-xl font-bold text-neutral-900 mb-4">Relatório para o cliente</h2>
                        <MessageTextarea
                            variant="outlined"
                            rows={12}
                            value={body}
                            onChange={(e) => setBody(e.target.value)}
                            placeholder="Insere aqui as tuas observações…"
                            className="mb-4"
                        />

                        {/* LF-100091 — a Mida escreve um rascunho a partir do mapa APROVADO.
                            Nunca sobrescreve o teu texto: aparece separado e só entra no
                            relatório quando carregas em "Inserir no relatório". */}
                        {aiEnabled && (
                            <div className="mb-4 rounded-lg border border-accent/30 bg-accent/5 p-3">
                                <div className="flex flex-wrap items-center justify-between gap-2 mb-2">
                                    <span className="text-sm font-bold text-neutral-800">Rascunho da Mida</span>
                                    <Button variant="secondary" size="sm" type="button" onClick={generateAiDraft} disabled={aiBusy}
>
                                        {aiBusy ? (<><FaSpinner className="animate-spin" /> {aiSlow ? 'A aguardar o serviço de IA…' : 'A gerar…'}</>) : (aiDraft ? 'Gerar de novo' : 'Gerar rascunho com a Mida')}
                                    </Button>
                                </div>
                                <p className="text-xs text-neutral-600 mb-2">
                                    Gerado a partir do <strong>mapa de simulações aprovado</strong> (não da FINE), seguindo a
                                    estrutura dos relatórios das Gestoras de Crédito. <strong>Não contém recomendação de
                                    banco</strong> — a escolha é do cliente. Revê e edita antes de usar.
                                </p>
                                {aiError && <p className="text-xs text-danger mb-2">{aiError}</p>}
                                {aiDraft && (
                                    <>
                                        {aiDraftIsPrevious && (
                                            <p data-testid="ai-draft-previous" className="text-xs font-semibold text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-2 py-1 mb-2">
                                                Rascunho anterior — a nova geração falhou, este não é um rascunho novo.
                                            </p>
                                        )}
                                        {draftFineNotice.excluded.length > 0 && (
                                            <p data-testid="ai-draft-excluded-banks" className="text-xs font-semibold text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-2 py-1 mb-2">
                                                Excluído(s) deste rascunho por não ter(em) FINE válida no mapa: {draftFineNotice.excluded.join(', ')}. Confirma
                                                os valores dessas colunas — ou remove-as — antes de enviar o relatório.
                                            </p>
                                        )}
                                        {draftFineNotice.stale.length > 0 && (
                                            <p data-testid="ai-draft-stale-banks" className="text-xs font-semibold text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-2 py-1 mb-2">
                                                Sem FINE válida no mapa: {draftFineNotice.stale.join(', ')}. Este rascunho pode ter sido gerado antes
                                                disso e ainda os pode incluir — gera de novo antes de o usar.
                                            </p>
                                        )}
                                        {/* Lado da leitura (LF-100174): o rascunho lê-se
                                            sem scroll interno e puxa-se se for preciso. */}
                                        <MessageTextarea readOnly variant="outlined" value={aiDraft} rows={10}
                                            className={`mb-2 ${aiDraftIsPrevious ? '!border-amber-200 !bg-amber-50/40 !text-neutral-500' : ''}`} />
                                        <div className="flex justify-end">
                                            <Button type="button" onClick={insertAiDraft}
                                                variant="primary" size="sm">
                                                {aiDraftIsPrevious ? 'Inserir o rascunho anterior' : 'Inserir no relatório'}
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </div>
                        )}

                        {/* LF-1146 — simulação de seguro (opcional).
                            Sem ficheiro, o email leva a simulação que geramos a
                            partir do mapa (LF-1099), exatamente como até aqui.
                            Com ficheiro, leva o da Real Vida e não o nosso. */}
                        <div className="mb-4 rounded-lg border border-neutral-200 p-3">
                            <div className="flex flex-wrap items-center justify-between gap-2 mb-1">
                                <span className="text-sm font-bold text-neutral-800">Simulação de seguro (opcional)</span>
                                {!uploadedInsurance && (
                                    <Button variant="secondary" size="sm" type="button" onClick={() => insuranceFileRef.current?.click()} disabled={insuranceBusy}
>
                                        {insuranceBusy ? (<><FaSpinner className="animate-spin" /> A carregar…</>) : 'Carregar PDF'}
                                    </Button>
                                )}
                            </div>
                            <p className="text-xs text-neutral-600">
                                Carrega aqui a simulação emitida pela <strong>Real Vida</strong> para seguir no email em vez da que o
                                sistema gera a partir do mapa. Sem ficheiro, segue a gerada — como até aqui. PDF, máx. 20MB.
                            </p>
                            {uploadedInsurance ? (
                                <div className="mt-2 flex flex-wrap items-center gap-2 rounded-lg bg-green-50 border border-green-200 px-3 py-2">
                                    <FaFile className="text-success shrink-0" />
                                    <a
                                        href={route('process.client-report.insurance.view', { id: proposalId })}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="text-sm font-semibold text-success hover:underline truncate max-w-[260px]"
                                        title={uploadedInsurance.name}
                                    >
                                        {uploadedInsurance.name || 'Simulação de seguro.pdf'}
                                    </a>
                                    {uploadedInsurance.uploaded_at && (
                                        <span className="text-xs text-success">carregada em {uploadedInsurance.uploaded_at}</span>
                                    )}
                                    <div className="ml-auto flex items-center gap-2">
                                        <button type="button" onClick={() => insuranceFileRef.current?.click()} disabled={insuranceBusy}
                                            className="text-xs font-semibold text-success hover:underline disabled:opacity-50">
                                            Substituir
                                        </button>
                                        <button type="button" onClick={removeInsurance} disabled={insuranceBusy}
                                            className="text-xs font-semibold text-danger hover:underline disabled:opacity-50">
                                            Remover
                                        </button>
                                    </div>
                                </div>
                            ) : (
                                <p className="mt-2 text-xs text-neutral-600">
                                    Nenhum ficheiro carregado — segue a simulação gerada pelo sistema.
                                </p>
                            )}
                            <input ref={insuranceFileRef} type="file" accept="application/pdf" className="hidden"
                                onChange={(e) => uploadInsurance(e.target.files?.[0])} />
                        </div>

                        <div className="flex flex-wrap justify-end gap-2">
                            <Button type="button" onClick={() => setShowReport(false)} disabled={busy} variant="secondary" size="md">Cancelar</Button>
                            <Button type="button" onClick={() => saveReport('draft')} disabled={busy} variant="secondary" size="md">Guardar Rascunho</Button>
                            <Button type="button" onClick={requestSend} disabled={busy} variant="primary" size="md">
                                {busy ? (<><FaSpinner className="animate-spin" /> A processar…</>) : 'Enviar'}
                            </Button>
                        </div>
                    </div>
            </Modal>
            <SendWithoutFineDialog
                warnings={sendFineWarnings}
                onCancel={() => setSendFineWarnings(null)}
                onConfirm={confirmSendWithoutFine}
            />
        </div>
    );
}

// Etapas terminais: no menu lateral não vivem em "Por etapa" mas em
// "CONCLUÍDOS", por isso um processo fechado marca a entrada correspondente.
const SIDE_MENU_COMPLETED_BY_STAGE = {
    'Escriturado': 'escriturados',
    'Descontinuado': 'descontinuados',
    'Cancelado': 'cancelados',
    'Recusado RGPD': 'recusados-rgpd',
};

/**
 * Props que descrevem "onde está o processo" (LF-1087). São as que a sentinela
 * manda recarregar quando deteta uma mudança do lado do servidor. Ficam de fora
 * as que não mexem enquanto a página está aberta (listas de bancos, opções de
 * atribuição, flags de configuração) — não vale a pena pô-las no fio.
 */
const LIVE_SYNC_PROPS = [
    'stateRevision',
    'proposal',
    'stages',
    'unassignedCount',
    'permissions',
    'ccDocuments',
    'sharedRequiredDocuments',
    'docsSubmitted',
    'docsApproved',
    'docsComplete',
    'docsTotalCount',
    'docsValidation',
    // LF-299: o banner "documentação com mais de 3 meses" depende destas duas;
    // sem elas no fio, só um F5 o fazia aparecer/desaparecer.
    'docsRefreshDue',
    'docsRefreshDueAt',
    'showOtherDocuments',
    'showSimulationMap',
    'showBanksCommunication',
    'stageIsTerminal',
    'bankSendDraft',
    'scheduledBankSends',
    'bankEmailLogs',
    'bankResponses',
    'banksDailyReminderTime',
    'banksReminderInterval',
    'banksRespondedAt',
    'banksRespondedByName',
    // Comunicação com os bancos (#189). Sem estes, o botão "Enviar para os
    // bancos" e a etiqueta do primeiro envio ficavam parados depois de um envio
    // do cron — um partial reload só devolve as props que forem pedidas aqui.
    'banksAutoRemindersEnabled',
    'banksFirstSentAt',
    'banksNextReminderOn',
    'canSendDocumentsToBanks',
    // Coisas que mudam FORA da sessão da GC e que ela vê no ecrã. O bankChoice
    // era o pior dos quatro: sai de colunas da própria proposta, portanto a
    // escolha do cliente MEXIA a assinatura, a página recarregava, dava a
    // revisão por vista — e não trazia o cartão. Ficava preso até a proposta
    // mudar outra vez por outro motivo. Os outros três não mexiam a assinatura,
    // por isso apenas envelheciam; entram na mesma pela regra desta costura:
    // disparar a mais é inofensivo, disparar a menos é o bug.
    'bankChoice',
    'bankFines',
    'clientReport',
    'processBankManagers',
    // LF-1100: CC por banco deste processo.
    'processBankCc',
    // LF-100449: o contacto RESOLVIDO que o cartão «Comunicação com os Bancos»,
    // o modal de envio e o mapa leem. Sem ele no fio, uma correção feita noutra
    // sessão (matriz do Mapa) nunca chegava a este cartão: o envio seguinte
    // mandava para o email antigo e reescrevia-o no override. O campo que a
    // gestora está a escrever fica protegido por bankContactSync.
    'bankContacts',
    // Deriva do tipo de financiamento, tal como o processBankManagers logo
    // acima — que agora é filtrado por ele. Se um viesse fresco e o outro não,
    // a matriz do gestor e as colunas do mapa passavam a discordar.
    'exclusiveBankColumn',
];

// Meio minuto: a sentinela é barata, mas em produção corre um único VPS e cada
// detalhe aberto é um cliente a bater à porta. Para o caso de uso (a GC à espera
// que o cliente submeta os documentos) meio minuto é "tempo real" que chegue.
const LIVE_SYNC_POLL_MS = 30000;

// Quanto tempo depois da última tecla é que um campo focado ainda conta como
// "edição em curso". Generoso o suficiente para uma pausa a pensar no meio de
// uma frase, curto o suficiente para um cursor esquecido não desligar a
// sincronização o resto da tarde.
const LIVE_SYNC_TYPING_GRACE_MS = 15000;

/**
 * Mantém o detalhe alinhado com o servidor sem F5 (LF-1087).
 *
 * Não recarrega às cegas de X em X segundos: pergunta a um endpoint minúsculo
 * (`process.detail.state`) qual é a assinatura do estado do processo e só pede
 * o recarregamento parcial quando ela difere da que veio com a página. Assim a
 * página não pisca a barra de progresso de meio em meio minuto nem repete o
 * showDetail inteiro sem motivo — e quando o cliente submete os documentos, a
 * etapa muda em toda a página (cartão, cartão de pendências e menu lateral) em
 * poucos segundos.
 *
 * Fica em pausa enquanto a utilizadora está a meio de qualquer coisa (a gravar,
 * a apagar, com um modal aberto, a escrever num campo, ou com qualquer visita
 * Inertia no ar): trocar-lhe os dados debaixo das mãos seria pior do que ficar
 * desatualizado mais uns segundos.
 */
function useLiveProcessState({ processId, revision, paused }) {
    const revisionRef = useRef(revision);
    const pausedRef = useRef(paused);
    const checkingRef = useRef(false);
    const reloadingRef = useRef(false);

    // A prop `revision` é a única fonte do que a página tem mesmo em mãos, e por
    // isso é o único sítio que escreve em revisionRef: ela só muda quando um
    // recarregamento chega ao fim e traz props novas. A assinatura NUNCA é
    // adiantada à mão — se o reload falhar (rede em baixo, 500, sessão
    // expirada), fica de pé a assinatura antiga e a ronda seguinte volta a
    // tentar, em vez de a página ficar convencida de que já está atualizada e só
    // recuperar caso o processo mude outra vez.
    useEffect(() => { revisionRef.current = revision; }, [revision]);
    useEffect(() => { pausedRef.current = paused; }, [paused]);

    useEffect(() => {
        if (!processId || typeof window === 'undefined') return undefined;

        let cancelled = false;

        // Uma visita Inertia em curso seria CANCELADA por um reload nosso, e uma
        // visita cancelada dispara onCancel/onFinish mas não onSuccess — ou seja,
        // o formulário do cartão nunca se limpava e a GC voltaria a submeter por
        // cima de um pedido que o servidor pode já ter gravado. As gravações dos
        // cartões filhos (titular, notas, mapa, detalhes, ...) são visitas
        // Inertia que os estados desta página não veem, por isso contam-se as
        // visitas no ar e a sentinela fica quieta enquanto houver alguma.
        let visitsInFlight = 0;
        const offStart = router.on('start', () => { visitsInFlight += 1; });
        const offFinish = router.on('finish', () => { visitsInFlight = Math.max(0, visitsInFlight - 1); });

        // Alguém a escrever num campo é alguém a meio de uma edição que ainda não
        // chegou ao servidor.
        //
        // Mas ter o CURSOR num campo não é estar a escrever, e a primeira versão
        // disto olhava só para o activeElement: bastava clicar na caixa de notas e
        // não escrever nada para a sentinela ficar calada para sempre — sem teto,
        // sem aviso, e sem sequer sondar ao focar a janela. Media-se ao segundo:
        // zero sondagens em 38s com a etapa já mudada no servidor. E o cenário que
        // partia era o desta funcionalidade, a GC à espera que o cliente submeta.
        //
        // Agora conta a última tecla, não o foco: só é "edição em curso" um campo
        // focado onde se escreveu há pouco. Um cursor esquecido deixa de bloquear,
        // e quem está mesmo a escrever continua protegido — a cada tecla a janela
        // recomeça.
        let lastTypedAt = 0;
        const noteTyping = () => { lastTypedAt = Date.now(); };
        document.addEventListener('keydown', noteTyping, true);
        document.addEventListener('input', noteTyping, true);

        const isEditing = () => {
            const el = document.activeElement;
            if (!el) return false;
            const tag = el.tagName;
            const inField = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || el.isContentEditable === true;

            return inField && (Date.now() - lastTypedAt) < LIVE_SYNC_TYPING_GRACE_MS;
        };

        const busy = () => pausedRef.current || visitsInFlight > 0 || isEditing();

        const check = async () => {
            if (cancelled || checkingRef.current || reloadingRef.current || busy()) return;
            // Sem assinatura (processo mock) não há nada para vigiar.
            if (!revisionRef.current) return;
            if (document.visibilityState === 'hidden') return;

            checkingRef.current = true;
            try {
                const { data } = await axios.get(route('process.detail.state', { processId }));
                if (cancelled || !data?.revision || data.revision === revisionRef.current) return;
                // A resposta demorou o que demorou: reavaliar antes de disparar,
                // porque entretanto pode ter começado uma gravação.
                if (busy()) return;
                reloadingRef.current = true;
                router.reload({
                    only: LIVE_SYNC_PROPS,
                    preserveScroll: true,
                    preserveState: true,
                    // Liberta a ronda seguinte aconteça o que acontecer (sucesso,
                    // erro ou cancelamento). Quem marca a assinatura como vista é
                    // a prop que vier nas props novas, não este callback.
                    onFinish: () => { reloadingRef.current = false; },
                });
            } catch {
                // Rede em baixo ou sessão expirada: cala-se e tenta à próxima.
                reloadingRef.current = false;
            } finally {
                checkingRef.current = false;
            }
        };

        const onVisibilityChange = () => {
            if (document.visibilityState === 'visible') check();
        };

        const timer = setInterval(check, LIVE_SYNC_POLL_MS);
        document.addEventListener('visibilitychange', onVisibilityChange);
        window.addEventListener('focus', check);

        return () => {
            cancelled = true;
            clearInterval(timer);
            offStart();
            offFinish();
            document.removeEventListener('keydown', noteTyping, true);
            document.removeEventListener('input', noteTyping, true);
            document.removeEventListener('visibilitychange', onVisibilityChange);
            window.removeEventListener('focus', check);
        };
    }, [processId]);
}

export default function Detail({ auth, processId = "12345678", from = null, filter = null, proposal = null, stages = [], issuers = [], showIssuers = true, creditManagers = [], showCreditManagers = false, unassignedCount = 0, permissions = {}, bankContacts = [], bankSendDraft = null, scheduledBankSends = [], bankEmailLogs = [], bankResponses = {}, banksDailyReminderTime = null, banksReminderInterval = 1, banksAutoRemindersEnabled = false, banksFirstSentAt = null, banksNextReminderOn = null, bankChoice = {}, banksRespondedAt = null, banksRespondedByName = null, showBanksCommunication = false, canSendDocumentsToBanks = false, processBankManagers = [], bankFines = [], clientReport = {}, ccDocuments = [], sharedRequiredDocuments = [], docsSubmitted = false, docsApproved = false, showOtherDocuments = false, importantDocuments = [], showSimulationMap = false, exclusiveBankColumn = null, stageIsTerminal = false, docsComplete = false, docsTotalCount = 0, docsValidation = null, docsRefreshDue = false, docsRefreshDueAt = null, isCoordinator = false, assignableUsers = [], gcOptions = [], partnerOptions = [], devDebug = {}, fineExtractionEnabled = false, lifeQuoteCoverages = "", stagePendingSideMap = {}, stateRevision = null, dpaCompositions = {}, timelineEnabled = false, notificationChannel = null }) {
    // LF-1494: «sócio-gerente» on a company process, «titular» otherwise.
    const holderNouns = useHolderNouns();
    // Modal "Enviar aos bancos" (aberto pelo botão "Enviar seleção para bancos"
    // do painel de documentos submetidos, com os documentos selecionados).
    const [bankModalOpen, setBankModalOpen] = useState(false);
    const [bankModalDocIds, setBankModalDocIds] = useState([]);
    const openBankModal = (ids) => { setBankModalDocIds(ids || []); setBankModalOpen(true); };

    // Pending side: automatic by default (backend syncs from the stage), but a
    // manual pin is always respected. Editable when the user has permission.
    // NOTE: the derived `pendingSide` lives just below the `currentStage` state,
    // because it now follows that (optimistic) stage — see the comment there.
    const pendingSideManual = !!proposal?.pending_side_manual;

    const updatePendingSide = (value, successMessage) => {
        if (!proposal?.id) return;
        router.patch(route('process.update-pending-side', { id: proposal.id }), { pending_side: value }, {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: successMessage, type: 'success' }),
            onError: () => handleToast({ message: 'Não foi possível atualizar a pendência.', type: 'error' }),
        });
    };

    const handlePendingSideSelect = (side) => updatePendingSide(side, 'Pendência definida manualmente.');
    const handlePendingSideAuto = () => updatePendingSide('Auto', 'Pendência automática (segue a etapa).');
    const [currentStage, setCurrentStage] = useState(proposal?.stage || "Novo");
    // Keep the stage indicator in sync with the server after a partial reload
    // (e.g. a docs resend that reopens the process), since useState only seeds
    // the initial value. Fires only when the server-confirmed stage changes, so
    // it never clobbers an unsaved local stage selection.
    useEffect(() => {
        setCurrentStage(proposal?.stage || "Novo");
    }, [proposal?.stage]);

    // The pending side auto-follows the stage (backend Proposal::STAGE_TO_PENDING_SIDE,
    // passed down as `stagePendingSideMap`). Saving a stage change is a slow
    // round-trip — updateStageFromDetail sends the stage-change notification
    // emails before redirect()->back(), which on sync-queue instances blocks the
    // response for seconds — so the server-confirmed pending_side lands well after
    // the stage card has already moved (it reads the local, optimistic
    // `currentStage`). That gap is exactly the "etapa lateral não atualiza sem F5"
    // report: the side looked stale until the response finally arrived / a reload.
    // To keep both cards in lockstep we derive the displayed side from the SAME
    // `currentStage`: in automatic mode a non-terminal stage shows its mapped side
    // immediately. A manual pin (side frozen by the user) or a terminal stage
    // (null in the map -> side frozen at close) always defers to the server value.
    const autoSideForCurrentStage = pendingSideManual
        ? null
        : (stagePendingSideMap?.[currentStage] ?? null);
    const pendingSide = autoSideForCurrentStage || proposal?.pending_side || "Cliente";

    const [isMobileMenuOpen, setIsMobileMenuOpen] = useState(false);
    const [isSaving, setIsSaving] = useState(false);
    const [isDeleteDialogOpen, setIsDeleteDialogOpen] = useState(false);
    const [isDeleting, setIsDeleting] = useState(false);

    // Check if user can delete processes (CEO or CreditManager)
    const canDeleteProcess = (() => {
        if (auth?.user?.roles && Array.isArray(auth.user.roles)) {
            return auth.user.roles.some(role => {
                const name = typeof role === 'string' ? role : role?.name;
                return name === 'CEO' || name === 'CreditManager';
            });
        }
        return false;
    })();

    // Default permissions if not provided
    const defaultPermissions = {
        canEditStage: false,
        canEditPriority: false,
        canEditPendingSide: false,
        canEditSimulationMap: false,
        canSetFinalStage: false,
        canSetBankStages: false,
        canDeleteDocuments: false,
        canEditFundingDetails: false,
        canEditAccountHolder: false,
        canAddAccountHolder: false,
        canAddProcessNote: false,
        canUploadDocuments: false,
        canViewDocuments: false,
        canReassign: false,
        canAssignGc: false,
        canAssignPartner: false,
    };
    const effectivePermissions = { ...defaultPermissions, ...permissions };

    // Terminal "Recusado RGPD" state — the proposal is dead due to the
    // consent record. The detail page renders a banner and hides the stage
    // editor so the user sees a clear "this is over" signal. Backend
    // permissions already deny edits for this stage; this is the UI mirror.
    const isRgpdRejected = proposal?.stage === 'Recusado RGPD';
    const rgpdConsent = proposal?.rgpdConsent;
    const rgpdConsentsByHolder = proposal?.rgpdConsentsByHolder || [];
    // #691 F3: effective «Extrair dados do CC» state (flag + per-titular RGPD consent).
    const citizenCardOcr = proposal?.citizenCardOcr ?? null;
    const docsRequest = proposal?.docsRequest || {};
    // LF-1460 — documentos do imóvel para a avaliação (null sem acesso aos documentos).
    const propertyDocsRequest = proposal?.propertyDocsRequest || null;
    const showPropertyDocs = !!propertyDocsRequest && propertyDocsRequest.applies !== false && (
        !!propertyDocsRequest.requested_at_formatted
        || proposal?.stage === 'Banco Selecionado'
        || (propertyDocsRequest.slots || []).some((s) => (s.files || []).length > 0)
    );
    // Identify which specific holder rejected (or expired) — needed so the
    // banner reads "2º titular (Maria) recusou em..." instead of generic.
    const rejectedHolderConsent = rgpdConsentsByHolder.find(c => c.status === 'rejected');
    const rgpdRejectionDate = rejectedHolderConsent?.rejected_at_formatted
        || rgpdConsent?.rejected_at_formatted
        || '';
    const rejectedHolderLabel = rejectedHolderConsent
        ? `${rejectedHolderConsent.holder_label || `${rejectedHolderConsent.is_first_holder ? '1º' : '2º'} titular`} (${rejectedHolderConsent.holder_name})`
        : 'O cliente';
    // Three distinct paths land in "Recusado RGPD" — backend tells us which
    // one so the banner doesn't fall back to the wrong copy (specifically the
    // "7 days timeout" line, which is misleading when the client actually
    // withdrew after signing).
    const rgpdRejectionKind = proposal?.rgpdRejectionKind;
    const rgpdRejectionReason = (() => {
        switch (rgpdRejectionKind) {
            case 'withdrawn_post_acceptance':
                return `${rejectedHolderLabel} aceitou o RGPD e depois retirou o consentimento`;
            case 'rejected_pre_acceptance':
                return `${rejectedHolderLabel} recusou o consentimento RGPD antes de aceitar`;
            case 'expired_timeout':
                return `${rejectedHolderLabel} não confirmou o consentimento RGPD dentro do prazo de 7 dias`;
            default:
                // Fallback for legacy data without the new flag.
                return (rejectedHolderConsent?.rejected_explicit ?? rgpdConsent?.rejected_explicit)
                    ? `${rejectedHolderLabel} recusou o consentimento RGPD`
                    : `${rejectedHolderLabel} não confirmou o consentimento RGPD dentro do prazo de 7 dias`;
        }
    })();

    // Helper to look up the per-holder consent by holder id.
    const getRgpdConsentForHolder = (holderId) =>
        rgpdConsentsByHolder.find(c => c.account_holder_id === holderId) || null;

    // LF-1494: on a company process with documents paused, nothing moves the
    // process on once every managing partner has signed; say so instead of
    // leaving «RGPD enviado» looking stuck.
    const rgpdAllSigned = rgpdConsentsByHolder.length > 0
        && rgpdConsentsByHolder.every((c) => c.status === 'signed');
    const pausedRgpdComplete = !!proposal?.fundingProposal?.documents_paused && rgpdAllSigned;
    // Published type, every holder signed, no request ever sent (it was paused
    // when they signed): the stage card offers the first send.
    const docsRequestPending = !proposal?.fundingProposal?.documents_paused && rgpdAllSigned && !docsRequest.has_token;

    // Top-of-page status banner — surfaces what (if anything) needs attention
    // without forcing the consultor to scroll to the holder cards. Holder names
    // inside the message are rendered as clickable links that smooth-scroll to
    // the matching card. Returns null when the proposal is in a terminal state.
    const proposalStatusBanner = (() => {
        // LF-100125: um processo de crédito sem ficha de financiamento (sem
        // linha em funding_proposals) ou sem titulares abre em vez de dar 500 —
        // mas tem de o dizer em voz alta, antes de qualquer estado de RGPD/
        // documentos (que, sem titulares, seria mudo) e mesmo numa etapa
        // terminal: é um problema de dados, não de fluxo.
        const integrity = holdersIntegrityBanner({ fundingProposal: proposal?.fundingProposal });
        if (integrity) return integrity;

        const terminalStages = ['Recusado RGPD', 'Escriturado', 'Cancelado', 'Descontinuado'];
        if (terminalStages.includes(proposal?.stage)) return null;

        const missing = rgpdConsentsByHolder.filter(c => c.status === 'missing');
        const active = rgpdConsentsByHolder.filter(c => c.status !== 'missing');

        // Helper used everywhere; we always disambiguate holders by 1º/2º when
        // more than one exists on the proposal (regardless of which subset
        // we're listing right now).
        const totalHolders = rgpdConsentsByHolder.length;
        const labelFor = (c) =>
            (totalHolders > 1 ? `${c.holder_label || (c.is_first_holder ? '1º titular' : '2º titular')} (${c.holder_name})` : c.holder_name);

        // Case: every holder is missing a consent record. Two very different
        // situations share this shape and the message must not confuse them
        // (LF-100141): a LEGACY process predates the flow and is handled
        // manually; a NON-legacy one should have consents and the dispatch
        // silently no-opped — the remedy there is the opposite: move the
        // process to «RGPD enviado», which creates and sends the missing
        // requests. isLegacyProcess comes from the backend and reads the
        // explicit rgpd_consent_flow_exempt column.
        if (active.length === 0 && missing.length > 0) {
            const isLegacy = !!proposal?.isLegacyProcess;
            return {
                tone: 'orange',
                icon: '⚠️',
                title: 'Sem pedido de RGPD',
                render: (HolderLink) => (
                    <>
                        {missing.map((c, idx) => (
                            <span key={c.account_holder_id}>
                                {idx > 0 ? (idx === missing.length - 1 ? ' e ' : ', ') : ''}
                                <HolderLink holderId={c.account_holder_id} label={labelFor(c)} />
                            </span>
                        ))}
                        {' '}{missing.length > 1 ? 'não receberam' : 'não recebeu'} pedido de consentimento RGPD.
                        {isLegacy ? (
                            <>
                                {' '}Este processo é <strong>anterior ao fluxo de RGPD e documentos online</strong>, por isso
                                o pedido de RGPD <strong>não pode ser enviado nem reenviado pela plataforma</strong> — o
                                consentimento e a documentação têm de ser tratados <strong>manualmente</strong> com o cliente.
                            </>
                        ) : (
                            <>
                                {' '}Este processo <strong>devia ter consentimentos e não tem nenhum</strong> — o pedido
                                não chegou a ser criado. Move o processo para a etapa <strong>«RGPD enviado»</strong> para
                                criar e enviar os pedidos em falta; até lá, o processo <strong>não pode avançar</strong> e a
                                página de documentos do cliente fica bloqueada.
                            </>
                        )}
                    </>
                ),
            };
        }

        if (active.length === 0) return null;

        // Helper: builds an inline list of holder links separated by "e" or ";".
        const renderHolderList = (HolderLink, consents, separator = ' e ') =>
            consents.map((c, idx) => (
                <span key={c.account_holder_id}>
                    {idx > 0 ? separator : ''}
                    <HolderLink holderId={c.account_holder_id} label={labelFor(c)} />
                </span>
            ));

        // Optional preamble shown when SOME (not all) holders have no consent
        // record. Appended to whichever active-state banner we end up returning,
        // and escalates the banner's tone to orange so the mixed-state risk is
        // visible at a glance. Built once and re-used in each return below.
        const wrapWithMissing = (banner) => {
            if (missing.length === 0) return banner;
            const origRender = banner.render;
            return {
                ...banner,
                tone: 'orange',
                icon: '⚠️',
                title: 'RGPD incompleto',
                render: (HolderLink) => (
                    <>
                        {missing.map((c, idx) => (
                            <span key={c.account_holder_id}>
                                {idx > 0 ? (idx === missing.length - 1 ? ' e ' : ', ') : ''}
                                <HolderLink holderId={c.account_holder_id} label={labelFor(c)} />
                            </span>
                        ))}
                        {' '}{missing.length > 1 ? 'não têm' : 'não tem'} pedido de RGPD registado
                        {proposal?.isLegacyProcess ? (
                            <>
                                {' '}— parte <strong>anterior ao fluxo online</strong>, que tem de ser tratada{' '}
                                <strong>manualmente</strong> com o cliente (não é possível enviar o RGPD pela plataforma).
                            </>
                        ) : (
                            <>
                                {' '}— o pedido em falta tem de ser <strong>criado e enviado</strong> (mover o processo
                                para <strong>«RGPD enviado»</strong>) antes de o processo poder avançar.
                            </>
                        )}{' '}
                        {origRender(HolderLink)}
                    </>
                ),
            };
        };

        const issues = active.filter(c => c.status === 'email_invalid' || c.status === 'superseded');
        if (issues.length > 0) {
            const okSigned = active.filter(c => c.status === 'signed');
            return wrapWithMissing({
                tone: 'orange',
                icon: '⚠️',
                title: 'RGPD bloqueado',
                render: (HolderLink) => (
                    <>
                        {issues.map((c, idx) => (
                            <span key={c.account_holder_id}>
                                {idx > 0 ? ' ' : ''}
                                <HolderLink holderId={c.account_holder_id} label={labelFor(c)} />
                                {c.status === 'email_invalid'
                                    ? ' — o pedido não foi enviado; confirma o email e reenvia.'
                                    : ' — email alterado, o pedido anterior está obsoleto.'}
                            </span>
                        ))}
                        {okSigned.length > 0 && (
                            <>
                                {' '}
                                {okSigned.map((c, idx) => (
                                    <span key={c.account_holder_id}>
                                        {idx > 0 ? ' ' : ''}
                                        <HolderLink holderId={c.account_holder_id} label={labelFor(c)} />
                                        {' '}já assinou em {c.signed_at_formatted}.
                                    </span>
                                ))}
                            </>
                        )}
                        {' '}Corrige os dados do {holderNouns.one} afetado e reenvia.
                    </>
                ),
            });
        }

        const pending = active.filter(c => c.status === 'pending');
        const signed = active.filter(c => c.status === 'signed');
        const rejected = active.filter(c => c.status === 'rejected');
        if (rejected.length > 0) return null;

        if (pending.length > 0) {
            if (signed.length === 0) {
                const verb = pending.length > 1 ? 'ainda não assinaram' : 'ainda não assinou';
                return wrapWithMissing({
                    tone: 'yellow',
                    icon: '🟡',
                    title: 'RGPD pendente',
                    render: (HolderLink) => (
                        <>
                            {renderHolderList(HolderLink, pending)} {verb} o consentimento.
                        </>
                    ),
                });
            }
            const verb = pending.length > 1 ? 'falta assinarem' : 'falta assinar';
            return wrapWithMissing({
                tone: 'yellow',
                icon: '🟡',
                title: 'RGPD parcial',
                render: (HolderLink) => (
                    <>
                        {signed.map((c, idx) => (
                            <span key={c.account_holder_id}>
                                {idx > 0 ? '; ' : ''}
                                <HolderLink holderId={c.account_holder_id} label={labelFor(c)} />
                                {' '}já assinou em {c.signed_at_formatted}
                            </span>
                        ))}
                        . {renderHolderList(HolderLink, pending)} {verb}.
                    </>
                ),
            });
        }

        // All active consents signed — fall through to docs state.
        if (docsRequest?.approved_at_formatted) {
            return wrapWithMissing({
                tone: 'green',
                icon: '✅',
                title: 'Documentação validada',
                render: () => (
                    <>Documentação aprovada em {docsRequest.approved_at_formatted}. Processo segue para a fase seguinte.</>
                ),
            });
        }

        if (docsRequest?.submitted_at_formatted) {
            // The client may submit with slots still empty, so say which it was.
            // Without slot info (total 0) neither wording is safe — stay neutral.
            const submittedScope = docsTotalCount > 0
                ? (docsComplete ? 'todos os documentos ' : 'alguns documentos ')
                : '';
            return wrapWithMissing({
                // Same tone as the preceding "Documentos pendentes" banner: the
                // process is still waiting on the credit team, not resolved.
                tone: 'yellow',
                icon: '🟡',
                title: 'Documentos para validar',
                render: () => (
                    <>
                        Cliente submeteu {submittedScope}em {docsRequest.submitted_at_formatted}.{' '}
                        <button
                            type="button"
                            onClick={scrollToDocsSection}
                            className="underline font-semibold hover:opacity-80 cursor-pointer"
                        >
                            Aprova ou rejeita na secção abaixo.
                        </button>
                    </>
                ),
            });
        }

        if (docsRequest?.send_failed) {
            return wrapWithMissing({
                tone: 'orange',
                icon: '⚠️',
                title: 'Pedido de documentos não foi enviado',
                render: () => (
                    <>O email com o pedido de documentos falhou no envio. Reenvia o pedido no card de cada titular, em "Documentos".</>
                ),
            });
        }

        if (docsRequest?.has_token) {
            // The request goes to the first holder only — one token covers both
            // holders' documents — so the shortcut lands on his card, where the
            // status and the resend button live.
            const bannerHolders = proposal?.fundingProposal?.accountHolders || [];
            const firstHolderId = bannerHolders
                .find((h) => h.first_holder === true || h.first_holder === 1 || h.first_holder === '1')?.id;
            // With more than one holder, spell out why only the 1st is being
            // waited on — otherwise it reads as if the 2nd was forgotten.
            const hasOtherHolders = bannerHolders.length > 1;
            return wrapWithMissing({
                tone: 'yellow',
                icon: '🟡',
                title: 'Documentos pendentes',
                render: () => (
                    <>
                        Pedido enviado em {docsRequest.sent_at_formatted || '—'}.{' '}
                        <button
                            type="button"
                            onClick={() => (firstHolderId ? scrollToHolder(firstHolderId) : scrollToDocsSection())}
                            className="underline font-semibold hover:opacity-80 cursor-pointer"
                        >
                            Aguarda submissão pelo 1º titular.
                        </button>
                        {hasOtherHolders ? (
                            <> O pedido é único e foi enviado só ao 1º titular — cobre os documentos de todos os titulares, por isso não há nada a aguardar dos restantes.</>
                        ) : null}
                    </>
                ),
            });
        }

        return null;
    })();

    // Check if this is a public submission (no creator)
    const isPublicSubmission = !proposal?.creator;

    // Get real data from proposal prop - don't anonymize creator/supervisor
    const consultantData = proposal?.creator || {
        name: "N/A",
        phone: "N/A",
        email: "N/A"
    };

    const superiorData = proposal?.supervisor || {
        name: "N/A",
        phone: "N/A",
        email: "N/A",
        role: null
    };
    // Há superior hierárquico resolvido? (backend só o devolve quando existe na
    // cadeia). Usado para mostrar o cartão também em processos vindos do site,
    // depois de terem um responsável atribuído.
    const hasSuperior = !!proposal?.supervisor?.name;
    // LF-289: DE e DDJ da cadeia do responsável, sob o cartão do superior.
    const superiorExtraPeople = [
        proposal?.supervisor?.team_director && { label: 'DE', ...proposal.supervisor.team_director },
        proposal?.supervisor?.district_director && { label: 'DDJ', ...proposal.supervisor.district_director },
    ].filter(Boolean);

    // Gestor(a) de Crédito ASSIGNED to this process (LF-148) — rendered as its
    // own card so she never masquerades as "Superior Hierárquico" (issue 290).
    // null = nobody assigned yet, rendered as "Por atribuir".
    const gcManagerData = proposal?.gcManager || null;
    const gcAssignmentHistory = proposal?.gcAssignmentHistory || [];
    const businessPartnerData = proposal?.businessPartner || null;
    // "GC: {nome}" badge so the Super Gestor(a) instantly spots processes
    // assigned to a Gestor(a) de Crédito (issue 291; assignment-driven since LF-148).
    const gcTeamName = proposal?.gcTeamName || null;

    // The header used to print the `processId` prop, which is whatever the URL
    // carried — and every link into this page is built from the id, so a
    // perfectly numbered process still announced itself as "N° GC 262". The
    // proposal payload already resolves number-then-id; use that. The id stays
    // as the last resort for the insurance side, which carries no LFS number.
    const displayNumber = proposal?.number || proposal?.processId || processId;

    // Check if there is an assigned responsible person
    const hasResponsible = !!proposal?.responsible;
    // Check if the responsible person is the same as the submitter
    const responsibleIsSubmitter = hasResponsible && !!(proposal?.responsible?.id && proposal?.creator?.id && proposal.responsible.id === proposal.creator.id);

    const fundingProposal = proposal?.fundingProposal || {};
    // Guarda a função que gera o PDF do mapa (registada pelo SimulationMapCard),
    // para o relatório ao cliente o poder anexar. O PDF do seguro de vida
    // (LF-1099) e o picker de análise de FINEs (LF-1108) registam-se da mesma
    // forma — vivem no SimulationMapCard, mas são disparados do BanksProcessCard.
    const mapPdfBlobRef = useRef(null);
    const mapScenarioIdxRef = useRef(0);
    const insurancePdfBlobRef = useRef(null);
    // LF-100233 — flush do autosave do mapa, exposto pelo SimulationMapCard.
    const mapFlushSaveRef = useRef(null);
    const sendFineWarningsRef = useRef(null);
    // LF-100233 — nomes dos bancos órfãos (FINE apagada), também expostos pelo
    // SimulationMapCard. Estado (não ref) porque alimenta o aviso âmbar do
    // BanksProcessCard, que precisa de re-renderizar quando isto muda.
    const [orphanedBankNames, setOrphanedBankNames] = useState([]);
    const fineAnalyzerRef = useRef(null);
    const fineActionsRef = useRef(null);
    const [fineAnalyzing, setFineAnalyzing] = useState(false);
    const [fineAnalyzeError, setFineAnalyzeError] = useState(null);
    // LF-100855 — os valores seguem CRUS («150000.00»): o input de edição usa-os
    // tal e qual e o cartão só de leitura formata-os com o formatEuros, o mesmo
    // do imobiliário («150 000,00 €»). Antes iam como «150000.00€».
    const fundingAmount = (v) => (v ? parseFloat(v).toFixed(2) : "");
    const detailsData = {
        financingType: fundingProposal.financing_type || "",
        notes: fundingProposal.notes || "",
        downPayment: fundingAmount(fundingProposal.down_payment),
        loanCapital: fundingAmount(fundingProposal.loan_capital),
        acquisitionValue: fundingAmount(fundingProposal.acquisition_value),
        acquisitionValueSubmitted: fundingAmount(fundingProposal.acquisition_value_submitted),
        companyName: fundingProposal.company_name || "",
        companyNif: fundingProposal.company_nif || "",
        companyEmail: fundingProposal.company_email || "",
    };

    // Get account holders (first_holder can be 1/0 or "1"/"0" depending on serialization/env)
    const accountHolders = fundingProposal.accountHolders || [];
    const isFirstHolder = (h) => h.first_holder === true || h.first_holder === 1 || h.first_holder === '1';
    const isSecondHolder = (h) => h.first_holder === false || h.first_holder === 0 || h.first_holder === '0';
    const holder1Data = accountHolders.find(isFirstHolder) || {
        id: null,
        holderName: "N/A",
        name: "N/A",
        email: "",
        phone: "",
        birth_date: null,
        documents: []
    };
    const holder2Data = accountHolders.find(isSecondHolder) || {
        id: null,
        holderName: "N/A",
        name: "N/A",
        email: "",
        phone: "",
        birth_date: null,
        documents: []
    };

    // Add documents to holders if they exist
    if (holder1Data.id && holder1Data.documents) {
        holder1Data.documents = holder1Data.documents;
    }
    if (holder2Data.id && holder2Data.documents) {
        holder2Data.documents = holder2Data.documents;
    }

    const hasSecondHolder = !!holder2Data.id;
    // LF-1494: on a company process the holders are the managing partners, as
    // many as the company has; every other process has at most a 2nd holder.
    const isCompanyProcess = isCompanyFinancingType(proposal?.fundingProposal?.financing_type);
    const otherHolders = isCompanyProcess
        ? accountHolders.filter(isSecondHolder)
        : (holder2Data.id ? [holder2Data] : []);
    // Every holder with the label the document panels show: «Sócio-gerente N»
    // on a company process, «1º/2º Titular» otherwise.
    const labeledHolders = [
        ...(holder1Data.id ? [{ holder: holder1Data, label: isCompanyProcess ? 'Sócio-gerente 1' : '1º Titular' }] : []),
        ...otherHolders.map((h, i) => ({ holder: h, label: isCompanyProcess ? `Sócio-gerente ${i + 2}` : '2º Titular' })),
    ];

    // The "Documentos comuns" section only makes sense with two holders (to
    // distinguish shared docs from each holder's). With a single holder there is
    // nothing to distinguish, so the shared required documents are folded into
    // that holder's list instead.
    // More than one person (a 2º titular, or managing partners 2..N).
    const multiHolder = labeledHolders.length > 1;
    const holder1RequiredDocuments = multiHolder
        ? (holder1Data.required_documents || [])
        : [...(holder1Data.required_documents || []), ...sharedRequiredDocuments];

    // Lista unificada para o painel "Documentos Submetidos pelo Cliente":
    // funde as categorias pedidas de ambos os titulares + comuns por título,
    // juntando os ficheiros e recalculando o estado agregado da categoria.
    // Constrói a lista de categorias (com estado agregado) a partir de um conjunto
    // de linhas de checklist. Funde por título e ordena.
    const buildCategoriesFrom = (rows) => {
        const byTitle = new Map();
        for (const r of (rows || [])) {
            if (!byTitle.has(r.title)) {
                byTitle.set(r.title, { title: r.title, subtitle: r.subtitle, is_required: !!r.is_required, is_cc_slot: !!r.is_cc_slot, order: r.order ?? 999, files: [] });
            }
            byTitle.get(r.title).files.push(...(r.files || []));
        }
        return [...byTitle.values()]
            .map((c) => {
                const active = c.files.filter((f) => !f.purged);
                // Same rule as the backend's checklist rows: identification kept
                // on file is excluded, and staff uploads (outside_cycle) count as
                // implicitly approved — the client emailed them to the GC, so
                // they are never "por validar" and never drag the category
                // (client decision 19/08).
                const counted = active.filter((f) => !f.identity_only);
                let status = 'nao_submetido';
                if (counted.length) {
                    const st = counted.map((f) => (f.outside_cycle ? 'approved' : (f.review_status || 'pending')));
                    if (st.includes('rejected')) status = 'rejected';
                    else if (!st.includes('pending')) status = 'approved';
                    else status = 'pending';
                }
                return { ...c, category_status: status };
            })
            .sort((a, b) => citizenCardFirst(a, b) || a.order - b.order);
    };

    // Identity type per titular, and whether this process was registered with
    // identification at all. The client never uploads identification — only the
    // agent does, when creating the process — so a process created without it
    // never shows the panel. The flag lives on the titular, so it survives the
    // files being deleted and the agent can always put them back.
    const identityTypeByHolder = useMemo(() => {
        const map = new Map();
        for (const g of (ccDocuments || [])) {
            if (g.identity_document_type) map.set(g.titular_id, g.identity_document_type);
        }
        return map;
    }, [ccDocuments]);

    const hasIdentityDocuments = identityTypeByHolder.size > 0;

    // Re-uploading identification is the agent's job and only makes sense while
    // the client has not submitted (after that the panel is for validation) and
    // the process is still open.
    const canManageIdentity = !docsSubmitted
        && !stageIsTerminal
        && !!effectivePermissions.canEditAccountHolder;

    // Grupos por titular para o painel "Documentos Submetidos pelo Cliente".
    // Com 2 titulares → 1º Titular / 2º Titular (+ Documentos Comuns, se houver).
    // Com 1 titular → um único grupo (holder1 já funde os comuns).
    const docGroups = useMemo(() => {
        const groups = [];
        // holderId travels with the group: uploading identification is per titular
        // and per side, so the card must know who the column belongs to.
        if (isCompanyProcess) {
            // LF-1494: one group per managing partner, «Sócio-gerente N».
            labeledHolders.forEach(({ holder, label }) => groups.push({ label, holderId: holder.id, identityType: identityTypeByHolder.get(holder.id), categories: buildCategoriesFrom(holder.required_documents) }));
            if ((sharedRequiredDocuments || []).length) {
                groups.push({ label: 'Documentos Comuns', categories: buildCategoriesFrom(sharedRequiredDocuments) });
            }
        } else if (hasSecondHolder) {
            groups.push({ label: '1º Titular', holderId: holder1Data.id, identityType: identityTypeByHolder.get(holder1Data.id), categories: buildCategoriesFrom(holder1Data.required_documents) });
            groups.push({ label: '2º Titular', holderId: holder2Data.id, identityType: identityTypeByHolder.get(holder2Data.id), categories: buildCategoriesFrom(holder2Data.required_documents) });
            if ((sharedRequiredDocuments || []).length) {
                groups.push({ label: 'Documentos Comuns', categories: buildCategoriesFrom(sharedRequiredDocuments) });
            }
        } else {
            groups.push({ label: null, holderId: holder1Data.id, identityType: identityTypeByHolder.get(holder1Data.id), categories: buildCategoriesFrom(holder1RequiredDocuments) });
        }
        return groups.filter((g) => g.categories.length > 0);
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [hasSecondHolder, holder1Data.id, holder1Data.required_documents, holder2Data.id, holder2Data.required_documents, sharedRequiredDocuments, holder1RequiredDocuments, identityTypeByHolder, isCompanyProcess, accountHolders]);

    // When each bank last heard from this process. bankEmailLogs arrives newest
    // first, so the first row per bank is the latest one.
    const lastBankSendByName = useMemo(() => {
        const out = {};
        for (const log of (bankEmailLogs || [])) {
            // A failed attempt (LF-1118) is not something the bank "heard".
            if (log.failed) continue;
            // By the bank's current registry name (LF-100133).
            const name = log.current_bank_name || log.bank_name;
            if (name && !out[name]) out[name] = log.sent_at_formatted;
        }
        return out;
    }, [bankEmailLogs]);

    // Flat list of the files already on the process, for the bank compose box
    // to attach without a fresh upload (LF-356). Same files the documents panel
    // shows, minus the purged ones; the label carries the category so two
    // "documento.pdf" from different checklists stay distinguishable.
    const bankAttachableDocuments = useMemo(() => {
        const seen = new Set();
        const out = [];
        for (const group of docGroups) {
            for (const category of group.categories || []) {
                for (const file of category.files || []) {
                    if (!file?.id || file.purged || seen.has(file.id)) continue;
                    seen.add(file.id);
                    out.push({
                        id: file.id,
                        name: file.name || category.title,
                        // Split out, not only pre-joined: the picker groups by
                        // holder and drops the type when the name already says
                        // it, and it can do neither from the joined string.
                        // `category` stays for whoever still wants one label.
                        type: category.title,
                        holder: group.label || null,
                        category: [group.label, category.title].filter(Boolean).join(' · '),
                    });
                }
            }
        }
        // LF-1460 — os documentos do imóvel (para pedir a avaliação) vão ao
        // banco por aqui, com o seu grupo «Imóvel». Fora do docGroups de
        // propósito: esse alimenta o painel de validação, e estes não se validam.
        for (const slot of (propertyDocsRequest?.slots || [])) {
            for (const file of (slot.files || [])) {
                if (!file?.id || file.purged || seen.has(file.id)) continue;
                seen.add(file.id);
                out.push({
                    id: file.id,
                    name: file.name || slot.title,
                    type: slot.title,
                    holder: 'Imóvel',
                    category: ['Imóvel', slot.title].join(' · '),
                });
            }
        }
        return out;
    }, [docGroups, propertyDocsRequest]);

    // Lista fundida (todas as categorias) — usada pela lista "Documentos carregados".
    const submittedCategories = useMemo(
        () => buildCategoriesFrom([
            ...labeledHolders.flatMap(({ holder }) => holder.required_documents || []),
            ...sharedRequiredDocuments,
        ]),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [accountHolders, isCompanyProcess, sharedRequiredDocuments]
    );

    // Opções para o "Outros Documentos": categorias (slot) únicas por id + titulares.
    const docCategoryOptions = useMemo(() => {
        const src = [
            ...labeledHolders.flatMap(({ holder }) => holder.required_documents || []),
            ...sharedRequiredDocuments,
        ];
        const byId = new Map();
        for (const r of src) {
            if (r.required_document_id && !byId.has(r.required_document_id)) {
                // is_per_holder decides where the upload is filed: a shared
                // category is stored with no titular (both the checklist and the
                // client's page group it under "reqId:null"), so sending one
                // would hide the file from every list.
                byId.set(r.required_document_id, { id: r.required_document_id, title: r.title, is_per_holder: r.is_per_holder !== false, is_cc_slot: !!r.is_cc_slot });
            }
        }
        let opts = [...byId.values()].sort(citizenCardFirst);
        // LF-253: quem só pode submeter (o Consultor, canViewDocuments=false) não
        // carrega identificação por aqui — o slot do Cartão de Cidadão encaminha
        // para cc-documents.upload, vedado à rede comercial (403 → 500). Fica fora
        // da lista para não oferecer um upload que falharia.
        if (!effectivePermissions.canViewDocuments) {
            opts = opts.filter((c) => !c.is_cc_slot);
        }
        return opts;
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [accountHolders, isCompanyProcess, sharedRequiredDocuments, effectivePermissions.canViewDocuments]);

    const docHolderOptions = useMemo(
        () => labeledHolders.map(({ holder, label }) => ({ id: holder.id, label })),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [labeledHolders.map(({ holder, label }) => `${holder.id}:${label}`).join('|')]
    );

    // How many files each category already holds, per titular, so the upload can
    // warn before piling more on top. Shared categories are keyed 'shared'.
    const docCategoryCounts = useMemo(() => {
        const counts = {};
        const add = (rows, holderKey) => {
            for (const r of (rows || [])) {
                if (!r.required_document_id) continue;
                const key = `${r.required_document_id}:${holderKey}`;
                counts[key] = (counts[key] || 0) + (r.files || []).filter((f) => !f.purged).length;
            }
        };
        labeledHolders.forEach(({ holder }) => add(holder.required_documents, holder.id));
        add(sharedRequiredDocuments, 'shared');
        return counts;
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [accountHolders, isCompanyProcess, sharedRequiredDocuments]);

    // Identification is not an ordinary category: it is stored encrypted, split by
    // side, and re-uploading a side replaces it. The card needs to know which slot
    // is the identification one and what each titular already has.
    const identityCategoryId = useMemo(
        () => docCategoryOptions.find((c) => c.is_cc_slot)?.id ?? null,
        [docCategoryOptions]
    );

    const identitySlotsByHolder = useMemo(() => {
        const map = {};
        for (const g of (ccDocuments || [])) {
            const type = g.identity_document_type || 'cc';
            const sides = {};
            for (const d of (g.documents || [])) {
                const side = d.document_side || d.cc_side || 'single';
                if (!d.purged) sides[side] = d.name;
            }
            map[g.titular_id] = { type, sides };
        }
        return map;
    }, [ccDocuments]);

    // Lista "Documentos carregados" (em baixo, no card "Outros Documentos").
    // Mostra APENAS o que foi inserido por esta aba (pela staff) — não os
    // documentos submetidos pelo cliente:
    //  - anexos livres (document_type='other', sem categoria);
    //  - ficheiros associados a uma categoria mas carregados pela staff
    //    (created_by preenchido) — estes também aparecem em cima para validação.
    const otherDocuments = useMemo(() => {
        // Each row says who the document belongs to. The titular is not on the
        // file payload, so it is read from the source it was grouped under —
        // hence building from the three checklists instead of the merged
        // submittedCategories, which folds all holders into one list by title.
        const holderLabel = (prefix, holder) => {
            const name = holder?.holderName || holder?.name;
            return name && name !== 'N/A' ? `${prefix} · ${name}` : prefix;
        };
        const holder1Label = holderLabel(labeledHolders[0]?.label || '1º Titular', holder1Data);
        const others = labeledHolders.slice(1).map(({ holder, label }) => ({ holder, label: holderLabel(label, holder) }));

        // clientVisible drives the delete warning: only files filed under a
        // checklist category reach the client's upload page (the public page
        // filters on funding_required_document_id).
        const tag = (docs, label) => (docs || [])
            .filter((d) => !d.purged)
            .map((d) => ({ id: d.id, name: d.name, holderLabel: label, categoryLabel: null, clientVisible: false }));
        const freeAttachments = [
            ...tag(holder1Data.documents, holder1Label),
            ...others.flatMap(({ holder, label }) => tag(holder.documents, label)),
        ];

        const staffUploads = (rows, label) => (rows || []).flatMap((r) =>
            (r.files || [])
                .filter((f) => !f.purged && f.created_by) // só os carregados pela staff
                .map((f) => ({ id: f.id, name: f.name || f.label, holderLabel: label, categoryLabel: r.title, clientVisible: true }))
        );
        const staffUploadsInSlots = [
            ...staffUploads(holder1Data.required_documents, holder1Label),
            ...others.flatMap(({ holder, label }) => staffUploads(holder.required_documents, label)),
            // Shared documents have no titular of their own; with a single
            // holder everything is his, so they carry his label instead.
            ...staffUploads(sharedRequiredDocuments, multiHolder ? 'Documentos Comuns' : holder1Label),
        ];

        const seen = new Set();
        return [...staffUploadsInSlots, ...freeAttachments].filter((d) => {
            if (seen.has(d.id)) return false;
            seen.add(d.id);
            return true;
        });
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [holder1Data, holder2Data, hasSecondHolder, sharedRequiredDocuments, accountHolders, isCompanyProcess]);

    // Process notes
    const [processNotes, setProcessNotes] = useState(
        typeof proposal?.process_notes === 'string' ? proposal.process_notes : ""
    );

    // Track which holder's RGPD resend button is in-flight, so we can show a
    // spinner state and disable it. Object shape: { [holderId]: true }.
    const [rgpdResending, setRgpdResending] = useState({});
    const handleRgpdResend = useCallback((holderId) => {
        if (!proposal?.id || !holderId) return;
        setRgpdResending(prev => ({ ...prev, [holderId]: true }));
        router.post(
            route('process.holder.rgpd-resend', { proposalId: proposal.id, holderId }),
            {},
            {
                preserveScroll: true,
                preserveState: false,
                onFinish: () => {
                    setRgpdResending(prev => ({ ...prev, [holderId]: false }));
                },
                // A frase vem do servidor porque só ele sabe o que saiu mesmo: a
                // linha por baixo do botão é uma previsão, e um envio ainda pode
                // ser recusado pela Meta depois de a página a ter escrito.
                onSuccess: (page) => handleToast(resendToast(page, 'Pedido de RGPD reenviado ao cliente')),
                onError: (errors) => handleToast({ message: errors?.rgpd_resend || 'Falha ao reenviar pedido de RGPD', type: 'error' }),
            }
        );
    }, [proposal?.id]);

    // Removing a titular who was added mid-process — the way back when he
    // refuses the RGPD or never signs. Only ever offered on a titular carrying
    // added_at; the backend refuses it for the original ones.
    const [holderRemoving, setHolderRemoving] = useState({});
    const [holderToRemove, setHolderToRemove] = useState(null);
    const handleRemoveHolder = useCallback((holderId) => {
        if (!proposal?.id || !holderId) return;
        setHolderToRemove(null);
        setHolderRemoving(prev => ({ ...prev, [holderId]: true }));
        router.delete(
            route('process.remove-holder', { proposalId: proposal.id, holderId }),
            {
                preserveScroll: true,
                preserveState: false,
                onFinish: () => setHolderRemoving(prev => ({ ...prev, [holderId]: false })),
                onSuccess: () => handleToast({ message: `${holderNouns.One} removido do processo`, type: 'success' }),
                onError: (errors) => handleToast({
                    message: `Não foi possível remover o ${holderNouns.one}`,
                    description: Object.values(errors || {})[0],
                    type: 'error',
                }),
            }
        );
    }, [proposal?.id]);

    // Which holder's RGPD consent proof modal is currently open (null = closed).
    const [rgpdProofConsent, setRgpdProofConsent] = useState(null);

    const [docsResending, setDocsResending] = useState(false);
    const handleDocsResend = useCallback(() => {
        if (!proposal?.id) return;
        setDocsResending(true);
        router.post(
            route('process.docs-request.resend', { proposalId: proposal.id }),
            {},
            {
                preserveScroll: true,
                preserveState: false,
                onFinish: () => setDocsResending(false),
                onSuccess: (page) => handleToast(resendToast(page, 'Pedido de documentos reenviado ao cliente')),
                onError: (errors) => handleToast({ message: errors?.docs_resend || 'Falha ao reenviar pedido de documentos', type: 'error' }),
            }
        );
    }, [proposal?.id]);

    // The first send of a request that never went out (see ProcessStageCard):
    // the same endpoint, a first-send message.
    const handleDocsFirstSend = useCallback(() => {
        if (!proposal?.id) return;
        setDocsResending(true);
        router.post(
            route('process.docs-request.resend', { proposalId: proposal.id }),
            {},
            {
                preserveScroll: true,
                preserveState: false,
                onFinish: () => setDocsResending(false),
                onSuccess: (page) => handleToast(resendToast(page, 'Pedido de documentos enviado ao cliente')),
                onError: (errors) => handleToast({ message: errors?.docs_resend || 'Falha ao enviar o pedido de documentos', type: 'error' }),
            }
        );
    }, [proposal?.id]);

    const [cancelReasonModalOpen, setCancelReasonModalOpen] = useState(false);
    const [cancelReason, setCancelReason] = useState('');
    // LF-100483: «Enviar de novo o email ao cliente» (desligado por omissão).
    const [resendClientEmail, setResendClientEmail] = useState(false);

    // Documentation returned and not yet re-submitted. The panel stays up in this
    // window — the documents and their verdicts are exactly what the client has
    // to act on — but there is nothing new to validate until he submits again.
    const docsReturned = !docsSubmitted && !docsApproved && !!docsRequest.last_rejection_at_formatted;

    // The devolution email carries the only explanation of what has to be fixed,
    // and clients lose emails. Re-sending it changes nothing on the process.
    const [resendingReturn, setResendingReturn] = useState(false);
    const handleResendReturn = useCallback(() => {
        if (!proposal?.id) return;
        setResendingReturn(true);
        router.post(route('process.docs.resend-rejection', { proposalId: proposal.id }), {}, {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'Email de devolução reenviado ao cliente', type: 'success' }),
            onError: (errors) => handleToast({ message: errors?.docs_validate || 'Não foi possível reenviar a devolução', type: 'error' }),
            onFinish: () => setResendingReturn(false),
        });
    }, [proposal?.id]);

    // Lembrete manual dos documentos em falta — o mesmo email que o cron envia.
    // A confirmação vive no painel; aqui só se dispara e se mostra o resultado.
    const [docsReminderOpen, setDocsReminderOpen] = useState(false);
    const handleSendDocsReminder = useCallback(({ onFinish } = {}) => {
        if (!proposal?.id) return;
        router.post(route('process.docs.reminder', { proposalId: proposal.id }), {}, {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'Lembrete enviado ao cliente', type: 'success' }),
            onError: (errors) => handleToast({ message: errors?.docs_reminder || 'Não foi possível enviar o lembrete', type: 'error' }),
            onFinish: () => onFinish?.(),
        });
    }, [proposal?.id]);

    // ── Separadores (LF-100369 F6) ─────────────────────────────────────────
    // As condições de cada bloco ficam aqui com nome, e o JSX usa estes mesmos
    // nomes: é o que decide se um separador aparece e se o bloco se desenha lá
    // dentro, e as duas coisas não podem divergir (um separador vazio, ou um
    // bloco num separador sem gatilho).
    const showHoldersSection = !isCoordinator;
    const showDocsPanel = !isCoordinator && effectivePermissions.canViewDocuments && (showOtherDocuments || docsSubmitted || docsReturned || hasIdentityDocuments);
    const showImportantDocs = !isCoordinator && effectivePermissions.canViewDocuments && importantDocuments.length > 0;
    const showOtherDocsCard = !isCoordinator && (effectivePermissions.canViewDocuments || effectivePermissions.canUploadDocuments) && showOtherDocuments;
    const showBanksCommunicationCard = effectivePermissions.canViewDocuments && showBanksCommunication;
    const detailTabs = availableDetailTabs({
        holders: showHoldersSection,
        documents: showDocsPanel || showImportantDocs || showOtherDocsCard || showPropertyDocs,
        banks: showBanksCommunicationCard || showSimulationMap,
    });
    // O separador inicial: o de uma âncora do endereço (o sino abre
    // #conversa-whatsapp, LF-1462), senão o ?tab=, senão o primeiro.
    const [activeTabRaw, setActiveTabRaw] = useState(() => (
        typeof window !== 'undefined'
            ? (tabFromHash(window.location.hash, detailTabs) ?? tabFromSearch(window.location.search, detailTabs))
            : detailTabs[0]
    ));
    const activeTab = effectiveTab(activeTabRaw, detailTabs);
    const detailTabsKey = detailTabs.join(',');

    // O separador vai para o URL (?tab=) — sem visita Inertia — para o
    // recarregar, o «voltar» e o redirect-back dos formulários (o Referer leva
    // a query) voltarem ao mesmo separador. Vai pelo router do Inertia
    // (lib/inertiaUrl): só com o history, a visita seguinte repunha o URL sem
    // ?tab=.
    useEffect(() => {
        if (typeof window === 'undefined') return;
        const next = urlWithTab(window.location.href, activeTab, detailTabs);
        if (next === window.location.href) return;
        replaceUrlKeepingInertia(next, router);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [activeTab, detailTabsKey]);

    // Mostrar uma secção pelo id: primeiro o separador certo, depois o scroll.
    // Os painéis inativos ficam montados mas com display:none, sem caixa para
    // onde rolar — por isso o scroll espera pelo frame seguinte à troca.
    const showSection = useCallback((sectionId, block = 'start') => {
        const tab = tabForSection(sectionId, detailTabs);
        if (tab) setActiveTabRaw(tab);
        const scroll = () => {
            const el = document.getElementById(sectionId);
            if (el) el.scrollIntoView({ behavior: 'smooth', block });
        };
        if (tab && tab !== activeTab && typeof window !== 'undefined' && window.requestAnimationFrame) {
            window.requestAnimationFrame(() => window.requestAnimationFrame(scroll));
        } else {
            scroll();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [detailTabsKey, activeTab]);

    // Smooth-scroll to a specific holder card. Used by the status banner so the
    // consultant can click a holder name and land directly on the actionable card.
    const scrollToHolder = useCallback((holderId) => {
        if (!holderId) return;
        showSection(`holder-${holderId}`);
    }, [showSection]);

    // Smooth-scroll to the docs-request section so a banner link can jump
    // directly to where the actionable info (public URL + resend button) lives.
    const scrollToDocsSection = useCallback(() => {
        showSection('docs-request-section');
    }, [showSection]);

    // Get stage counts and issuers from backend
    const stagesData = stages.map(s => ({ number: s.count, label: s.label }));
    const issuersData = issuers;

    // O menu lateral passa a marcar a etapa DESTE processo, e não a lista de
    // onde se entrou nele (LF-1087). Era essa a origem do "no menu lateral
    // continua a dizer rgpd assinado": a marca seguia o filtro do URL, que fica
    // congelado enquanto se está dentro do processo, e por isso divergia do
    // cartão da etapa assim que o processo avançava.
    //
    // Anchored to the PERSISTED stage, never to the optimistic `currentStage`.
    // The side menu is a navigation index over the whole pipeline — its rows
    // carry server-side counts — so marking a stage the process is not in yet
    // contradicts those very counts: picking an unsaved stage used to move the
    // mark onto a row counting 0 while this process stayed counted under its
    // real stage. Selecting is not deciding; only "Guardar" is. The stage card
    // draws the unsaved selection (it owns the edit), the menu draws the truth.
    //
    // This does NOT weaken LF-1087: `proposal` is in LIVE_SYNC_PROPS, so
    // `proposal.stage` still tracks the server while the page is open and the
    // mark keeps moving on its own (e.g. the client choosing his bank), no F5.
    // After a successful save the props effect above realigns `currentStage`
    // with `proposal.stage`, so card and menu converge on the same stage.
    const persistedStage = proposal?.stage || "Novo";
    const sideMenuCompleted = SIDE_MENU_COMPLETED_BY_STAGE[persistedStage] ?? null;
    const sideMenuStage = sideMenuCompleted ? null : persistedStage;

    // Vigia o servidor enquanto a página está aberta: o cliente pode submeter os
    // documentos (e a etapa mudar sozinha) sem esta sessão ter feito nada.
    useLiveProcessState({
        processId: proposal?.number || proposal?.id || processId,
        revision: stateRevision,
        paused: isSaving
            || isDeleting
            || isDeleteDialogOpen
            || bankModalOpen
            || cancelReasonModalOpen,
    });

    const handleStageChange = (stage) => {
        setCurrentStage(stage);
        setResendClientEmail(false);
    };

    const submitStageUpdate = (extraPayload = {}) => {
        // LF-100483: sair de uma etapa final pede confirmação (o servidor recusa sem ela).
        if (isLeavingFinalStage(proposal?.stage, currentStage) && !extraPayload.confirm_leave_final) {
            if (!window.confirm(leaveFinalStageMessage(proposal.stage))) {
                // Recusou: nada foi enviado. Repõe a etapa e fecha o modal do
                // motivo — deixá-lo aberto com a etapa reposta fazia o
                // «Confirmar» seguinte gravar a mesma etapa e mostrar sucesso.
                setCurrentStage(proposal.stage);
                setCancelReasonModalOpen(false);
                setCancelReason('');
                setResendClientEmail(false);
                return;
            }
            extraPayload = { ...extraPayload, confirm_leave_final: true };
        }
        if (resendClientEmail && !('resend_client_email' in extraPayload)) {
            extraPayload = { ...extraPayload, resend_client_email: true };
        }
        setIsSaving(true);
        router.patch(route('process.update-stage-detail', { id: proposal.id }), {
            stage: currentStage,
            notes: processNotes || "",
            ...extraPayload,
        }, {
            preserveScroll: true,
            // LF-1133: a etapa gravou, mas o email ao cliente que ela dispara
            // (aprovado / escriturado / cancelado) pode não ter saído — o
            // servidor diz-o no flash 'warning' e é isso que se mostra, em vez
            // de um "sucesso" composto aqui às cegas.
            onSuccess: (page) => {
                const warning = page?.props?.flash?.warning;
                if (warning) {
                    handleToast({ message: 'Processo guardado, mas o email ao cliente não saiu', description: warning, type: 'warning', overridesFlash: true });
                } else {
                    handleToast({ message: 'Processo guardado com sucesso!', type: 'success' });
                }
                setCancelReasonModalOpen(false);
                setCancelReason('');
                setResendClientEmail(false);
            },
            onError: (errors) => {
                console.error('Error saving stage:', Object.keys(errors ?? {}).join(', '));
                // The "RGPD já enviado" case ships a confirmation flag — give the
                // user a chance to confirm a resend instead of dead-ending in a toast.
                if (errors?.requires_rgpd_resend_confirmation) {
                    // Not a refusal — the save is still on the table, so the
                    // selection stays as she left it.
                    const proceed = window.confirm(
                        (errors.stage || 'O pedido de RGPD já foi enviado a este cliente.')
                        + '\n\nPretende reenviar o pedido?'
                    );
                    if (proceed) {
                        // Mantém o resto do pedido (confirm_leave_final, motivo,
                        // reenvio) — sem isto a saída da etapa final perguntava duas vezes.
                        submitStageUpdate({ ...extraPayload, confirm_resend_rgpd: true });
                    }
                    return;
                }
                // The save was refused, so the page must stop showing the stage
                // she picked. Until now the selection stayed put and "De que
                // lado estão as pendências?" — which follows the selected stage
                // on purpose (LF-100075) — kept the side the refused stage would
                // have produced. The toast said no while the screen said yes,
                // and the toast is the half that disappears after a few seconds.
                setCurrentStage(proposal?.stage || 'Novo');

                handleToast({
                    message: errors?.cancel_reason || errors?.stage || 'Erro ao guardar processo',
                    type: 'error',
                });
                // A gravação falhou: a etapa continua a ser a que o servidor tem.
                // Sem isto a escolha otimista ficava no ecrã — e agora que o menu
                // lateral também a segue (LF-1087), a página inteira passava a
                // afirmar uma etapa que não existe, sem nada que a corrigisse (a
                // sentinela só reage a mudanças, e aqui nada mudou).
                setCurrentStage(proposal?.stage || 'Novo');
            },
            onFinish: () => {
                setIsSaving(false);
            }
        });
    };

    const handleSave = async () => {
        if (!proposal?.id) return;
        // Mover PARA Cancelado/Descontinuado exige motivo (segue no email ao
        // cliente) — pede-o num modal antes de submeter.
        if (['Cancelado', 'Descontinuado'].includes(currentStage) && proposal?.stage !== currentStage) {
            setCancelReason('');
            setCancelReasonModalOpen(true);
            return;
        }
        submitStageUpdate();
    };

    const handleConfirmCancelReason = () => {
        // O modal só fecha no sucesso (ver submitStageUpdate) — num erro o
        // motivo escrito mantém-se para o utilizador corrigir e reenviar.
        submitStageUpdate({ cancel_reason: cancelReason.trim() });
    };

    // Handle back navigation based on where user came from
    // Memoized with useCallback to prevent re-renders of ProcessManagementSideMenu
    const handleBack = useCallback(() => {
        if (!from || !filter) {
            // Default: go to processes index
            router.visit(creditRoute('processes'));
            return;
        }

        const decodedFilter = decodeURIComponent(filter);

        switch (from) {
            case 'priority':
                router.visit(creditRoute('process.priority', { priority: decodedFilter }));
                break;
            case 'stage':
                const encodedStage = encodeURIComponent(decodedFilter);
                router.visit(creditRoute('process.stage', { stage: encodedStage }));
                break;
            case 'completed':
                router.visit(creditRoute('process.completed', { status: decodedFilter }));
                break;
            case 'issuer':
                router.visit(creditRoute('process.issuer', { issuerId: decodedFilter }));
                break;
            case 'gc':
                router.visit(decodedFilter === 'por-atribuir'
                    ? creditRoute('process.credit-manager.unassigned')
                    : creditRoute('process.credit-manager', { gcId: decodedFilter }));
                break;
            default:
                router.visit(creditRoute('processes'));
        }
    }, [from, filter]);

    const handleDelete = () => {
        if (!proposal?.id) return;

        setIsDeleting(true);
        router.delete(route('process.delete', { id: proposal.id }), {
            preserveScroll: true,
            onSuccess: () => {
                handleToast({
                    message: 'Processo eliminado com sucesso',
                    type: 'success',
                });
                router.visit(creditRoute('processes'));
            },
            onError: (errors) => {
                handleToast({
                    message: errors.message || 'Erro ao eliminar processo',
                    type: 'error',
                });
                setIsDeleting(false);
            },
            onFinish: () => {
                setIsDeleteDialogOpen(false);
            },
        });
    };

    return (
        // Memória do estado minimizado das caixas e das secções de documentos
        // (LF-1086), por utilizador e por processo.
        <CollapseMemoryProvider userId={auth?.user?.id} scopeId={proposal?.id ?? processId}>
        <AuthenticatedLayout
            bgColor="bg-secondary"
            user={auth.user}
        >
            <Head title={`Processo N° GC ${displayNumber}`} />

            <DeleteConfirmationDialog
                isOpen={isDeleteDialogOpen}
                onClose={() => setIsDeleteDialogOpen(false)}
                onConfirm={handleDelete}
                title="Eliminar Processo de Crédito"
                itemName={proposal?.number || proposal?.processId || `Processo #${proposal?.id}`}
                itemType="processo de crédito"
                loading={isDeleting}
            />

            <div className="pt-6 sm:pt-8 md:pt-12 bg-secondary min-h-screen">
                {/* Delete Button - CEO & CreditManager */}
                {canDeleteProcess && proposal?.id && (
                    <div className="flex justify-end px-2 sm:px-6 md:px-12 lg:px-6 xl:px-12 mb-4">
                        <Button
                            type="button"
                            onClick={() => setIsDeleteDialogOpen(true)}
                            variant="danger" size="md"
                        >
                            <Trash2 size={18} />
                            Eliminar Processo
                        </Button>
                    </div>
                )}
                <div className="flex flex-col lg:flex-row gap-6 lg:gap-8 px-2 sm:px-6 md:px-12 lg:px-6 xl:px-12">
                    {/* Side Menu */}
                    <ProcessManagementSideMenu
                        stages={stagesData}
                        issuers={issuersData}
                        currentPriority={from === 'priority' && filter ? decodeURIComponent(filter) : null}
                        currentStage={sideMenuStage}
                        currentCompleted={sideMenuCompleted}
                        currentIssuerId={from === 'issuer' && filter ? Number(filter) : null}
                        currentCreditManagerId={from === 'gc' && filter && filter !== 'por-atribuir' ? Number(filter) : null}
                        currentUnassigned={from === 'gc' && filter === 'por-atribuir'}
                        onBack={handleBack}
                        isMobileMenuOpen={isMobileMenuOpen}
                        setIsMobileMenuOpen={setIsMobileMenuOpen}
                        showIssuers={showIssuers}
                        creditManagers={creditManagers}
                        showCreditManagers={showCreditManagers}
                        unassignedCount={unassignedCount}
                    />

                    {/* Main Content */}
                    <div className="flex-1 min-w-0">
                        {/* Cabeçalho: voltar/menu (móvel) e o h1 da página. Os cartões das
                            pessoas (responsável, GC, superior, parceiro) passaram para o
                            separador «Resumo» (LF-100369 F6). */}
                        <section className="mb-6 sm:mb-8">
                            {/* Mobile Layout (<=1023px): Back Button + Menu Button on top */}
                            <div className="lg:hidden flex justify-between items-center mb-4">
                                <button
                                    onClick={handleBack}
                                    className="flex items-center gap-2 text-neutral-800 font-bold text-base hover:underline transition-colors"
                                >
                                    <FaArrowLeft className="w-4 h-4" />
                                    Voltar
                                </button>
                                <button
                                    onClick={() => setIsMobileMenuOpen(true)}
                                    className="bg-white rounded-lg p-3 shadow-sm hover:shadow-lg transition-shadow flex-shrink-0"
                                    aria-label="Abrir menu"
                                >
                                    <FaBars className="w-6 h-6 text-accent-ink" />
                                </button>
                            </div>
                            {/* O único h1 da página (30 px / 900), igual em todos os tamanhos. */}
                            <div className="flex flex-col">
                                <h1 className="flex flex-col font-black text-3xl">
                                    <span className="uppercase text-neutral-900">PROCESSO</span>
                                    <span className="text-accent-ink mt-1">N° GC {displayNumber}</span>
                                </h1>
                                {gcTeamName && (
                                    <span className="self-start mt-2 text-xs font-bold px-3 py-1 rounded-full bg-purple-100 text-purple-700 whitespace-nowrap">
                                        GC: {gcTeamName}
                                    </span>
                                )}
                            </div>
                        </section>

                        {/* Avisos e etapa ficam ACIMA dos separadores: o que bloqueia ou pede
                            ação (RGPD, emails não entregues, processo sem responsável, etapa
                            e pendência) vê-se sempre, em qualquer separador. */}
                        <h2 className="sr-only">Estado e avisos do processo</h2>
                        {/* Needs-responsible banner — a process submitted through the
                            public website has no owner. Surfaced at the very top so the
                            Gestora de Crédito / CEO see it immediately, and only shown to
                            users who can actually assign one.
                            Deliberately says nothing about a missing Gestor(a) de Crédito:
                            unassigned is the normal state of a new process (it means "the
                            Super Gestor(a)"), the GC card already states it, and warning on
                            every process would just train people to ignore this banner. */}
                        {!isRgpdRejected && isPublicSubmission && !hasResponsible && effectivePermissions.canReassign && assignableUsers && assignableUsers.length > 0 && (
                            <section className="mb-6 sm:mb-8">
                                <div className="bg-orange-50 border-l-4 border-orange-500 rounded-lg p-4 sm:p-5 shadow-sm flex items-start gap-3">
                                    <div className="text-2xl leading-none">👤</div>
                                    <div className="flex-1">
                                        <h3 className="text-base font-bold mb-1 text-orange-800">
                                            Processo sem responsável
                                        </h3>
                                        <p className="text-orange-700 text-sm sm:text-base">
                                            Este pedido foi submetido pelo cliente através do website e ainda não tem responsável atribuído.{' '}
                                            <button
                                                type="button"
                                                onClick={() => showSection('assignment-section', 'center')}
                                                className="underline font-semibold hover:opacity-80 cursor-pointer"
                                            >
                                                Atribuir responsável
                                            </button>.
                                        </p>
                                    </div>
                                </div>
                            </section>
                        )}

                        {/* LF-1133 — emails ao CLIENTE que não chegaram e que nenhum
                            envio posterior resolveu. O equivalente, do lado do cliente,
                            ao chip vermelho dos bancos (LF-1118): enquanto isto estiver
                            aqui, a GC sabe que está à espera de uma resposta a um email
                            que o cliente nunca recebeu — e que os relógios (RGPD 7 dias,
                            documentos 30 dias) correm na mesma. */}
                        {(proposal?.clientEmailFailures || []).length > 0 && (
                            <section className="mb-6 sm:mb-8" data-testid="client-email-failures">
                                <div className="bg-red-50 border-l-4 border-red-500 rounded-lg p-4 sm:p-5 shadow-sm flex items-start gap-3">
                                    <div className="text-2xl leading-none">⛔</div>
                                    <div className="flex-1 min-w-0">
                                        <h3 className="text-base font-bold mb-1 text-danger">
                                            {proposal.clientEmailFailures.length === 1
                                                ? 'Email ao cliente não entregue'
                                                : `${proposal.clientEmailFailures.length} emails ao cliente não entregues`}
                                        </h3>
                                        <ul className="text-sm sm:text-base text-danger space-y-1">
                                            {proposal.clientEmailFailures.map((f) => (
                                                <li key={f.id} className="break-words">
                                                    <span className="font-semibold">{f.type_name}</span>
                                                    {' '}para <span className="font-mono">{f.recipient_email}</span>
                                                    {f.sent_at_formatted ? ` em ${f.sent_at_formatted}` : ''}
                                                    {f.attempts > 1 ? ` (${f.attempts} tentativas)` : ''}
                                                    {f.error ? <> — {f.error}</> : null}
                                                </li>
                                            ))}
                                        </ul>
                                        <p className="text-xs sm:text-sm text-danger mt-2">
                                            O cliente <strong>não foi avisado</strong>. Confirma o email do {holderNouns.one} (edita-o no cartão do
                                            {' '}{holderNouns.one}) e reenvia o email em causa — o aviso desaparece quando um envio do mesmo tipo
                                            chegar ao cliente. O detalhe fica em «Emails enviados».
                                        </p>
                                    </div>
                                </div>
                            </section>
                        )}

                        {/* Status banner — shows whatever needs attention at the top so
                            the consultor doesn't have to scroll to know what's pending.
                            Returns null when nothing actionable is going on (terminal
                            proposals + the existing red rejection banner cover those). */}
                        {proposalStatusBanner && (() => {
                            const toneClasses = {
                                green: { box: 'bg-green-50 border-green-500', title: 'text-success', body: 'text-success' },
                                orange: { box: 'bg-orange-50 border-orange-500', title: 'text-orange-800', body: 'text-orange-700' },
                                blue: { box: 'bg-blue-50 border-blue-500', title: 'text-blue-800', body: 'text-blue-700' },
                                yellow: { box: 'bg-yellow-50 border-yellow-500', title: 'text-yellow-800', body: 'text-yellow-700' },
                            };
                            const t = toneClasses[proposalStatusBanner.tone] || toneClasses.yellow;
                            return (
                            <section className="mb-6 sm:mb-8">
                                <div className={`border-l-4 rounded-lg p-4 sm:p-5 shadow-sm flex items-start gap-3 ${t.box}`}>
                                    <div className="text-2xl leading-none">{proposalStatusBanner.icon}</div>
                                    <div className="flex-1">
                                        <h3 className={`text-base font-bold mb-1 ${t.title}`}>
                                            {proposalStatusBanner.title}
                                        </h3>
                                        <p className={`text-sm sm:text-base ${t.body}`}>
                                            {proposalStatusBanner.render
                                                ? proposalStatusBanner.render(({ holderId, label }) => (
                                                    <button
                                                        type="button"
                                                        onClick={() => scrollToHolder(holderId)}
                                                        className="underline font-semibold hover:opacity-80 cursor-pointer"
                                                    >
                                                        {label}
                                                    </button>
                                                ))
                                                : proposalStatusBanner.message}
                                        </p>
                                    </div>
                                </div>
                            </section>
                            );
                        })()}

                        {/* RGPD Rejection Banner */}
                        {isRgpdRejected && (
                            <section className="mb-6 sm:mb-8">
                                <div className="bg-red-50 border-l-4 border-red-500 rounded-lg p-4 sm:p-5 shadow-sm">
                                    <div className="flex items-start gap-3">
                                        <div className="flex-shrink-0 mt-0.5">
                                            <svg className="w-6 h-6 text-danger" fill="currentColor" viewBox="0 0 20 20">
                                                <path fillRule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clipRule="evenodd" />
                                            </svg>
                                        </div>
                                        <div className="flex-1">
                                            <h3 className="text-base font-bold mb-1 text-danger">
                                                {rgpdRejectionHeadline(rgpdRejectionKind)}
                                            </h3>
                                            <p className="text-danger text-sm sm:text-base">
                                                {rgpdRejectionReason}
                                                {rgpdRejectionDate ? ` (${rgpdRejectionDate})` : ''}.
                                            </p>
                                            <p className="text-danger text-sm sm:text-base mt-2">
                                                Esta proposta está num estado terminal e não pode ser editada.
                                                Para retomar com o cliente, crie uma <strong>nova proposta</strong>.
                                                Pode continuar a adicionar notas para registar follow-up.
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </section>
                        )}

                        {/* Main Content Section */}
                        {!isRgpdRejected && (
                            <section className="mb-6 sm:mb-8">
                                <div className="flex flex-col lg:flex-row lg:items-stretch gap-4 sm:gap-6">
                                    <div className="w-full lg:w-[30%] flex">
                                        <PendingSideCard
                                            pendingSide={pendingSide}
                                            isManual={pendingSideManual}
                                            canEdit={effectivePermissions.canEditPendingSide}
                                            onSelect={handlePendingSideSelect}
                                            onAuto={handlePendingSideAuto}
                                        />
                                    </div>
                                    <div className="w-full lg:w-[70%] flex">
                                        <ProcessStageCard
                                            stages={[]}
                                            currentStage={currentStage}
                                            persistedStage={proposal?.stage}
                                            onStageChange={handleStageChange}
                                            onSave={handleSave}
                                            isSaving={isSaving}
                                            canEdit={effectivePermissions.canEditStage}
                                            canSetFinalStage={effectivePermissions.canSetFinalStage}
                                            canSetBankStages={effectivePermissions.canSetBankStages}
                                            isLegacyProcess={!!proposal?.isLegacyProcess}
                                            resendClientEmail={resendClientEmail}
                                            onResendClientEmailChange={setResendClientEmail}
                                            documentsPaused={!!proposal?.fundingProposal?.documents_paused}
                                            rgpdComplete={pausedRgpdComplete}
                                            docsRequestPending={docsRequestPending}
                                            onSendDocsRequest={handleDocsFirstSend}
                                            sendingDocsRequest={docsResending}
                                        />
                                    </div>
                                </div>
                            </section>
                        )}

                        {/* Separadores (LF-100369 F6). Os painéis inativos ficam MONTADOS
                            (forceMount) e só escondidos: uploads a meio, rascunhos, o
                            auto-save do mapa e o polling continuam como antes. O ativo vai
                            para o URL (?tab=). */}
                        <Tabs value={activeTab} onValueChange={setActiveTabRaw}>
                            <div className="-mx-2 px-2 overflow-x-auto">
                                {/* A página tem fundo neutral-100, o mesmo da TabsList por omissão:
                                    a lista fica branca e o separador ativo escuro. */}
                                <TabsList aria-label="Secções do processo" className="w-max min-w-full sm:min-w-0 justify-start bg-white shadow-sm">
                                    {DETAIL_TABS.filter((t) => detailTabs.includes(t.id)).map((t) => (
                                        <TabsTrigger key={t.id} value={t.id} className="px-4 hover:text-neutral-900 data-[state=active]:bg-neutral-800 data-[state=active]:text-white">
                                            {t.label}
                                        </TabsTrigger>
                                    ))}
                                </TabsList>
                            </div>

                            {/* Resumo — intervenientes, detalhes do financiamento e atribuição */}
                            <TabsContent value="resumo" forceMount className="mt-6 data-[state=inactive]:hidden">
                                {/* Intervenientes — os cartões que estavam no cabeçalho, agora
                                    numa só grelha (antes havia uma cópia para o móvel e outra
                                    para o ecrã largo, cada uma com o seu estado). */}
                                <section className="mb-6 sm:mb-8" aria-labelledby="detail-people-title">
                                    <h2 id="detail-people-title" className="text-xl font-bold text-neutral-900 mb-4">Intervenientes</h2>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 sm:gap-6">
                                        {isPublicSubmission ? (
                                            <>
                                                    <ResponsibleCard responsible={proposal?.responsible} />
                                                    <WebsiteSubmissionCard />
                                                    <GcManagerCard
                                                        gcManager={gcManagerData}
                                                        hasResponsible={hasResponsible}
                                                        canReassign={effectivePermissions.canReassign}
                                                        canAssign={effectivePermissions.canAssignGc}
                                                        gcOptions={gcOptions}
                                                        proposalId={proposal?.id}
                                                        history={gcAssignmentHistory}
                                                    />
                                                    {hasSuperior && (
                                                        <ContactCard
                                                            title="Superior Hierárquico"
                                                            name={superiorData.name}
                                                            phone={superiorData.phone}
                                                            email={superiorData.email}
                                                            extraPeople={superiorExtraPeople}
                                                        />
                                                    )}
                                                    {(businessPartnerData || effectivePermissions.canAssignPartner) && (
                                                        <BusinessPartnerCard
                                                            partner={businessPartnerData}
                                                            canAssign={effectivePermissions.canAssignPartner}
                                                            partnerOptions={partnerOptions}
                                                            proposalId={proposal?.id}
                                                        />
                                                    )}
                                            </>
                                        ) : (
                                            <>
                                                    {hasResponsible && (
                                                        <ResponsibleCard
                                                            responsible={proposal?.responsible}
                                                            isAlsoSubmitter={responsibleIsSubmitter}
                                                            emissionDate={proposal?.created_at_formatted}
                                                        />
                                                    )}
                                                    {!responsibleIsSubmitter && (
                                                        <ContactCard
                                                            title="Submetido por"
                                                            name={consultantData.name}
                                                            phone={consultantData.phone}
                                                            email={consultantData.email}
                                                            emissionDate={proposal?.created_at_formatted}
                                                        />
                                                    )}
                                                    <GcManagerCard
                                                        gcManager={gcManagerData}
                                                        hasResponsible={hasResponsible}
                                                        canReassign={effectivePermissions.canReassign}
                                                        canAssign={effectivePermissions.canAssignGc}
                                                        gcOptions={gcOptions}
                                                        proposalId={proposal?.id}
                                                        history={gcAssignmentHistory}
                                                    />
                                                    {(businessPartnerData || effectivePermissions.canAssignPartner) && (
                                                        <BusinessPartnerCard
                                                            partner={businessPartnerData}
                                                            canAssign={effectivePermissions.canAssignPartner}
                                                            partnerOptions={partnerOptions}
                                                            proposalId={proposal?.id}
                                                        />
                                                    )}
                                                    {hasSuperior && (
                                                        <ContactCard
                                                            title="Superior Hierárquico"
                                                            name={superiorData.name}
                                                            phone={superiorData.phone}
                                                            email={superiorData.email}
                                                            extraPeople={superiorExtraPeople}
                                                        />
                                                    )}
                                            </>
                                        )}
                                    </div>
                                </section>

                                {/* Details Section */}
                                <section className="mb-6 sm:mb-8">
                                    <DetailsCard
                                        details={detailsData}
                                        onEdit={() => {}}
                                        proposalId={proposal?.id}
                                        canEdit={effectivePermissions.canEditFundingDetails}
                                        canEditAcquisition={effectivePermissions.canEditAcquisition}
                                        docsRequest={docsRequest}
                                        typeLockedReason={effectivePermissions.financingTypeLockedReason || null}
                                        typeChangeHistory={proposal?.typeChangeHistory || []}
                                        currentStage={currentStage}
                                    />
                                </section>

                                {/* Assignment Section - Only show for users with reassign permission */}
                                {!isRgpdRejected && effectivePermissions.canReassign && assignableUsers && assignableUsers.length > 0 && (
                                    <section id="assignment-section" className="mb-6 sm:mb-8">
                                        <AssignmentCard
                                            itemId={proposal?.id}
                                            currentAssignedId={proposal?.responsible?.id || null}
                                            assignableUsers={assignableUsers}
                                            routeName="process.update-assignment"
                                            title={proposal?.responsible?.id ? "Reatribuir Processo" : "Atribuir Responsável"}
                                            itemType="processo"
                                        />
                                    </section>
                                )}
                            </TabsContent>

                            {/* Titulares — cartões dos titulares, RGPD por titular e 2.º titular */}
                            <TabsContent value="titulares" forceMount className="mt-6 data-[state=inactive]:hidden">
                                {showHoldersSection && (
                                    // LF-1164 — canal das notificações automáticas
                                    // ao cliente (sem estado, o cartão não desenha nada).
                                    <NotificationChannelCard
                                        proposalId={proposal?.id}
                                        state={notificationChannel}
                                    />
                                )}
                                {/* Holders Section - Hide for Coordinator */}
                                {showHoldersSection && (
                                    <section className="mb-6 sm:mb-8">
                                        <div className="flex flex-col gap-4 sm:gap-6">
                                            <div className="flex flex-col gap-2" id={holder1Data.id ? `holder-${holder1Data.id}` : undefined}>
                                                <HolderCard
                                                    holderNumber={1}
                                                    title={isCompanyProcess ? 'Sócio-gerente 1' : null}
                                                    isCompany={isCompanyProcess}
                                                    holderName={holder1Data.holderName || holder1Data.name}
                                                    email={holder1Data.email}
                                                    phone={holder1Data.phone || holder1Data.phone_number}
                                                    nif={holder1Data.nif}
                                                    birthDate={holder1Data.birth_date}
                                                    holderId={holder1Data.id}
                                                    proposalId={proposal?.id}
                                                    rgpdResendDelivery={holder1Data.rgpd_resend_delivery}
                                                    docsResendDelivery={holder1Data.docs_resend_delivery}
                                                    resendAsksStage={!!docsRequest.resend_asks_stage}
                                                    resendStage={proposal?.stage}
                                                    resendOnlyReturn={!!docsRequest.analysis_closed}
                                                    slotsMismatchType={docsRequest.slots_type_mismatch || null}
                                                    canRepairSlots={!!docsRequest.can_repair_slots}
                                                    repairBlockedReason={docsRequest.repair_slots_blocked_reason || null}
                                                    whatsappOptIn={holder1Data.whatsapp_opt_in}
                                                    whatsappOptInAt={holder1Data.whatsapp_opt_in_at}
                                                    whatsappOptInBy={holder1Data.whatsapp_opt_in_by}
                                                    whatsappOptInSource={holder1Data.whatsapp_opt_in_source}
                                                    whatsappPhoneUsable={holder1Data.whatsapp_phone_usable !== false}
                                                    requiredDocuments={holder1RequiredDocuments}
                                                    docsSubmitted={docsSubmitted}
                                                    canRemindDocs={!!docsRequest.can_remind}
                                                    docsRemindCount={(docsRequest.missing_documents || []).length}
                                                    docsReminderSentToday={!!docsRequest.reminder_sent_today}
                                                    onDocsReminder={() => setDocsReminderOpen(true)}
                                                    docsHasToken={docsRequest.has_token}
                                                    docsReturnedAt={!docsSubmitted ? docsRequest.last_rejection_at_formatted : null}
                                                    docsReturnedNote={docsRequest.last_rejection_note}
                                                    docsSentAt={docsRequest.sent_at_formatted}
                                                    canEdit={effectivePermissions.canEditAccountHolder}
                                                    canViewDocuments={effectivePermissions.canViewDocuments}
                                                    docsRequestHasToken={docsRequest.has_token}
                                                    fundingProposal={proposal?.fundingProposal}
                                                    rgpdConsent={holder1Data.id ? getRgpdConsentForHolder(holder1Data.id) : null}
                                                    onRgpdResend={holder1Data.id ? (() => handleRgpdResend(holder1Data.id)) : null}
                                                    rgpdResending={!!rgpdResending[holder1Data.id]}
                                                    onShowRgpdProof={holder1Data.id ? (() => setRgpdProofConsent(getRgpdConsentForHolder(holder1Data.id))) : null}
                                                />
                                            </div>
                                            {otherHolders.map((h, i) => (
                                                <div key={h.id} className="flex flex-col gap-2" id={`holder-${h.id}`}>
                                                    <HolderCard
                                                        holderNumber={i + 2}
                                                        title={isCompanyProcess ? `Sócio-gerente ${i + 2}` : null}
                                                        isCompany={isCompanyProcess}
                                                        holderName={h.holderName || h.name}
                                                        email={h.email}
                                                        phone={h.phone || h.phone_number}
                                                        nif={h.nif}
                                                        birthDate={h.birth_date}
                                                        holderId={h.id}
                                                        proposalId={proposal?.id}
                                                        firstHolderOptIn={!!holder1Data.whatsapp_opt_in}
                                                        rgpdResendDelivery={h.rgpd_resend_delivery}
                                                    docsResendDelivery={h.docs_resend_delivery}
                                                    whatsappOptIn={h.whatsapp_opt_in}
                                                        whatsappOptInAt={h.whatsapp_opt_in_at}
                                                        whatsappOptInBy={h.whatsapp_opt_in_by}
                                                        whatsappOptInSource={h.whatsapp_opt_in_source}
                                                        whatsappPhoneUsable={h.whatsapp_phone_usable !== false}
                                                        requiredDocuments={h.required_documents || []}
                                                        docsSubmitted={docsSubmitted}
                                                        docsHasToken={docsRequest.has_token}
                                                        docsReturnedAt={!docsSubmitted ? docsRequest.last_rejection_at_formatted : null}
                                                        docsReturnedNote={docsRequest.last_rejection_note}
                                                    docsSentAt={docsRequest.sent_at_formatted}
                                                        canEdit={effectivePermissions.canEditAccountHolder}
                                                        canViewDocuments={effectivePermissions.canViewDocuments}
                                                        docsRequestHasToken={docsRequest.has_token}
                                                        fundingProposal={proposal?.fundingProposal}
                                                        rgpdConsent={getRgpdConsentForHolder(h.id)}
                                                        onRgpdResend={() => handleRgpdResend(h.id)}
                                                        rgpdResending={!!rgpdResending[h.id]}
                                                        onShowRgpdProof={() => setRgpdProofConsent(getRgpdConsentForHolder(h.id))}
                                                        addedAt={h.added_at_formatted}
                                                        addedBy={h.added_by_name}
                                                        onRemove={effectivePermissions.canAddAccountHolder
                                                            ? (() => setHolderToRemove(h))
                                                            : null}
                                                        removing={!!holderRemoving[h.id]}
                                                    />
                                                </div>
                                            ))}
                                            {(!hasSecondHolder || isCompanyProcess) && effectivePermissions.canAddAccountHolder && (
                                                <AddSecondHolderCard
                                                    proposalId={proposal?.id}
                                                    currentStage={currentStage}
                                                    firstHolderName={holder1Data.holderName || holder1Data.name}
                                                    isCompany={isCompanyProcess}
                                                />
                                            )}
                                            <DeleteConfirmationDialog
                                                isOpen={!!holderToRemove}
                                                onClose={() => setHolderToRemove(null)}
                                                onConfirm={() => handleRemoveHolder(holderToRemove?.id)}
                                                title={`Remover ${holderToRemove?.name || 'o titular'} do processo`}
                                                description={isCompanyProcess
                                                    ? 'Este sócio-gerente foi acrescentado a meio do processo. Ao removê-lo, o consentimento RGPD '
                                                        + 'e as mensagens dele são apagados; os outros sócios-gerentes não são tocados. '
                                                        + 'Esta ação não pode ser desfeita.'
                                                    :
                                                    'Este titular foi acrescentado a meio do processo. Ao removê-lo, os documentos, '
                                                    + 'o consentimento RGPD e as mensagens de WhatsApp dele são apagados — o RGPD, os documentos '
                                                    + 'e a conversa do 1.º titular não são tocados, e o processo volta ao ponto onde estava. '
                                                    + 'Esta ação não pode ser desfeita.'
                                                }
                                                confirmText={isCompanyProcess ? 'Remover sócio-gerente' : 'Remover titular'}
                                                loading={!!holderRemoving[holderToRemove?.id]}
                                            />
                                        </div>
                                    </section>
                                )}
                            </TabsContent>

                            {/* Documentos — documentos do processo, documento importante, outros documentos e documentos do imóvel */}
                            <TabsContent value="documentos" forceMount className="mt-6 data-[state=inactive]:hidden">
                                {/* Unified panel for the titulars' documents — replaces the old
                                    per-titular + shared checklists and the "Documentos de
                                    Identificação" section: a single table grouped by category,
                                    with per-document status, multi-select and bulk actions.
                                    Shows as soon as the agent registered identification; the
                                    validation chrome and the "Documentos Submetidos pelo
                                    Cliente" title only kick in once the client actually
                                    submits. */}
                                {showDocsPanel && (
                                    <section id="docs-request-section" className="mb-6 sm:mb-8">
                                        <ClientSubmittedDocsCard
                                            canExtractCitizenCard={!!effectivePermissions.canViewDocuments && !!effectivePermissions.canEditAccountHolder && !isRgpdRejected}
                                            citizenCardOcr={citizenCardOcr}
                                            groups={docGroups}
                                            proposalId={proposal?.id}
                                            // LF-100442 — advanced by the team: the client submitted nothing.
                                            title={(docsSubmitted || docsReturned) && !docsRequest.advanced_by_team ? 'Documentos Submetidos pelo Cliente' : 'Documentos do Processo'}
                                            showSubmissionChrome={docsSubmitted}
                                            returnedAt={docsReturned ? docsRequest.last_rejection_at_formatted : null}
                                            returnedNote={docsReturned ? docsRequest.last_rejection_note : null}
                                            canRemind={!!docsRequest.can_remind}
                                            reminderOpen={docsReminderOpen}
                                            onReminderOpenChange={setDocsReminderOpen}
                                            canResendReturn={!!docsRequest.can_validate}
                                            onResendReturn={handleResendReturn}
                                            resendingReturn={resendingReturn}
                                            missingDocuments={docsRequest.missing_documents || []}
                                            clientName={docsRequest.client_name || null}
                                            clientEmail={docsRequest.client_email || null}
                                            reminderSentToday={!!docsRequest.reminder_sent_today}
                                            lastReminderAt={docsRequest.last_reminder_at_formatted || null}
                                            onSendReminder={handleSendDocsReminder}
                                            canManageIdentity={canManageIdentity}
                                            canManage={!!docsRequest.can_validate && !docsApproved}
                                            // LF-1097 — invalidar um documento já validado: só depois
                                            // da aprovação e até às etapas terminais, exclusive. O
                                            // backend impõe as mesmas condições.
                                            // Also while a devolution is open: a second approved
                                            // document found wrong joins the correction list and the
                                            // devolution email goes out again.
                                            canInvalidate={!!docsRequest.can_validate && !stageIsTerminal && (docsApproved || docsReturned)}
                                            pendingBankSends={(scheduledBankSends || []).filter((s) => s.status === 'pending').length}
                                            stageAfterApproval={docsRequest.stage_after_approval || null}
                                            staffAdvance={docsRequest.staff_advance || null}
                                            // Downloading is not validating: it follows whoever can
                                            // already see the documents and outlives the cycle.
                                            canDownload={!!effectivePermissions.canViewDocuments}
                                            downloadHistory={docsRequest.download_history || []}
                                            // Deletion available in every phase, on every file (user
                                            // decision 19/08) — uniform with "Outros Documentos". The
                                            // dialog carries the phase-aware warning; docsApproved
                                            // picks that copy.
                                            canDelete={!!effectivePermissions.canDeleteDocuments}
                                            docsApproved={docsApproved}
                                            lastSubmission={docsRequest.advanced_by_team ? null : (docsRequest.submitted_at_formatted || null)}
                                            submissionHistory={docsRequest.submission_history || []}
                                            approvedAt={docsRequest.approved_at_formatted || null}
                                            rejectionHistory={docsRequest.rejection_history || []}
                                            validation={docsValidation}
                                            docsRefreshDue={docsRefreshDue}
                                            docsRefreshDueAt={docsRefreshDueAt}
                                            onSendToBanks={openBankModal}
                                            // Repeated, partial sends: the button survives the
                                            // first send and the appearance of the box, and
                                            // only leaves when the process closes
                                            // (canSendDocumentsToBanks, LF-353/LF-1151).
                                            canSendToBanks={!!effectivePermissions.canSendToBanks && canSendDocumentsToBanks}
                                            hasBankSendDraft={!!bankSendDraft}
                                        />
                                        {/* LF-1101 — pedidos «Outros documentos» (opcionais, título da gestora). */}
                                        {docsRequest?.extra_requests && (
                                            <div id="extra-doc-requests-section" className="mt-6">
                                                <ExtraDocumentRequestsCard proposalId={proposal?.id} requests={docsRequest.extra_requests} />
                                            </div>
                                        )}
                                    </section>
                                )}

                                {/* "Outros Documentos" — upload livre (categoria + titular +
                                    drag-drop). Substitui o "Outros documentos" por titular.
                                    Visível de "Documentos requisitados" (RGPD aceite) em
                                    diante, terminais incluídos — ver showOtherDocuments no
                                    ProcessManagementController. Upload sempre disponível
                                    (decisão do cliente 19/08), exceto em "Recusado RGPD",
                                    onde canEditProposal recusa qualquer edição. */}
                                {/* LF-249 — "Documento Importante" anexado na emissão. Secção
                                    própria, sempre visível a quem pode ver documentos
                                    (independente da janela "Outros Documentos"). */}
                                {showImportantDocs && (
                                    <section className="mb-6 sm:mb-8">
                                        <div className="rounded-2xl border border-neutral-200 bg-white p-5">
                                            <h2 className="text-xl font-bold text-neutral-900 mb-3">Documento Importante</h2>
                                            <div className="rounded-2xl border border-neutral-100 divide-y divide-neutral-100">
                                                {importantDocuments.map((d) => (
                                                    <div key={d.id} className="flex items-center gap-3 px-3 sm:px-4 py-2.5 hover:bg-neutral-50">
                                                        <div className="flex-1 min-w-0">
                                                            <p className="truncate text-sm text-neutral-700" title={d.name}>{d.name}</p>
                                                        </div>
                                                        <Button variant="secondary" size="sm" className="shrink-0" asChild>
                                                            <a
                                                                href={route('documents.view', d.id)}
                                                                target="_blank"
                                                                rel="noreferrer"
                                                            >
                                                                Visualizar
                                                            </a>
                                                        </Button>
                                                        <Button variant="dark" size="sm" className="shrink-0" asChild>
                                                            <a href={route('documents.download', d.id)}>
                                                                Descarregar
                                                            </a>
                                                        </Button>
                                                    </div>
                                                ))}
                                            </div>
                                        </div>
                                    </section>
                                )}

                                {/* LF-253: também aparece a quem só pode SUBMETER (Consultor
                                    no seu processo) — aí sem a lista de documentos já
                                    carregados (canView=false), apenas o upload. */}
                                {showOtherDocsCard && (
                                    <section className="mb-6 sm:mb-8">
                                        <OtherDocumentsCard
                                            canExtractCitizenCard={!!effectivePermissions.canViewDocuments && !!effectivePermissions.canEditAccountHolder && !isRgpdRejected}
                                            citizenCardOcr={citizenCardOcr}
                                            rgpdWithdrawn={isRgpdRejected}
                                            rgpdRejectionKind={proposal?.rgpdRejectionKind}
                                            proposalId={proposal?.id}
                                            categoryOptions={docCategoryOptions}
                                            holderOptions={docHolderOptions}
                                            existingDocuments={otherDocuments}
                                            categoryCounts={docCategoryCounts}
                                            identityCategoryId={identityCategoryId}
                                            identitySlotsByHolder={identitySlotsByHolder}
                                            canView={effectivePermissions.canViewDocuments}
                                            canUpload={effectivePermissions.canUploadDocuments && proposal?.stage !== 'Recusado RGPD'}
                                            canDelete={effectivePermissions.canDeleteDocuments && proposal?.stage !== 'Recusado RGPD'}
                                            docsSubmitted={docsSubmitted}
                                            docsApproved={docsApproved}
                                        />
                                    </section>
                                )}

                                {/* LF-1460 — Documentos do Imóvel (avaliação bancária): o pedido
                                    ao cliente, o que ele já enviou e «Avaliação pedida em
                                    <data>» (estado dentro de Banco Selecionado). */}
                                {showPropertyDocs && (
                                    <section id="property-docs-section" className="mb-6 sm:mb-8">
                                        <PropertyDocsCard proposalId={proposal?.id} request={propertyDocsRequest} />
                                    </section>
                                )}
                            </TabsContent>

                            {/* Bancos e simulações — comunicação com os bancos, mapa de simulações e bancos mutuantes */}
                            <TabsContent value="bancos" forceMount className="mt-6 data-[state=inactive]:hidden">
                                {/* Comunicação com os Bancos — lembretes e emails aos bancos
                                    (pedido de simulações). Só existe depois de a GC ter
                                    interagido com os bancos através de "Enviar para os
                                    bancos" (envio ou agendamento) — até lá o ponto de
                                    entrada é esse botão no painel de documentos, que
                                    agora continua lá para os envios seguintes (LF-353).
                                    Posição: por baixo das notas, decisão do cliente 18/08. */}
                                {showBanksCommunicationCard && (
                                    <section className="mb-6 sm:mb-8">
                                        <BanksCommunicationCard
                                            proposalId={proposal?.id}
                                            bankContacts={bankContacts}
                                            scheduledBankSends={scheduledBankSends}
                                            bankEmailLogs={bankEmailLogs}
                                            bankResponses={bankResponses}
                                            banksDailyReminderTime={banksDailyReminderTime}
                                            banksReminderInterval={banksReminderInterval}
                                            banksAutoRemindersEnabled={banksAutoRemindersEnabled}
                                            banksFirstSentAt={banksFirstSentAt}
                                            banksNextReminderOn={banksNextReminderOn}
                                            processDocuments={bankAttachableDocuments}
                                            banksRespondedAt={banksRespondedAt}
                                            banksRespondedByName={banksRespondedByName}
                                            canManage={effectivePermissions.canSendToBanks}
                                        />
                                    </section>
                                )}

                                {/* Mapa de Simulações + Bancos Mutuantes (Gestor Responsável, FINES,
                                    relatório) — no MESMO card, separados por uma linha. Both
                                    belong to the bank-negotiation phase, so they appear from
                                    "Documentos Aprovados" onwards; see showSimulationMap in
                                    ProcessManagementController. */}
                                {showSimulationMap && (
                                <section className="mb-6 sm:mb-8">
                                    <div className="bg-white rounded-2xl shadow-sm overflow-hidden">
                                        {/* key={proposal?.id}: navegar entre processos remonta o
                                            cartão do zero — nenhum estado do mapa (cenários, refs
                                            de auto-save, revisão de FINE) sobrevive a uma troca de
                                            processo (endurecimento barato apurado na LF-1127). */}
                                        <SimulationMapCard
                                            key={proposal?.id}
                                            processId={processId}
                                            proposalId={proposal?.id}
                                            processNumber={displayNumber}
                                            initialScenarios={proposal?.simulationScenarios || []}
                                            initialMapVersion={proposal?.simulationMapVersion || 0}
                                            initialMapSavedAt={proposal?.simulationMapSavedAt || null}
                                            canEdit={effectivePermissions.canEditSimulationMap}
                                            defaultLoanCapital={fundingProposal.loan_capital ? parseFloat(fundingProposal.loan_capital).toFixed(2) : ""}
                                            fineProcessAmount={fineProcessLoanAmount(fundingProposal.loan_capital, fundingProposal.requested_capital)}
                                            financingType={fundingProposal.financing_type || ""}
                                            exclusiveBankColumn={exclusiveBankColumn}
                                            defaultAcquisition={fundingProposal.acquisition_value ? parseFloat(fundingProposal.acquisition_value).toFixed(2) : ""}
                                            onRegisterPdf={(fn, idx, insuranceFn, flushSaveFn, orphaned, sendFineWarningsFn) => {
                                                mapPdfBlobRef.current = fn;
                                                sendFineWarningsRef.current = sendFineWarningsFn || null;
                                                mapScenarioIdxRef.current = idx;
                                                insurancePdfBlobRef.current = insuranceFn || null;
                                                mapFlushSaveRef.current = flushSaveFn || null;
                                                // LF-100233 — só atualiza o estado quando o conjunto muda de facto,
                                                // para não gerar um re-render a cada render do SimulationMapCard.
                                                const next = orphaned || [];
                                                setOrphanedBankNames(prev => (
                                                    prev.length === next.length && prev.every((v, i) => v === next[i])
                                                ) ? prev : next);
                                            }}
                                            fineExtractionEnabled={fineExtractionEnabled}
                                            lifeQuoteCoverages={lifeQuoteCoverages}
                                            bankContacts={bankContacts}
                                            clientName={holder1Data.id ? (holder1Data.holderName || holder1Data.name || '') : ''}
                                            onRegisterFineAnalyzer={(fn, actions) => { fineAnalyzerRef.current = fn; fineActionsRef.current = actions || null; }}
                                            onFineAnalyzingChange={setFineAnalyzing}
                                            onFineErrorChange={setFineAnalyzeError}
                                            bankFines={bankFines}
                                            bankChoice={bankChoice}
                                            dpaCompositions={dpaCompositions}
                                        />
                                        {effectivePermissions.canSendToBanks && (
                                            <BanksProcessCard
                                                proposalId={proposal?.id}
                                                banks={processBankManagers}
                                                fines={bankFines}
                                                clientReport={clientReport}
                                                getMapPdfBlob={() => (mapPdfBlobRef.current ? mapPdfBlobRef.current() : null)}
                                                getActiveScenarioIndex={() => mapScenarioIdxRef.current ?? 0}
                                                getInsurancePdfBlob={() => (insurancePdfBlobRef.current ? insurancePdfBlobRef.current() : null)}
                                                flushMapSave={() => (mapFlushSaveRef.current ? mapFlushSaveRef.current() : Promise.resolve(true))}
                                                orphanedBankNames={orphanedBankNames}
                                                getSendFineWarnings={() => (sendFineWarningsRef.current ? sendFineWarningsRef.current() : [])}
                                                bankChoice={bankChoice}
                                                canManage={effectivePermissions.canSendToBanks}
                                                aiEnabled={fineExtractionEnabled}
                                                onAnalyzeFine={fineExtractionEnabled && effectivePermissions.canEditSimulationMap ? () => fineAnalyzerRef.current?.() : null}
                                                fineAnalyzing={fineAnalyzing}
                                                fineError={fineAnalyzeError}
                                                onRetryFine={() => fineActionsRef.current?.retry?.()}
                                                onDismissFineError={() => fineActionsRef.current?.dismiss?.()}
                                            />
                                        )}
                                    </div>
                                </section>
                                )}
                            </TabsContent>

                            {/* Notas e histórico — notas, conversa de WhatsApp, email do processo, emails enviados e simulador DEV */}
                            <TabsContent value="notas" forceMount className="mt-6 data-[state=inactive]:hidden">
                                {/* LF-100452 — a timeline única substitui as Notas, a Conversa
                                    WhatsApp, o Email do processo e os Emails enviados. Com
                                    PROCESS_TIMELINE_ENABLED=false voltam os quatro cartões. */}
                                {timelineEnabled && !proposal?.is_mock ? (
                                    <section className="mb-6 sm:mb-8">
                                        {/* LF-1469 — «Enviar email» (ao cliente) é um dos três botões
                                            da caixa: o botão solto que aqui estava saiu. O mesmo
                                            modal, os envios e as respostas pelo link vivem no fio,
                                            em «Emails». */}
                                        <ProcessTimeline
                                            proposalId={proposal?.id}
                                            detailKey={proposal?.number || proposal?.id}
                                            revision={stateRevision}
                                            userId={auth?.user?.id}
                                            canAddNote={effectivePermissions.canAddProcessNote}
                                            canEmailClient={!!effectivePermissions.canSendClientEmail}
                                            whatsappMeta={proposal?.whatsappMeta || null}
                                            whatsappHint={whatsappReplyHint(proposal?.whatsappMeta || null, holderNouns)}
                                            notice={<WhatsAppSamePhoneNotice meta={proposal?.whatsappMeta || null} />}
                                            saveCategoryOptions={whatsappSaveCategoryOptions(docCategoryOptions, identityCategoryId)}
                                            holderOptions={docHolderOptions}
                                            onDocumentsChanged={() => router.reload({ only: LIVE_SYNC_PROPS, preserveScroll: true, preserveState: true })}
                                            renderNoteComposer={({ preset, onDone, onCancel }) => (
                                                <ProcessNotesCard
                                                    key={preset}
                                                    composerOnly
                                                    preset={preset}
                                                    onDone={onDone}
                                                    onCancel={onCancel}
                                                    proposalId={proposal?.id}
                                                    auth={auth}
                                                    canAdd={effectivePermissions.canAddProcessNote}
                                                    hasPartner={!!businessPartnerData}
                                                    whatsappMeta={proposal?.whatsappMeta || null}
                                                />
                                            )}
                                        />
                                    </section>
                                ) : (
                                <section className="mb-6 sm:mb-8">
                                    <ProcessNotesCard
                                        proposalId={proposal?.id}
                                        initialNotes={proposal?.process_notes || []}
                                        auth={auth}
                                        canAdd={effectivePermissions.canAddProcessNote}
                                        canEmailClient={!proposal?.is_mock && !!effectivePermissions.canSendClientEmail}
                                        hasPartner={!!businessPartnerData}
                                        whatsappMeta={proposal?.whatsappMeta || null}
                                    />
                                </section>
                                )}

                                {/* WhatsApp conversation — read-only thread (LF-152). Writing
                                    to the client is in "Notas sobre o processo". */}
                                {!timelineEnabled && !proposal?.is_mock && (
                                    <section className="mb-6 sm:mb-8">
                                        <WhatsAppLogCard
                                            logs={proposal?.whatsappLogs || []}
                                            meta={proposal?.whatsappMeta || null}
                                            proposalId={proposal?.id}
                                            userId={auth?.user?.id}
                                            saveCategoryOptions={whatsappSaveCategoryOptions(docCategoryOptions, identityCategoryId)}
                                            holderOptions={docHolderOptions}
                                        />
                                    </section>
                                )}

                                {/* Email do processo (LF-100372): os emails da caixa da
                                    gestora ligados a este processo, nos dois sentidos,
                                    com resposta e «Guardar como documento». Só para a
                                    regra dos Bancos Mutuantes (permissão do servidor). */}
                                {!timelineEnabled && !proposal?.is_mock && effectivePermissions.canUseProcessEmail && (
                                    <section className="mb-6 sm:mb-8">
                                        <ProcessEmailCard
                                            proposalId={proposal?.id}
                                            revision={stateRevision}
                                            onDocumentsChanged={() => router.reload({ only: LIVE_SYNC_PROPS, preserveScroll: true, preserveState: true })}
                                        />
                                    </section>
                                )}

                                {/* Sent Emails Registry.
                                    Below the conversation, not above it: the bottom
                                    margin is the one that has to stay conditional,
                                    because whichever card sits last here is followed by
                                    the DEV simulator only outside production. */}
                                {!timelineEnabled && !proposal?.is_mock && (
                                    <section className={devDebug?.remindersEnabled ? "mb-6 sm:mb-8" : ""}>
                                        <EmailLogCard logs={proposal?.emailLogs || []} />
                                    </section>
                                )}

                                {/* DEV-only reminder-day simulator */}
                                {devDebug?.remindersEnabled && !proposal?.is_mock && (
                                    <section>
                                        <DevReminderDebugCard proposalId={proposal?.id} />
                                    </section>
                                )}
                            </TabsContent>
                        </Tabs>

                        {/* Modais da página (fora dos separadores: abrem por cima de todos). */}
                        {/* Modal de envio (imediato / agendado) aos bancos. */}
                        <SendToBanksModal
                            open={bankModalOpen}
                            onClose={() => setBankModalOpen(false)}
                            proposalId={proposal?.id}
                            bankContacts={bankContacts}
                            selectedDocumentIds={bankModalDocIds}
                            draft={bankSendDraft}
                            previousSends={lastBankSendByName}
                        />

                        {/* RGPD consent proof modal — opens from the green
                            "RGPD aceite" pill so the gestor can see the exact
                            data the client confirmed when signing. */}
                        {rgpdProofConsent && (
                            <RgpdConsentProofModal
                                consent={rgpdProofConsent}
                                onClose={() => setRgpdProofConsent(null)}
                            />
                        )}

                        {/* Reject docs modal */}
                        <CancelReasonModal
                            open={cancelReasonModalOpen}
                            status={currentStage}
                            value={cancelReason}
                            onChange={setCancelReason}
                            onConfirm={handleConfirmCancelReason}
                            onClose={() => { setCancelReasonModalOpen(false); setCancelReason(''); setResendClientEmail(false); }}
                            saving={isSaving}
                            resendClientEmail={resendClientEmail}
                            onResendClientEmailChange={setResendClientEmail}
                        />
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
        </CollapseMemoryProvider>
    );
}

