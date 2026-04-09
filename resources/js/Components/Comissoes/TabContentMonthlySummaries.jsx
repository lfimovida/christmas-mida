import { Card, CardContent } from "@/Components/ui/card";
import { TabsContent } from "@/Components/ui/tabs";
import { Button } from "@/Components/ui/button";
import { ViewMoreCommission } from "./viewMoreCommission";
import { formatarCurrency } from "@/lib/format-currency";
import { FileCheck, Calendar, TrendingUp, Award, CheckCircle2, AlertCircle } from "lucide-react";

const getMonthName = (month) => {
  const months = [
    'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho',
    'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'
  ];
  return months[month - 1] || month;
};

const translateStatus = (status) => {
  switch (status) {
    case 'pending-receipt': return 'Pendente de Recibo';
    case 'pending-payment': return 'Pendente de Pagamento';
    case 'paid': return 'Pago';
    default: return status;
  }
};

const getStatusColor = (status) => {
  switch (status) {
    case 'pending-receipt':
      return 'bg-red-50 border-red-200'; // Red for pending receipt
    case 'pending-payment':
      return 'bg-yellow-50 border-yellow-200'; // Yellow for pending payment
    case 'paid':
      return 'bg-green-50 border-green-200'; // Green for paid
    default:
      return 'bg-gray-50 border-gray-200';
  }
};

const getStatusBadgeColor = (status) => {
  switch (status) {
    case 'pending-receipt':
      return 'bg-red-200 text-red-700';
    case 'pending-payment':
      return 'bg-yellow-200 text-yellow-700';
    case 'paid':
      return 'bg-green-200 text-green-700';
    default:
      return 'bg-gray-200 text-gray-700';
  }
};

export function TabContentMonthlySummaries({ tabValue, monthlySummaries = [] }) {

  if (monthlySummaries.length === 0) {
    return (
      <TabsContent value={tabValue} className='bg-white h-full'>
        <Card className="border-0 border-none shadow-none rounded-3xl">
          <CardContent className='py-5 px-10'>
            <div className="flex flex-col items-center justify-center w-full gap-2 mt-4 h-64">
              <Calendar size={64} className="text-slate-400" />
              <span className="py-2 text-base text-slate-400">
                Nenhuma comissão mensal encontrada
              </span>
            </div>
          </CardContent>
        </Card>
      </TabsContent>
    );
  }

  return (
    <TabsContent value={tabValue} className='bg-white h-full'>
      <Card className="border-0 border-none shadow-none rounded-3xl">
        <CardContent className='py-5 px-4 md:px-10'>
          <div className="space-y-4 w-full">
            {monthlySummaries.map((summary) => (
              <Card 
                key={summary.id} 
                className={`w-full border-2 shadow-xl rounded-3xl ${getStatusColor(summary.status)}`}
              >
                <CardContent className='p-4 md:p-8 border-0 text-primary'>
                  {/* Mobile Layout */}
                  <div className="flex flex-col gap-4 lg:hidden">
                    <div className="flex items-center justify-between">
                      <div className="flex items-center gap-3">
                        <Calendar className="text-accent w-10 h-10" />
                        <div className="flex flex-col">
                          <span className="font-bold text-base">
                            {getMonthName(summary.month)} / {summary.year}
                          </span>
                          <span className="font-medium text-xs text-slate-600">
                            Resumo Mensal
                          </span>
                        </div>
                      </div>
                      <div className="flex items-center gap-2">
                        <span className={`text-xs font-medium px-2 py-1 rounded ${getStatusBadgeColor(summary.status)}`}>
                          {summary.status === 'paid' && (
                            <CheckCircle2 size={12} className="inline mr-1" />
                          )}
                          {summary.status === 'pending-receipt' && (
                            <AlertCircle size={12} className="inline mr-1" />
                          )}
                          {summary.status === 'pending-payment' && (
                            <AlertCircle size={12} className="inline mr-1" />
                          )}
                          {translateStatus(summary.status)}
                        </span>
                      </div>
                    </div>

                    <div className="grid grid-cols-2 gap-3">
                      <div className="flex flex-col bg-white rounded-lg p-3">
                        <span className="font-bold text-xs text-slate-600">Total API</span>
                        <span className="font-bold text-sm">{formatarCurrency(summary.total_api)}</span>
                      </div>

                      <div className="flex flex-col bg-white rounded-lg p-3">
                        <span className="font-bold text-xs text-slate-600">Comissão Bruta</span>
                        <span className="font-bold text-sm">{formatarCurrency(summary.gross_commission)}</span>
                      </div>

                      {summary.bonus_receivable > 0 && (
                        <div className="flex flex-col bg-green-100 rounded-lg p-3">
                          <div className="flex items-center gap-1">
                            <Award className="text-green-600 w-4 h-4" />
                            <span className="font-bold text-xs text-green-700">Rappel</span>
                          </div>
                          <span className="font-bold text-sm text-green-600">
                            {formatarCurrency(summary.bonus_receivable)}
                          </span>
                        </div>
                      )}

                      <div className="flex flex-col bg-white rounded-lg p-3">
                        <span className="font-bold text-xs text-slate-600">Valor Líquido</span>
                        <span className="font-bold text-base text-green-600">
                          {formatarCurrency(Math.max(0, summary.gross_commission - summary.retention_fund))}
                        </span>
                      </div>
                    </div>

                    <ViewMoreCommission
                      commissionId={summary.id}
                      month={summary.month}
                      year={summary.year}
                    >
                      <Button
                        variant="outline"
                        className="w-full border-none bg-accent text-white font-bold rounded-full p-3 hover:bg-accent-hover hover:text-white transition"
                      >
                        <FileCheck size={16} className="mr-2" /> Ver Detalhes
                      </Button>
                    </ViewMoreCommission>
                  </div>

                  {/* Desktop Layout */}
                  <div className="hidden lg:flex items-center justify-between">
                    <div className="flex items-center gap-4">
                      <Calendar className="text-accent w-14 h-14" />
                      <div className="flex flex-col">
                        <span className="font-bold text-lg">
                          {getMonthName(summary.month)} / {summary.year}
                        </span>
                        <span className="font-medium text-sm">
                          Resumo Mensal
                        </span>
                      </div>
                    </div>

                    <div className="flex flex-col items-center">
                      <TrendingUp className="text-primary w-6 h-6 mb-1" />
                      <span className="font-bold text-xs">Total API</span>
                      <span className="font-medium">{formatarCurrency(summary.total_api)}</span>
                    </div>

                    <div className="flex flex-col items-center">
                      <span className="font-bold text-xs">Comissão Bruta</span>
                      <span className="font-medium">{formatarCurrency(summary.gross_commission)}</span>
                    </div>

                    {summary.bonus_receivable > 0 && (
                      <div className="flex flex-col items-center bg-green-100 rounded-lg px-3 py-2">
                        <Award className="text-green-600 w-6 h-6 mb-1" />
                        <span className="font-bold text-xs text-green-700">Rappel</span>
                        <span className="font-bold text-green-600">
                          {formatarCurrency(summary.bonus_receivable)}
                        </span>
                      </div>
                    )}

                    <div className="flex flex-col">
                      <span className="font-bold text-xs">Valor Líquido</span>
                      <span className="font-bold text-lg text-green-600">
                        {formatarCurrency(Math.max(0, summary.gross_commission - summary.retention_fund))}
                      </span>
                    </div>

                    <div className="flex flex-col">
                      <span className="font-bold text-xs">Estado</span>
                      <span className={`font-medium text-sm px-2 py-1 rounded ${getStatusBadgeColor(summary.status)}`}>
                        {summary.status === 'paid' && (
                          <CheckCircle2 size={12} className="inline mr-1" />
                        )}
                        {summary.status === 'pending-receipt' && (
                          <AlertCircle size={12} className="inline mr-1" />
                        )}
                        {summary.status === 'pending-payment' && (
                          <AlertCircle size={12} className="inline mr-1" />
                        )}
                        {translateStatus(summary.status)}
                      </span>
                    </div>

                    <ViewMoreCommission
                      commissionId={summary.id}
                      month={summary.month}
                      year={summary.year}
                    >
                      <Button
                        variant="outline"
                        className="border-none bg-accent text-white font-bold rounded-full p-2 px-4 h-auto hover:bg-accent-hover hover:text-white transition"
                      >
                        <FileCheck size={14} className="mr-1" /> Ver Detalhes
                      </Button>
                    </ViewMoreCommission>
                  </div>
                </CardContent>
              </Card>
            ))}
          </div>
        </CardContent>
      </Card>
    </TabsContent>
  );
}

