import { handleToast } from "@/Components/toast";
import { Button } from "@/Components/ui/button";
import { Card, CardContent } from "@/Components/ui/card";
import { ScrollArea } from "@/Components/ui/scroll-area";
import { Sheet, SheetContent, SheetHeader, SheetTrigger } from "@/Components/ui/sheet";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/Components/ui/tabs";
import { formatarCurrency } from "@/lib/format-currency";
import { formatDatePt } from "@/lib/formatPtDate";
import { useQuery } from "@tanstack/react-query";
import { Calendar, Eye, LucideBookUser, ReceiptEuroIcon, User, Wallet } from "lucide-react";
import { FaSpinner } from "react-icons/fa";
import ComissionPdfGenerator from "./pdfGenerator";

export function ViewMoreCommission({ children, commissionId, month, year }) {

  const { data: commissionSummary, isLoading, error, isError } = useQuery({
    queryKey: ["commission-summary", commissionId],
    queryFn: async () => {
      try {
        // Construct the API URL - handle base path if app is in subdirectory
        let url;
        const currentPath = window.location.pathname;
        const baseTag = document.querySelector('base');
        const baseHref = baseTag ? baseTag.getAttribute('href') : '/';

        console.log('Current pathname:', currentPath);
        console.log('Base href from tag:', baseHref);

        // Determine base path - prioritize base tag, then pathname detection
        let basePath = '';

        // Method 1: Use base tag if it's set and not just '/'
        if (baseHref && baseHref !== '/' && baseHref !== '') {
          basePath = baseHref.replace(/\/$/, ''); // Remove trailing slash
        }
        // Method 2: Check if pathname contains /app/public/
        else if (currentPath.includes('/app/public/')) {
          basePath = '/app/public';
        }
        // Method 3: Check if pathname starts with /app/public
        else if (currentPath.startsWith('/app/public')) {
          basePath = '/app/public';
        }

        // Construct URL with base path
        if (basePath) {
          url = `${basePath}/api/commission-summary/${commissionId}`;
        } else if (typeof route !== 'undefined') {
          // Try Ziggy route helper as fallback
          try {
            url = route('commission-summary', commissionId);
            console.log('Using Ziggy route helper, URL:', url);
          } catch (e) {
            console.log('Route helper failed:', e);
            url = `/api/commission-summary/${commissionId}`;
          }
        } else {
          url = `/api/commission-summary/${commissionId}`;
        }

        console.log('Base path detected:', basePath || 'none (using root)');
        console.log('Final API URL:', url);
        console.log('Full URL will be:', window.location.origin + url);

        // Use window.axios to get default headers from bootstrap.js
        const response = await window.axios.get(url);
        console.log('Commission summary response:', response.data);
        return response.data;
      } catch (error) {
        console.error('Error fetching commission summary:', error);
        console.error('Error response:', error.response);
        console.error('Request URL was:', error.config?.url);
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
              <span className="mt-4 uppercase bg-white p-2 text-xs text-accent font-bold rounded-md w-full max-w-[200px]">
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
              Gerar Recibo
            </TabsTrigger>
          </TabsList>

          <TabsContent value="detail" className=''>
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
                        commissionSummary.policies.map((policy) => (
                          <Card key={policy.id} className='my-2 border-0 shadow-none rounded-none'>
                            <CardContent className='p-0 border-b border-b-slate-200'>
                              <div className="flex flex-col p-4">
                                <span className="text-sm font-bold uppercase text-primary">{policy.policy_number}</span>
                                <span className="text-slate-500 font-medium">{formatarCurrency(policy.total_commission)}</span>
                                <span className="text-xs text-slate-400">{policy.insurance_type}</span>
                              </div>
                            </CardContent>
                          </Card>
                        ))
                      ) : (
                        <div className="flex flex-col w-full h-64 items-center justify-center gap-2">
                          <p className="text-sm text-slate-500">Nenhuma apólice encontrada</p>
                        </div>
                      )
                    }
                  </ScrollArea>
                </div>
              </div>
            )}
          </TabsContent>

          <TabsContent value="generate-receipt">
            {isLoading ? (
              <div className="flex flex-col w-full h-64 items-center justify-center gap-2">
                <FaSpinner size={32} className="text-accent animate-spin" />
                <span className="text-sm text-center">Carregando dados para o recibo...</span>
              </div>
            ) : isError ? (
              <div className="flex flex-col w-full h-64 items-center justify-center gap-2 p-4">
                <div className="text-red-500 text-center">
                  <p className="font-bold mb-2">Erro ao carregar dados</p>
                  <p className="text-sm text-slate-600">
                    {error?.response?.data?.error || error?.message || 'Não foi possível carregar os dados para gerar o recibo.'}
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
                  publication_date: commissionSummary.created_at,
                  insurance_totals: commissionSummary.insurance_totals,
                }}
                commissions={commissionSummary.policies || []}
              />
            ) : (
              commissionSummary && (
                <ComissionPdfGenerator
                  groupData={{
                    id: commissionSummary.id,
                    name: `Comissão ${commissionSummary.month}/${commissionSummary.year}`,
                    month: commissionSummary.month,
                    year: commissionSummary.year,
                    status: commissionSummary.status,
                    total_amount: commissionSummary.gross_commission,
                    total_value: commissionSummary.net_amount,
                    publication_date: commissionSummary.created_at,
                    insurance_totals: commissionSummary.insurance_totals,
                  }}
                  commissions={commissionSummary.policies || []}
                />
              )
            )}
          </TabsContent>
        </Tabs>
      </SheetContent>
    </Sheet>
  );
}

