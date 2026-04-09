import { handleToast } from "@/Components/toast";
import { Button } from "@/Components/ui/button";
import { Card, CardContent } from "@/Components/ui/card";
import { ScrollArea } from "@/Components/ui/scroll-area";
import { Sheet, SheetContent, SheetHeader, SheetTrigger } from "@/Components/ui/sheet";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/Components/ui/tabs";
import { formatarCurrency } from "@/lib/format-currency";
import { formatDatePt } from "@/lib/formatPtDate";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { Calendar, Eye, LucideBookUser, ReceiptEuroIcon, User, Wallet, FileCheck, Download, Plus, Pencil, Trash2, X, RotateCcw } from "lucide-react";
import { FaSpinner } from "react-icons/fa";
import { MdOutlineFileUpload, MdCheckCircle, MdDelete, MdClose } from 'react-icons/md';
import { useDropzone } from 'react-dropzone';
import { useState, useCallback } from 'react';
import { maybeCompressImage } from '@/lib/compressImage';
import ComissionPdfGenerator from "./pdfGenerator";
import { router, usePage } from "@inertiajs/react";
import { apiUrl } from '@/Utils/apiUrl';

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
      const response = await fetch(apiUrl(`/api/commissions/${commissionId}/receipt`), {
        method: 'POST',
        headers: {
          'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'),
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: formData,
      });
      const result = await response.json();
      if (result.success) {
        handleToast({ message: 'Recibo carregado com sucesso!', type: 'success' });
        router.reload({ only: ['monthlySummaries'] });
        setPreviewFile(null);
      } else {
        throw new Error('O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.');
      }
    } catch (error) {
      handleToast({ message: error.message || 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.', type: 'error' });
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
        handleToast({ message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.', type: 'error' });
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
      <SheetContent className='rounded-xl shadow-xl mr-2 h-[98%] mt-2 p-0 overflow-hidden border-0'>
        <SheetHeader className='bg-primary overflow-hidden'>
          <div className="flex items-start px-4 py-8 flex-col justify-center">
            <h2 className="text-2xl font-medium text-white">Resumo da Comissão</h2>
            <div className="w-full flex items-center gap-2 ">
              <span className={`mt-4 uppercase p-2 text-xs font-bold rounded-md w-full max-w-[200px] ${
                commissionSummary?.status === 'pending-receipt' 
                  ? 'bg-red-200 text-red-700' 
                  : commissionSummary?.status === 'pending-payment'
                  ? 'bg-yellow-200 text-yellow-700'
                  : commissionSummary?.status === 'paid'
                  ? 'bg-green-200 text-green-700'
                  : 'bg-white text-accent'
              }`}>
                {commissionSummary ? translateStatus(commissionSummary.status) : '...'}
              </span>
            </div>
          </div>
        </SheetHeader>

        <Tabs defaultValue="detail" className="w-full border-0 mt-4">
          <TabsList className='flex items-center gap-2 bg-transparent border-b border-b-slate-100 shadow-none'>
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

          <TabsContent value="detail" className='overflow-y-auto max-h-[calc(98vh-200px)]'>
            {isError ? (
              <div className="flex flex-col w-full h-64 items-center justify-center gap-2 p-4">
                <div className="text-red-500 text-center">
                  <p className="font-bold mb-2">Erro ao carregar dados da comissão</p>
                  <p className="text-sm text-slate-600">
                    {error?.response?.data?.error || error?.message || 'Ocorreu um erro ao carregar os dados. Tente novamente.'}
                  </p>
                  {error?.response?.status === 404 && (
                    <p className="text-xs text-slate-500 mt-2">Comissão não encontrada</p>
                  )}
                  {error?.response?.status === 401 && (
                    <p className="text-xs text-slate-500 mt-2">Sessão expirada. Por favor, recarregue a página.</p>
                  )}
                </div>
              </div>
            ) : (
              <div className="flex  border-b-slate-100 flex-col ">
                <div className="px-4 flex items-center gap-2 mt-4">
                  <div className="p-3 bg-sky-100 rounded-lg">
                    <ReceiptEuroIcon className="text-accent" />
                  </div>
                  <div className="flex flex-col">
                    <span className="font-medium text-primary">Comissão {month}/{year}</span>
                    <span className="text-sm font-bold text-primary">
                      Valor Bruto: {formatarCurrency(commissionSummary?.gross_commission || 0)}
                    </span>
                    <span className="text-sm font-bold text-green-600">
                      Valor Líquido: {formatarCurrency(commissionSummary?.net_amount || 0)}
                    </span>
                  </div>
                </div>

                <div className="px-4 flex items-center gap-2 mt-4">
                  <div className="p-3 bg-sky-100 rounded-lg">
                    <Calendar className="text-primary" />
                  </div>
                  <div className="flex flex-col">
                    <span className="font-medium text-primary">Total API</span>
                    <span className="text-sm">{formatarCurrency(commissionSummary?.total_api || 0)}</span>
                  </div>
                </div>

                <div className="px-4 flex items-center gap-2 mt-4">
                  <div className="p-3 bg-green-100 rounded-lg">
                    <Wallet className="text-green-600" />
                  </div>
                  <div className="flex flex-col">
                    <span className="font-medium text-primary">Valor em Carteira</span>
                    <span className="text-sm font-bold text-green-600">
                      {formatarCurrency(commissionSummary?.user?.wallet_value || 0)}
                    </span>
                  </div>
                </div>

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
                            <span className="text-sm">Fundo de retenção acumulado:</span>
                            <span className="font-bold text-slate-700">
                              {formatarCurrency(commissionSummary.retention_fund_total || 0)}
                              {commissionSummary.retention_fund_cap > 0 && (
                                <span className="ml-1 text-xs font-normal text-slate-500">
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
                            <span className="font-bold text-orange-600">
                              {formatarCurrency(commissionSummary.debt_balance)}
                            </span>
                          </div>
                          <div className="flex justify-between">
                            <span className="text-sm">Fundo de retenção acumulado:</span>
                            <span className="font-bold text-slate-700">
                              {formatarCurrency(commissionSummary.retention_fund_total || 0)}
                              {commissionSummary.retention_fund_cap > 0 && (
                                <span className="ml-1 text-xs font-normal text-slate-500">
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

                {commissionSummary?.insurance_totals?.P && (
                  <div className="px-4 mt-4">
                    <Card className="bg-green-50 border-green-200">
                      <CardContent className="p-4">
                        <h3 className="font-bold text-green-700 mb-2">💰 Rappel (Bónus)</h3>
                        <div className="space-y-1">
                          <div className="flex justify-between">
                            <span className="text-sm">Bónus a Receber:</span>
                            <span className="font-bold text-green-600">
                              {formatarCurrency(commissionSummary.insurance_totals.P.bonus_receivable || 0)}
                            </span>
                          </div>
                          {commissionSummary.insurance_totals.P.bonus_refund > 0 && (
                            <div className="flex justify-between">
                              <span className="text-sm">Bónus a Devolver:</span>
                              <span className="font-bold text-red-600">
                                {formatarCurrency(commissionSummary.insurance_totals.P.bonus_refund || 0)}
                              </span>
                            </div>
                          )}
                        </div>
                      </CardContent>
                    </Card>
                  </div>
                )}

                <div className="w-full bg-slate-100 h-[1px] mt-6"></div>
                <div className="mt-2">
                  <span className="uppercase text-xs text-primary px-4 font-bold">Apólices:</span>

                  <ScrollArea className='h-[250px] mt-4'>
                    {
                      isLoading ? (
                        <div className="flex flex-col w-full h-64 items-center justify-center gap-2">
                          <FaSpinner size={32} className="text-accent animate-spin" />
                          <span className="text-sm text-center">Carregando...</span>
                        </div>
                      ) : commissionSummary?.policies && commissionSummary.policies.length > 0 ? (
                        commissionSummary.policies.map((policy) => {
                          const isExcluded = !!policy.excluded_at;
                          const isCancelledLine = policy.status === 'C';
                          return (
                            <Card key={policy.id} className='my-2 border-0 shadow-none rounded-none'>
                              <CardContent className='p-0 border-b border-b-slate-200'>
                                <div className={`flex items-center justify-between p-4 ${isExcluded ? 'opacity-50' : ''}`}>
                                  <div className="flex flex-col">
                                    <span className={`text-sm font-bold uppercase text-primary ${isExcluded ? 'line-through' : ''}`}>
                                      {policy.policy_number}
                                      {isCancelledLine && <span className="ml-2 text-[10px] bg-red-100 text-red-700 px-2 py-0.5 rounded">CANCELADA</span>}
                                      {isExcluded && <span className="ml-2 text-[10px] bg-gray-200 text-gray-700 px-2 py-0.5 rounded">EXCLUÍDA</span>}
                                    </span>
                                    <span className={`font-medium ${isCancelledLine ? 'text-red-600' : 'text-slate-500'} ${isExcluded ? 'line-through' : ''}`}>
                                      {isCancelledLine ? '-' : ''}{formatarCurrency(policy.total_commission)}
                                    </span>
                                    <span className="text-xs text-slate-400">{policy.insurance_type} · {policy.type}</span>
                                  </div>
                                  {canManageExclusions && commissionSummary?.status !== 'paid' && (
                                    isExcluded ? (
                                      <button
                                        title="Restaurar linha"
                                        onClick={async () => {
                                          try {
                                            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
                                            await fetch(`/web-api/commission-policy/${policy.id}/restore`, {
                                              method: 'POST',
                                              headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
                                            });
                                            handleToast({ message: 'Linha restaurada', type: 'success' });
                                            queryClient.invalidateQueries(['commission-summary', commissionId]);
                                          } catch (e) {
                                            handleToast({ message: 'Erro ao restaurar', type: 'error' });
                                          }
                                        }}
                                        className="text-green-600 hover:text-green-800 p-1"
                                      >
                                        <RotateCcw size={16} />
                                      </button>
                                    ) : (
                                      <button
                                        title="Excluir esta linha do recibo"
                                        onClick={async () => {
                                          if (!confirm(`Excluir a linha ${policy.policy_number}? Não vai aparecer no PDF nem contar para os totais.`)) return;
                                          try {
                                            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
                                            await fetch(`/web-api/commission-policy/${policy.id}/exclude`, {
                                              method: 'POST',
                                              headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
                                              body: JSON.stringify({ reason: '' }),
                                            });
                                            handleToast({ message: 'Linha excluída', type: 'success' });
                                            queryClient.invalidateQueries(['commission-summary', commissionId]);
                                          } catch (e) {
                                            handleToast({ message: 'Erro ao excluir', type: 'error' });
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
                          <p className="text-sm text-slate-500">Nenhuma apólice encontrada</p>
                        </div>
                      )
                    }
                  </ScrollArea>
                </div>

                {/* Manual Adjustments Section */}
                <div className="w-full bg-slate-100 h-[1px] mt-6"></div>
                <div className="mt-4 px-4">
                  <div className="flex items-center justify-between mb-3">
                    <span className="uppercase text-xs text-primary font-bold">Ajustes Manuais:</span>
                    {commissionSummary?.status !== 'paid' && (
                      <Button
                        variant="outline"
                        size="sm"
                        onClick={() => setShowAdjustmentForm(!showAdjustmentForm)}
                        className="text-xs"
                      >
                        <Plus size={14} className="mr-1" />
                        Adicionar Ajuste
                      </Button>
                    )}
                  </div>

                  {showAdjustmentForm && (
                    <div className="bg-blue-50 border border-blue-200 rounded-lg p-4 mb-3 space-y-3">
                      <div>
                        <label className="text-xs font-medium text-slate-600 mb-1 block">Descrição</label>
                        <input
                          type="text"
                          placeholder="ex: Retificação Royal"
                          value={adjustmentDesc}
                          onChange={(e) => setAdjustmentDesc(e.target.value)}
                          className="w-full border border-slate-300 rounded-md px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-300 focus:border-blue-400"
                        />
                      </div>
                      <div className="grid grid-cols-2 gap-3">
                        <div>
                          <label className="text-xs font-medium text-slate-600 mb-1 block">Valor (€)</label>
                          <input
                            type="number"
                            step="0.01"
                            placeholder="0.00"
                            value={adjustmentAmount}
                            onChange={(e) => setAdjustmentAmount(e.target.value)}
                            className="w-full border border-slate-300 rounded-md px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-300 focus:border-blue-400"
                          />
                        </div>
                        <div>
                          <label className="text-xs font-medium text-slate-600 mb-1 block">Categoria</label>
                          <select
                            value={adjustmentCategory}
                            onChange={(e) => setAdjustmentCategory(e.target.value)}
                            className="w-full border border-slate-300 rounded-md px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-300 focus:border-blue-400 bg-white"
                          >
                            <option value="correction">Correção</option>
                            <option value="bonus">Bónus</option>
                            <option value="penalty">Penalização</option>
                            <option value="other">Outro</option>
                          </select>
                        </div>
                      </div>
                      <div className="flex gap-2 pt-1">
                        <Button
                          variant="outline"
                          size="sm"
                          onClick={() => { setShowAdjustmentForm(false); setAdjustmentDesc(''); setAdjustmentAmount(''); }}
                          className="flex-1 text-sm"
                        >
                          Cancelar
                        </Button>
                        <Button
                          size="sm"
                          className="flex-1 text-sm"
                          onClick={async () => {
                            if (!adjustmentDesc || !adjustmentAmount) return;
                            try {
                              const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
                              await fetch(`/web-api/commission/${commissionId}/adjustments`, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
                                body: JSON.stringify({ description: adjustmentDesc, amount: parseFloat(adjustmentAmount), category: adjustmentCategory }),
                              });
                              setAdjustmentDesc(''); setAdjustmentAmount(''); setShowAdjustmentForm(false);
                              handleToast({ message: 'Ajuste adicionado!', type: 'success' });
                              window.location.reload();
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
                            <p className="text-xs text-gray-500">{adj.category === 'correction' ? 'Correção' : adj.category === 'bonus' ? 'Bónus' : adj.category === 'penalty' ? 'Penalização' : 'Outro'} · {adj.created_by} · {adj.created_at}</p>
                          </div>
                          <div className="flex items-center gap-2">
                            <span className={`font-bold text-sm ${adj.amount >= 0 ? 'text-green-700' : 'text-red-600'}`}>
                              {adj.amount >= 0 ? '+' : ''}{formatarCurrency(adj.amount)}
                            </span>
                            {commissionSummary?.status !== 'paid' && (
                              <button
                                onClick={async () => {
                                  if (!confirm('Eliminar este ajuste?')) return;
                                  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
                                  await fetch(`/web-api/commission/${commissionId}/adjustments/${adj.id}`, {
                                    method: 'DELETE',
                                    headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
                                  });
                                  window.location.reload();
                                }}
                                className="text-red-400 hover:text-red-600"
                              >
                                <Trash2 size={14} />
                              </button>
                            )}
                          </div>
                        </div>
                      ))}
                      <div className="flex justify-between px-3 py-1 font-bold text-sm border-t border-gray-300 mt-2 pt-2">
                        <span>Total Ajustes</span>
                        <span className={commissionSummary.adjustments_total >= 0 ? 'text-green-700' : 'text-red-600'}>
                          {commissionSummary.adjustments_total >= 0 ? '+' : ''}{formatarCurrency(commissionSummary.adjustments_total)}
                        </span>
                      </div>
                    </div>
                  ) : (
                    <p className="text-xs text-gray-400 text-center py-2">Sem ajustes manuais</p>
                  )}
                </div>
              </div>
            )}
          </TabsContent>

          <TabsContent value="generate-receipt">
            {isLoading ? (
              <div className="flex flex-col w-full h-64 items-center justify-center gap-2">
                <FaSpinner size={32} className="text-accent animate-spin" />
                <span className="text-sm text-center">Carregando dados para o resumo...</span>
              </div>
            ) : isError ? (
              <div className="flex flex-col w-full h-64 items-center justify-center gap-2 p-4">
                <div className="text-red-500 text-center">
                  <p className="font-bold mb-2">Erro ao carregar dados</p>
                  <p className="text-sm text-slate-600">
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
                <p className="text-sm text-slate-600">
                  Faça upload do recibo desta comissão. O recibo é necessário para processar o pagamento.
                </p>
              </div>

              {commissionSummary?.has_receipt ? (
                <div className="space-y-4">
                  {/* Receipt Status */}
                  <div className="flex items-center gap-2 p-3 bg-green-50 border border-green-200 rounded-lg">
                    <MdCheckCircle className="text-green-600 flex-shrink-0" size={20} />
                    <div className="flex-1 min-w-0">
                      <p className="text-sm font-medium text-green-700">Recibo carregado</p>
                      <p className="text-xs text-green-600 truncate">{commissionSummary.receipt_file_name}</p>
                    </div>
                  </div>

                  {/* Action Buttons */}
                  <div className="flex flex-col gap-2">
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => window.open(apiUrl(`/api/commissions/${commissionId}/receipt/view`), '_blank')}
                      className="flex items-center justify-center gap-2 w-full"
                    >
                      <FileCheck size={16} />
                      Recibo
                    </Button>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => window.open(apiUrl(`/api/commissions/${commissionId}/receipt/download`), '_blank')}
                      className="flex items-center justify-center gap-2 w-full"
                    >
                      <Download size={16} />
                      Descarregar Recibo
                    </Button>
                    {commissionSummary?.status !== 'paid' && (
                      <>
                        <Button
                          variant="outline"
                          size="sm"
                          onClick={async () => {
                            if (!confirm('Tem a certeza que deseja eliminar este recibo?')) {
                              return;
                            }
                            try {
                              const response = await fetch(apiUrl(`/api/commissions/${commissionId}/receipt`), {
                                method: 'DELETE',
                                headers: {
                                  'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'),
                                  'X-Requested-With': 'XMLHttpRequest',
                                },
                              });
                              const result = await response.json();
                              if (result.success) {
                                handleToast({ message: 'Recibo eliminado com sucesso!', type: 'success' });
                                router.reload({ only: ['monthlySummaries'] });
                              } else {
                                throw new Error(result.message);
                              }
                            } catch (error) {
                              handleToast({ message: error.message || 'Erro ao eliminar recibo', type: 'error' });
                            }
                          }}
                          className="flex items-center justify-center gap-2 w-full text-red-600 hover:text-red-700 hover:bg-red-50"
                        >
                          <MdDelete size={16} />
                          Eliminar Recibo
                        </Button>
                        <Button
                          variant="outline"
                          size="sm"
                          onClick={() => {
                            const input = document.createElement('input');
                            input.type = 'file';
                            input.accept = '.pdf,.jpg,.jpeg,.png';
                            input.onchange = async (e) => {
                              const file = e.target.files[0];
                              if (file) {
                                const validTypes = ['application/pdf', 'image/jpeg', 'image/jpg', 'image/png'];
                                if (!validTypes.includes(file.type)) {
                                  handleToast({ message: 'Tipo de ficheiro inválido. Use PDF, JPG ou PNG.', type: 'error' });
                                  return;
                                }
                                // Validate file size (16MB max) for non-image files only.
                                // Images are compressed before upload so any size is acceptable here.
                                if (!file.type.startsWith('image/') && file.size > 16 * 1024 * 1024) {
                                  handleToast({ message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.', type: 'error' });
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
                            };
                            input.click();
                          }}
                          className="flex items-center justify-center gap-2 w-full"
                        >
                          <MdOutlineFileUpload size={16} />
                          Substituir Recibo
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
                      ${isDragActive ? 'border-accent bg-accent/10' : 'border-gray-300 hover:border-accent hover:bg-gray-50'}
                      ${isUploading ? 'opacity-50 cursor-not-allowed' : ''}
                    `}
                  >
                    <input {...getInputProps()} disabled={isUploading} />
                    <div className="flex flex-col items-center justify-center gap-3">
                      <MdOutlineFileUpload
                        size={40}
                        className={isDragActive ? 'text-accent' : 'text-gray-400'}
                      />
                      <div className="text-center">
                        <p className="text-sm font-medium text-gray-700 mb-1">
                          {isDragActive ? 'Solte o ficheiro aqui' : 'Clique ou arraste o recibo aqui'}
                        </p>
                        <p className="text-xs text-gray-500">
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
                        <Button
                          variant="outline"
                          size="sm"
                          onClick={handleConfirmUpload}
                          disabled={isUploading}
                          className="bg-blue-600 text-white hover:bg-blue-700"
                        >
                          {isUploading ? 'A carregar...' : 'Confirmar'}
                        </Button>
                        <Button
                          variant="outline"
                          size="sm"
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

