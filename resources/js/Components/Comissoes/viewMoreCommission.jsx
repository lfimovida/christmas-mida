import { handleToast } from "@/Components/toast";
import { Button } from "@/Components/ui/button";
import { Card, CardContent } from "@/Components/ui/card";
import { ScrollArea } from "@/Components/ui/scroll-area";
import { Sheet, SheetContent, SheetHeader, SheetTrigger } from "@/Components/ui/sheet";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/Components/ui/tabs";
import { formatarCurrency } from "@/lib/format-currency";
import { formatDatePt } from "@/lib/formatPtDate";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { Calendar, Eye, LucideBookUser, ReceiptEuroIcon, User, Wallet, FileCheck, FileText, Download, Plus, Pencil, Trash2, X, RotateCcw } from "lucide-react";
import { FaSpinner } from "react-icons/fa";
import { MdOutlineFileUpload, MdCheckCircle, MdDelete, MdClose } from 'react-icons/md';
import { useDropzone } from 'react-dropzone';
import { useState, useCallback } from 'react';
import { maybeCompressImage } from '@/lib/compressImage';
import ComissionPdfGenerator from "./pdfGenerator";
import { router, usePage } from "@inertiajs/react";
import { apiUrl } from '@/Utils/apiUrl';
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

export function ViewMoreCommission({ children, commissionId, month, year }) {
  const queryClient = useQueryClient();
  const { props: pageProps } = usePage();
  const currentUserRoles = pageProps?.auth?.user?.roles ?? [];
  const canManageExclusions = currentUserRoles.includes('CEO') || currentUserRoles.includes('FinancialDirector');
  const [previewFile, setPreviewFile] = useState(null);
  const [isUploading, setIsUploading] = useState(false);
  const [showAdjustmentForm, setShowAdjustmentForm] = useState(false);
  const [adjustmentDesc, setAdjustmentDesc] = useState('');
  const [adjustmentAmount, setAdjustmentAmount] = useState('');
  const [adjustmentCategory, setAdjustmentCategory] = useState('other');

  const { data: commissionSummary, isLoading, error, isError } = useQuery({
    queryKey: ["commission-summary", commissionId],
    queryFn: async () => {
      try {
        // Use web-api route which has proper session auth (moved from api.php to web.php)
        const url = apiUrl(`/web-api/commission-summary/${commissionId}`);

        // Use window.axios to get default headers from bootstrap.js
        const response = await window.axios.get(url);
        return response.data;
      } catch (error) {
        throw error;
      }
    },
    enabled: !!commissionId,
    retry: 1,
  });

  // Gestor(a) de Crédito: recibo só de financiamentos — esconder tudo o que é
  // seguros (Total API, Valor em Carteira, Apólices). O role é o do dono do
  // recibo, para que CEO/Direção Financeira também o vejam credit-only.
  const isCreditManager = commissionSummary?.user?.role === 'CreditTeamManager';

  const translateStatus = (status) => {
    switch (status) {
      case 'pending-receipt': return 'Pendente de Recibo';
      case 'pending-payment': return 'Pendente de Pagamento';
      case 'paid': return 'Pago';
      default: return status;
    }
  };

  const uploadFile = useCallback(async (file) => {
    setIsUploading(true);
    try {
      const formData = new FormData();
      formData.append('file', file);
      const response = await window.axios.post(apiUrl(`/api/commissions/${commissionId}/receipt`), formData);
      const result = response.data;
      if (result.success) {
        handleToast({ message: 'Recibo carregado com sucesso!', type: 'success' });
        queryClient.invalidateQueries(['commission-summary', commissionId]);
        router.reload({ only: ['monthlySummaries', 'commissions'], preserveScroll: true });
        setPreviewFile(null);
      } else {
        throw new Error(result.message || 'Erro ao carregar o recibo.');
      }
    } catch (error) {
      const serverMessage = error.response?.data?.message || Object.values(error.response?.data?.errors || {}).flat()[0];
      handleToast({ message: serverMessage || error.message || 'Erro ao carregar o recibo.', type: 'error' });
    } finally {
      setIsUploading(false);
    }
  }, [commissionId]);

  const handleConfirmUpload = () => {
    if (previewFile) {
      uploadFile(previewFile);
    }
  };

  const onDrop = useCallback(async (acceptedFiles) => {
    const file = acceptedFiles[0];
    if (file) {
      const validTypes = ['application/pdf', 'image/jpeg', 'image/jpg', 'image/png'];
      if (!validTypes.includes(file.type)) {
        handleToast({ message: 'Tipo de ficheiro inválido. Use PDF, JPG ou PNG.', type: 'error' });
        return;
      }
      // Validate file size (16MB max) for non-image files only.
      // Images are compressed before upload so any size is acceptable here.
      if (!file.type.startsWith('image/') && file.size > 16 * 1024 * 1024) {
        handleToast({ message: 'O ficheiro excede o tamanho máximo de 16MB.', type: 'error' });
        return;
      }
      try {
        const compressed = await maybeCompressImage(file);
        setPreviewFile(compressed);
      } catch (err) {
        if (err?.imageTooLarge) {
          handleToast({
            message: 'Imagem demasiado grande',
            type: 'error',
            description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
          });
        }
      }
    }
  }, []);

  const { getRootProps, getInputProps, isDragActive } = useDropzone({
    onDrop,
    accept: {
      'application/pdf': ['.pdf'],
      'image/jpeg': ['.jpg', '.jpeg'],
      'image/png': ['.png'],
    },
    multiple: false,
  });

  return (
    <Sheet modal={false}>
      <SheetTrigger asChild>
        {children}
      </SheetTrigger>
      <SheetContent className='rounded-2xl shadow-sm mr-2 h-[98%] mt-2 p-0 overflow-hidden border-0' closeClassName='text-white hover:bg-white/10'>
        <SheetHeader className='bg-primary overflow-hidden'>
          <div className="flex items-start px-4 py-8 flex-col justify-center">
            <h2 className="text-2xl font-medium text-white">Resumo da Comissão</h2>
            <div className="w-full flex items-center gap-2 ">
              <span className={`mt-4 uppercase p-2 text-xs font-bold rounded-lg w-full max-w-[200px] ${
                commissionSummary?.status === 'pending-receipt' 
                  ? 'bg-red-200 text-red-700' 
                  : commissionSummary?.status === 'pending-payment'
                  ? 'bg-yellow-200 text-yellow-700'
                  : commissionSummary?.status === 'paid'
                  ? 'bg-green-200 text-green-700'
                  : 'bg-white text-accent-ink'
              }`}>
                {commissionSummary ? translateStatus(commissionSummary.status) : '...'}
              </span>
            </div>
          </div>
        </SheetHeader>

        <Tabs defaultValue="detail" className="w-full border-0 mt-4">
          <TabsList className='flex items-center gap-2 bg-transparent border-b border-b-neutral-50 shadow-none'>
            <TabsTrigger value="detail"
              className='data-[state=active]:border-0
          data-[state=active]:shadow-none
          data-[state=active]:border-b-2
          data-[state=active]:rounded-none
          data-[state=active]:border-b-primary
           data-[state=active]:text-primary
          '>
              Detalhes
            </TabsTrigger>
            <TabsTrigger value="generate-receipt"
              className='data-[state=active]:border-0
          data-[state=active]:shadow-none
          data-[state=active]:border-b-2
          data-[state=active]:rounded-none
          data-[state=active]:border-b-primary
           data-[state=active]:text-primary'
            >
              Gerar resumo
            </TabsTrigger>
            <TabsTrigger value="receipt"
              className='data-[state=active]:border-0
          data-[state=active]:shadow-none
          data-[state=active]:border-b-2
          data-[state=active]:rounded-none
          data-[state=active]:border-b-primary
           data-[state=active]:text-primary'
            >
              Recibo
            </TabsTrigger>
          </TabsList>

          <TabsContent value="detail" className='overflow-y-auto max-h-[calc(98vh-200px)] pb-4'>
            {isError ? (
              <div className="flex flex-col w-full h-64 items-center justify-center gap-2 p-4">
                <div className="text-red-500 text-center">
                  <p className="font-bold mb-2">Erro ao carregar dados da comissão</p>
                  <p className="text-sm text-neutral-700">
                    {error?.response?.data?.error || error?.message || 'Ocorreu um erro ao carregar os dados. Tente novamente.'}
                  </p>
                  {error?.response?.status === 404 && (
                    <p className="text-xs text-neutral-600 mt-2">Comissão não encontrada</p>
                  )}
                  {error?.response?.status === 401 && (
                    <p className="text-xs text-neutral-600 mt-2">Sessão expirada. Por favor, recarregue a página.</p>
                  )}
                </div>
              </div>
            ) : (
              <div className="flex  border-b-neutral-50 flex-col ">
                <div className="px-4 flex items-center gap-2 mt-4">
                  <div className="p-3 bg-sky-100 rounded-lg">
                    <ReceiptEuroIcon className="text-accent-ink" />
                  </div>
                  <div className="flex flex-col">
                    <span className="font-medium text-primary">Comissão {month}/{year}</span>
                    <span className="text-sm font-bold text-primary">
                      Valor Bruto: {formatarCurrency(commissionSummary?.gross_commission || 0)}
                    </span>
                    {/* LF-1599: o Valor Bruto é o gravado, já sem as devoluções de canceladas. */}
                    {commissionSummary?.commission_refund_total > 0 && (
                      <span className="text-xs text-neutral-600">
                        Já descontada a comissão a devolver: {formatarCurrency(commissionSummary.commission_refund_total)}
                      </span>
                    )}
                    <span className="text-sm font-bold text-green-700">
                      Valor Líquido: {formatarCurrency(commissionSummary?.net_amount || 0)}
                    </span>
                  </div>
                </div>

                {/* LF-100574: excluding/restoring a line only moves the stored gross and net at the next generation (LF-1599: the gross shown is the stored one). */}
                {commissionSummary?.exclusions_pending && (
                  <p className="mx-4 mt-3 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 text-xs text-amber-800">
                    {commissionSummary?.month_locked
                      ? (canManageExclusions
                        ? 'Este mês já fechou (recibos carregados ou comissões pagas) antes de as linhas excluídas ou restauradas serem aplicadas: o Valor Bruto e o Valor Líquido não as incluem e já não podem ser recalculados. Para corrigir, use «Adicionar Ajuste».'
                        : 'Foram alteradas linhas desta comissão depois de o mês fechar; o Valor Bruto e o Valor Líquido não incluem essas alterações.')
                      : (canManageExclusions
                        ? 'Há linhas excluídas ou restauradas desde a última geração. O Valor Bruto e o Valor Líquido só são recalculados quando voltar a gerar as comissões deste mês em «Gerar comissões».'
                        : 'Foram alteradas linhas desta comissão. O Valor Bruto e o Valor Líquido ainda vão ser atualizados.')}
                  </p>
                )}

                {!isCreditManager && (
                  <div className="px-4 flex items-center gap-2 mt-4">
                    <div className="p-3 bg-sky-100 rounded-lg">
                      <Calendar className="text-primary" />
                    </div>
                    <div className="flex flex-col">
                      <span className="font-medium text-primary">Total API</span>
                      <span className="text-sm">{formatarCurrency(commissionSummary?.total_api || 0)}</span>
                    </div>
                  </div>
                )}

                {!isCreditManager && (
                  <div className="px-4 flex items-center gap-2 mt-4">
                    <div className="p-3 bg-green-100 rounded-lg">
                      <Wallet className="text-green-700" />
                    </div>
                    <div className="flex flex-col">
                      <span className="font-medium text-primary">Valor em Carteira</span>
                      <span className="text-sm font-bold text-green-700">
                        {formatarCurrency(commissionSummary?.user?.wallet_value || 0)}
                      </span>
                    </div>
                  </div>
                )}

                {commissionSummary?.cancellation_debt_created > 0 && (
                  <div className="px-4 mt-4">
                    <Card className="bg-red-50 border-red-200">
                      <CardContent className="p-4">
                        <h3 className="font-bold text-red-700 mb-2">⚠️ Dívida de Cancelados</h3>
                        <div className="space-y-1">
                          <div className="flex justify-between">
                            <span className="text-sm">Gerado este mês:</span>
                            <span className="font-bold text-red-600">
                              {formatarCurrency(commissionSummary.cancellation_debt_created)}
                            </span>
                          </div>
                          <div className="flex justify-between">
                            <span className="text-sm">Total de dívida:</span>
                            <span className="font-bold text-red-600">
                              {formatarCurrency(commissionSummary.debt_balance || 0)}
                            </span>
                          </div>
                          <div className="flex justify-between">
                            <span className="text-sm">Fundo de retenção de cancelados:</span>
                            <span className="font-bold text-neutral-800">
                              {formatarCurrency(commissionSummary.retention_fund_total || 0)}
                              {commissionSummary.retention_fund_cap > 0 && (
                                <span className="ml-1 text-xs font-normal text-neutral-600">
                                  / {formatarCurrency(commissionSummary.retention_fund_cap)}
                                  {commissionSummary.retention_fund_remaining === 0 && ' (limite atingido)'}
                                </span>
                              )}
                            </span>
                          </div>
                        </div>
                      </CardContent>
                    </Card>
                  </div>
                )}

                {commissionSummary?.debt_balance > 0 && !commissionSummary?.cancellation_debt_created && (
                  <div className="px-4 mt-4">
                    <Card className="bg-orange-50 border-orange-200">
                      <CardContent className="p-4">
                        <h3 className="font-bold text-orange-700 mb-2">Dívida de Cancelados</h3>
                        <div className="space-y-1">
                          <div className="flex justify-between">
                            <span className="text-sm">Total de dívida acumulada:</span>
                            <span className="font-bold text-orange-700">
                              {formatarCurrency(commissionSummary.debt_balance)}
                            </span>
                          </div>
                          <div className="flex justify-between">
                            <span className="text-sm">Fundo de retenção de cancelados:</span>
                            <span className="font-bold text-neutral-800">
                              {formatarCurrency(commissionSummary.retention_fund_total || 0)}
                              {commissionSummary.retention_fund_cap > 0 && (
                                <span className="ml-1 text-xs font-normal text-neutral-600">
                                  / {formatarCurrency(commissionSummary.retention_fund_cap)}
                                  {commissionSummary.retention_fund_remaining === 0 && ' (limite atingido)'}
                                </span>
                              )}
                            </span>
                          </div>
                        </div>
                      </CardContent>
                    </Card>
                  </div>
                )}

                {commissionSummary?.insurance_totals && Object.keys(commissionSummary.insurance_totals).length > 0 && (
                  <div className="px-4 mt-4">
                    <Card className="bg-green-50 border-green-200">
                      <CardContent className="p-4">
                        <h3 className="font-bold text-green-700 mb-2">💰 Rappel (Bónus)</h3>
                        <div className="space-y-1">
                          <div className="flex justify-between">
                            <span className="text-sm">Bónus a Receber:</span>
                            <span className="font-bold text-green-700">
                              {formatarCurrency(
                                Object.values(commissionSummary.insurance_totals).reduce(
                                  (s, t) => s + (t?.bonus_receivable || 0), 0
                                )
                              )}
                            </span>
                          </div>
                          {Object.values(commissionSummary.insurance_totals).reduce(
                            (s, t) => s + (t?.bonus_refund || 0), 0
                          ) > 0 && (
                            <div className="flex justify-between">
                              <span className="text-sm">Bónus a Devolver:</span>
                              <span className="font-bold text-red-600">
                                {formatarCurrency(
                                  Object.values(commissionSummary.insurance_totals).reduce(
                                    (s, t) => s + (t?.bonus_refund || 0), 0
                                  )
                                )}
                              </span>
                            </div>
                          )}
                        </div>
                      </CardContent>
                    </Card>
                  </div>
                )}

                {!isCreditManager && (
                <>
                <div className="w-full bg-neutral-50 h-[1px] mt-6"></div>
                <div className="mt-2">
                  <span className="uppercase text-xs text-primary px-4 font-bold">Apólices:</span>

                  <ScrollArea className='h-[250px] mt-4'>
                    {
                      isLoading ? (
                        <div className="flex flex-col w-full h-64 items-center justify-center gap-2">
                          <FaSpinner size={32} className="text-accent-ink animate-spin" />
                          <span className="text-sm text-center">Carregando...</span>
                        </div>
                      ) : commissionSummary?.policies && commissionSummary.policies.length > 0 ? (
                        commissionSummary.policies.map((policy) => {
                          const isExcluded = !!policy.excluded_at;
                          const isCancelledLine = policy.status === 'C';
                          return (
                            <Card key={policy.id} className='my-2 border-0 shadow-none rounded-none'>
                              <CardContent className='p-0 border-b border-b-neutral-100'>
                                <div className={`flex items-center justify-between p-4 ${isExcluded ? 'opacity-50' : ''}`}>
                                  <div className="flex flex-col">
                                    <span className={`text-sm font-bold uppercase text-primary ${isExcluded ? 'line-through' : ''}`}>
                                      {policy.policy_number}
                                      {isCancelledLine && <span className="ml-2 text-xs bg-red-100 text-red-700 px-2 py-0.5 rounded-lg">CANCELADA</span>}
                                      {isExcluded && <span className="ml-2 text-xs bg-neutral-100 text-neutral-800 px-2 py-0.5 rounded-lg">EXCLUÍDA</span>}
                                    </span>
                                    <span className={`font-medium ${isCancelledLine ? 'text-red-600' : 'text-neutral-600'} ${isExcluded ? 'line-through' : ''}`}>
                                      {isCancelledLine ? '-' : ''}{formatarCurrency(policy.total_commission)}
                                    </span>
                                    <span className="text-xs text-neutral-600">{policy.insurance_type} · {policy.type}</span>
                                  </div>
                                  {canManageExclusions && commissionSummary?.status !== 'paid' && (
                                    isExcluded ? (
                                      <button
                                        title="Restaurar linha"
                                        onClick={async () => {
                                          try {
                                            await window.axios.post(`/web-api/commission-policy/${policy.id}/restore`);
                                            handleToast({ message: 'Linha restaurada', type: 'success' });
                                            queryClient.invalidateQueries(['commission-summary', commissionId]);
                                            // LF-100574: refresh the list behind the sheet (its pending state).
                                            router.reload({ only: ['monthlySummaries', 'commissions'], preserveScroll: true });
                                          } catch (e) {
                                            // LF-100434 — a recusa de mês fechado vem com a razão em pt-PT.
                                            handleToast({ message: e?.response?.data?.error || 'Erro ao restaurar', type: 'error' });
                                          }
                                        }}
                                        className="text-green-700 hover:text-green-800 p-1"
                                      >
                                        <RotateCcw size={16} />
                                      </button>
                                    ) : (
                                      <button
                                        title="Excluir esta linha do recibo"
                                        onClick={async () => {
                                          if (!confirm(`Excluir a linha ${policy.policy_number}? Não vai aparecer nas linhas do PDF (o Valor Bruto e o Valor Líquido são recalculados quando voltar a gerar as comissões do mês).`)) return;
                                          try {
                                            await window.axios.post(`/web-api/commission-policy/${policy.id}/exclude`, { reason: '' });
                                            handleToast({ message: 'Linha excluída', type: 'success' });
                                            queryClient.invalidateQueries(['commission-summary', commissionId]);
                                            // LF-100574: refresh the list behind the sheet (its pending state).
                                            router.reload({ only: ['monthlySummaries', 'commissions'], preserveScroll: true });
                                          } catch (e) {
                                            handleToast({ message: e?.response?.data?.error || 'Erro ao excluir', type: 'error' });
                                          }
                                        }}
                                        className="text-red-500 hover:text-red-700 p-1"
                                      >
                                        <X size={16} />
                                      </button>
                                    )
                                  )}
                                </div>
                              </CardContent>
                            </Card>
                          );
                        })
                      ) : (
                        <div className="flex flex-col w-full h-64 items-center justify-center gap-2">
                          <p className="text-sm text-neutral-600">Nenhuma apólice encontrada</p>
                        </div>
                      )
                    }
                  </ScrollArea>
                </div>
                </>
                )}

                {/* Override de Equipa — apenas para Gestora de Crédito */}
                {commissionSummary?.team_overrides && commissionSummary.team_overrides.length > 0 && (
                  <>
                    <div className="w-full bg-neutral-50 h-[1px] mt-6"></div>
                    <div className="mt-4 px-4">
                      <span className="uppercase text-xs text-primary font-bold">
                        Override de Equipa ({commissionSummary.team_overrides[0]?.override_rate != null
                          ? `${parseFloat((commissionSummary.team_overrides[0].override_rate * 100).toFixed(3))}%`
                          : '—'})
                      </span>
                      <div className="mt-3 space-y-1">
                        {commissionSummary.team_overrides.map((o, idx) => (
                          <div key={idx} className="flex justify-between text-sm py-1 border-b border-neutral-50">
                            <div className="flex flex-col">
                              <span className="font-medium text-primary">{o.member_name}</span>
                              <span className="text-xs text-neutral-600">{o.member_role}</span>
                            </div>
                            <div className="flex flex-col items-end">
                              <span className="font-bold text-neutral-800">{formatarCurrency(o.override_amount)}</span>
                              <span className="text-xs text-neutral-600">escriturado {formatarCurrency(o.base_amount)}</span>
                            </div>
                          </div>
                        ))}
                        <div className="flex justify-between text-sm pt-2 font-bold text-primary">
                          <span>Total Override</span>
                          <span>{formatarCurrency(commissionSummary.team_overrides.reduce((s, o) => s + (o.override_amount || 0), 0))}</span>
                        </div>
                      </div>
                    </div>
                  </>
                )}

                {/* Manual Adjustments Section */}
                <div className="w-full bg-neutral-50 h-[1px] mt-6"></div>
                <div className="mt-4 px-4">
                  <div className="flex items-center justify-between mb-3">
                    <div className="flex items-center gap-2">
                      <div className="p-2 bg-amber-100 rounded-lg">
                        <FileText size={16} className="text-amber-600" />
                      </div>
                      <span className="text-sm font-bold text-primary">Ajustes Manuais</span>
                      {commissionSummary?.adjustments?.length > 0 && (
                        <span className="bg-amber-100 text-amber-700 text-xs font-bold px-2 py-0.5 rounded-full">
                          {commissionSummary.adjustments.length}
                        </span>
                      )}
                    </div>
                    {commissionSummary?.status !== 'paid' && (
                      <Button variant="secondary" size="sm"
                        onClick={() => setShowAdjustmentForm(!showAdjustmentForm)}
                      >
                        <Plus size={14} className="mr-1" />
                        Adicionar Ajuste
                      </Button>
                    )}
                  </div>

                  {showAdjustmentForm && (
                    <div className="bg-blue-50 border border-blue-200 rounded-lg p-4 mb-3 space-y-3">
                      <div>
                        <label className="text-xs font-medium text-neutral-700 mb-1 block">Descrição</label>
                        <input
                          type="text"
                          placeholder="ex: Retificação Royal"
                          value={adjustmentDesc}
                          onChange={(e) => setAdjustmentDesc(e.target.value)}
                          className={cn(fieldClass(), "w-full")}
                        />
                      </div>
                      <div className="grid grid-cols-2 gap-3">
                        <div>
                          <label className="text-xs font-medium text-neutral-700 mb-1 block">Valor (€)</label>
                          <input
                            type="number"
                            step="0.01"
                            placeholder="0.00"
                            value={adjustmentAmount}
                            onChange={(e) => setAdjustmentAmount(e.target.value)}
                            className={cn(fieldClass(), "w-full")}
                          />
                        </div>
                        <div>
                          <label className="text-xs font-medium text-neutral-700 mb-1 block">Categoria</label>
                          <select
                            value={adjustmentCategory}
                            onChange={(e) => setAdjustmentCategory(e.target.value)}
                            className={cn(fieldClass(), "pr-10 w-full")}
                          >
                            <option value="correction">Correção</option>
                            <option value="bonus">Bónus</option>
                            <option value="penalty">Penalização</option>
                            <option value="other">Outro</option>
                          </select>
                        </div>
                      </div>
                      <div className="flex gap-2 pt-1">
                        <Button variant="secondary" size="sm" className="flex-1"
                          onClick={() => { setShowAdjustmentForm(false); setAdjustmentDesc(''); setAdjustmentAmount(''); }}
                        >
                          Cancelar
                        </Button>
                        <Button variant="dark" size="sm" className="flex-1"
                          onClick={async () => {
                            if (!adjustmentDesc || !adjustmentAmount) return;
                            try {
                              await window.axios.post(`/web-api/commission/${commissionId}/adjustments`, {
                                description: adjustmentDesc,
                                amount: parseFloat(adjustmentAmount),
                                category: adjustmentCategory,
                              });
                              setAdjustmentDesc(''); setAdjustmentAmount(''); setShowAdjustmentForm(false);
                              handleToast({ message: 'Ajuste adicionado!', type: 'success' });
                              queryClient.invalidateQueries(['commission-summary', commissionId]);
                            } catch (e) {
                              handleToast({ message: 'Erro ao adicionar ajuste', type: 'error' });
                            }
                          }}
                        >
                          Guardar
                        </Button>
                      </div>
                    </div>
                  )}

                  {commissionSummary?.adjustments?.length > 0 ? (
                    <div className="space-y-2">
                      {commissionSummary.adjustments.map((adj) => (
                        <div key={adj.id} className="flex items-center justify-between bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                          <div>
                            <p className="text-sm font-medium">{adj.description}</p>
                            <p className="text-xs text-neutral-600">{adj.category === 'correction' ? 'Correção' : adj.category === 'bonus' ? 'Bónus' : adj.category === 'penalty' ? 'Penalização' : 'Outro'} · {adj.created_by} · {adj.created_at}</p>
                          </div>
                          <div className="flex items-center gap-2">
                            <span className={`font-bold text-sm ${adj.amount >= 0 ? 'text-green-700' : 'text-red-600'}`}>
                              {adj.amount >= 0 ? '+' : ''}{formatarCurrency(adj.amount)}
                            </span>
                            {commissionSummary?.status !== 'paid' && (
                              <button
                                onClick={async () => {
                                  if (!confirm('Eliminar este ajuste?')) return;
                                  await window.axios.delete(`/web-api/commission/${commissionId}/adjustments/${adj.id}`);
                                  handleToast({ message: 'Ajuste removido!', type: 'success' });
                                  queryClient.invalidateQueries(['commission-summary', commissionId]);
                                }}
                                className="text-red-400 hover:text-red-600"
                              >
                                <Trash2 size={14} />
                              </button>
                            )}
                          </div>
                        </div>
                      ))}
                      <div className={`flex justify-between items-center px-4 py-3 rounded-lg mt-3 font-bold text-sm ${commissionSummary.adjustments_total >= 0 ? 'bg-green-50 border border-green-200' : 'bg-red-50 border border-red-200'}`}>
                        <span className="text-primary">Total Ajustes</span>
                        <span className={`text-base ${commissionSummary.adjustments_total >= 0 ? 'text-green-700' : 'text-red-600'}`}>
                          {commissionSummary.adjustments_total >= 0 ? '+' : ''}{formatarCurrency(commissionSummary.adjustments_total)}
                        </span>
                      </div>
                    </div>
                  ) : (
                    <p className="text-xs text-neutral-600 text-center py-2">Sem ajustes manuais</p>
                  )}
                </div>
              </div>
            )}
          </TabsContent>

          <TabsContent value="generate-receipt">
            {isLoading ? (
              <div className="flex flex-col w-full h-64 items-center justify-center gap-2">
                <FaSpinner size={32} className="text-accent-ink animate-spin" />
                <span className="text-sm text-center">Carregando dados para o resumo...</span>
              </div>
            ) : isError ? (
              <div className="flex flex-col w-full h-64 items-center justify-center gap-2 p-4">
                <div className="text-red-500 text-center">
                  <p className="font-bold mb-2">Erro ao carregar dados</p>
                  <p className="text-sm text-neutral-700">
                    {error?.response?.data?.error || error?.message || 'Não foi possível carregar os dados para gerar o resumo.'}
                  </p>
                </div>
              </div>
            ) : commissionSummary ? (
              <ComissionPdfGenerator
                groupData={{
                  id: commissionSummary.id,
                  name: `Comissão ${commissionSummary.month}/${commissionSummary.year}`,
                  month: commissionSummary.month,
                  year: commissionSummary.year,
                  status: commissionSummary.status,
                  total_amount: commissionSummary.gross_commission,
                  total_value: commissionSummary.net_amount,
                  gross_commission: commissionSummary.gross_commission,
                  retention_fund: commissionSummary.retention_fund,
                  commission_refund_total: commissionSummary.commission_refund_total,
                  net_amount: commissionSummary.net_amount,
                  cancellation_debt_created: commissionSummary.cancellation_debt_created,
                  cancellation_debt_deducted: commissionSummary.cancellation_debt_deducted,
                  debt_balance: commissionSummary.debt_balance,
                  retention_fund_total: commissionSummary.retention_fund_total,
                  retention_fund_cap: commissionSummary.retention_fund_cap,
                  retention_fund_remaining: commissionSummary.retention_fund_remaining,
                  publication_date: commissionSummary.created_at,
                  insurance_totals: commissionSummary.insurance_totals,
                  user: commissionSummary.user,
                  adjustments: commissionSummary.adjustments || [],
                  adjustments_total: commissionSummary.adjustments_total || 0,
                  published: commissionSummary.published || false,
                  // CreditTeamManager only — empty for every other role, so the
                  // override section/line stay hidden and their PDFs are unchanged.
                  team_overrides: commissionSummary.team_overrides || [],
                }}
                commissions={commissionSummary.policies || []}
                fundings={commissionSummary.fundings || []}
                fundingTotals={commissionSummary.funding_totals || {}}
              />
            ) : null}
          </TabsContent>

          <TabsContent value="receipt" className='px-4 py-4 overflow-y-auto'>
            <div className="flex flex-col space-y-4 max-w-full">
              <div className="mb-4">
                <h3 className="text-lg font-semibold text-primary mb-2">Recibo de Comissão</h3>
                <p className="text-sm text-neutral-700">
                  Faça upload do recibo desta comissão. O recibo é necessário para processar o pagamento.
                </p>
              </div>

              {commissionSummary?.has_receipt ? (
                <div className="space-y-4">
                  {/* Receipt Status */}
                  <div className="flex items-center gap-2 p-3 bg-green-50 border border-green-200 rounded-lg">
                    <MdCheckCircle className="text-green-700 flex-shrink-0" size={20} />
                    <div className="flex-1 min-w-0">
                      <p className="text-sm font-medium text-green-700">Recibo carregado</p>
                      <p className="text-xs text-green-700 truncate">{commissionSummary.receipt_file_name}</p>
                    </div>
                  </div>

                  {/* Action Buttons */}
                  <div className="flex flex-col gap-2">
                    <Button variant="secondary" size="sm" className="flex w-full"
                      onClick={() => window.open(apiUrl(`/api/commissions/${commissionId}/receipt/view`), '_blank')}
                    >
                      <FileCheck size={16} />
                      Recibo
                    </Button>
                    <Button variant="secondary" size="sm" className="flex w-full"
                      onClick={() => window.open(apiUrl(`/api/commissions/${commissionId}/receipt/download`), '_blank')}
                    >
                      <Download size={16} />
                      Descarregar Recibo
                    </Button>
                    {commissionSummary?.status !== 'paid' && (
                      <>
                        <Button variant="danger" size="sm" className="flex w-full"
                          onClick={async () => {
                            if (!confirm('Tem a certeza que deseja eliminar este recibo?')) {
                              return;
                            }
                            try {
                              const response = await window.axios.delete(apiUrl(`/api/commissions/${commissionId}/receipt`));
                              if (response.data.success) {
                                handleToast({ message: 'Recibo eliminado com sucesso!', type: 'success' });
                                queryClient.invalidateQueries(['commission-summary', commissionId]);
                                router.reload({ only: ['monthlySummaries', 'commissions'], preserveScroll: true });
                              } else {
                                throw new Error(response.data.message);
                              }
                            } catch (error) {
                              // LF-100724: a refused delete answers 500 with a pt-PT message; show it, not axios's text
                              handleToast({ message: error.response?.data?.message || error.message || 'Erro ao eliminar recibo', type: 'error' });
                            }
                          }}
                        >
                          <MdDelete size={16} />
                          Eliminar Recibo
                        </Button>
                      </>
                    )}
                  </div>
                </div>
              ) : (
                <div className="space-y-4">
                  {/* Upload Area */}
                  <div
                    {...getRootProps()}
                    className={`
                      border-2 border-dashed rounded-lg p-6 cursor-pointer transition-colors
                      ${isDragActive ? 'border-accent bg-accent/10' : 'border-neutral-200 hover:border-accent hover:bg-neutral-50'}
                      ${isUploading ? 'opacity-50 cursor-not-allowed' : ''}
                    `}
                  >
                    <input {...getInputProps()} disabled={isUploading} />
                    <div className="flex flex-col items-center justify-center gap-3">
                      <MdOutlineFileUpload
                        size={40}
                        className={isDragActive ? 'text-accent-ink' : 'text-neutral-600'}
                      />
                      <div className="text-center">
                        <p className="text-sm font-medium text-neutral-800 mb-1">
                          {isDragActive ? 'Solte o ficheiro aqui' : 'Clique ou arraste o recibo aqui'}
                        </p>
                        <p className="text-xs text-neutral-600">
                          PDF, JPG ou PNG
                        </p>
                      </div>
                    </div>
                  </div>

                  {previewFile && (
                    <div className="flex items-center gap-3 p-3 bg-blue-50 rounded-lg border border-blue-200">
                      <MdCheckCircle className="text-blue-600 flex-shrink-0" size={20} />
                      <div className="flex-1 min-w-0">
                        <p className="text-sm font-medium text-blue-900 truncate">{previewFile.name}</p>
                        <p className="text-xs text-blue-600">
                          {(previewFile.size / 1024).toFixed(2)} KB
                        </p>
                      </div>
                      <div className="flex gap-2 flex-shrink-0">
                        <Button variant="primary" size="sm"
                          onClick={handleConfirmUpload}
                          disabled={isUploading}
                        >
                          {isUploading ? 'A carregar...' : 'Confirmar'}
                        </Button>
                        <Button variant="secondary" size="sm"
                          onClick={() => setPreviewFile(null)}
                          disabled={isUploading}
                        >
                          <MdClose size={16} />
                        </Button>
                      </div>
                    </div>
                  )}
                </div>
              )}
            </div>
          </TabsContent>
        </Tabs>
      </SheetContent>
    </Sheet>
  );
}

