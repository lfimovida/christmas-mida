import { useState } from 'react';
import { router } from '@inertiajs/react';
import ComissoesLayout from '@/Layouts/ComissoesLayout';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { formatarCurrency } from '@/lib/format-currency';
import { ArrowLeft, TrendingDown, AlertCircle, Pencil, Wallet } from 'lucide-react';
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import MbReceiptsTable from "@/Components/MbReceiptsTable";

const MONTH_NAMES = [
    'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho',
    'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro',
];

// The four commission statuses, coloured by whether the company still owes.
const STATUS_STYLES = {
    'paid': 'bg-green-100 text-green-700',
    'pending-receipt': 'bg-amber-100 text-amber-700',
    'pending-payment': 'bg-orange-100 text-orange-700',
    'cancelled': 'bg-neutral-50 text-neutral-700',
};

const translateEntryType = (type) => {
    switch (type) {
        case 'debt_created': return 'Dívida criada';
        case 'commission_deduction': return 'Desconto no recibo';
        case 'manual_recovery': return 'Abate manual';
        case 'manual_adjustment': return 'Ajuste manual';
        case 'imported': return 'Importado';
        default: return type;
    }
};

// LF-100722 — um imported negativo é crédito do consultor (LF-1651), não dívida.
const isDebitEntry = (entry) => entry.entry_type === 'debt_created'
    || (entry.entry_type === 'imported' && Number(entry.amount) > 0);
const entryLabel = (entry) => (entry.entry_type === 'imported' && Number(entry.amount) < 0)
    ? 'Crédito importado'
    : translateEntryType(entry.entry_type);

export default function CancellationDebt({
    auth,
    agent,
    debt_balance,
    retention_fund,
    opening_debt = 0,
    opening_credit = 0,
    opening_retention_fund = 0,
    total_receivable = 0,
    commission_history = [],
    ledger,
    mb_receipts = [],
}) {
    const [amount, setAmount] = useState('');
    const [description, setDescription] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [successMsg, setSuccessMsg] = useState('');
    const [errorMsg, setErrorMsg] = useState('');

    // Editable opening balances
    const [editOpening, setEditOpening] = useState(false);
    const [editDebt, setEditDebt] = useState(String(opening_debt ?? 0));
    const [editRetention, setEditRetention] = useState(String(opening_retention_fund ?? 0));
    const [editSubmitting, setEditSubmitting] = useState(false);
    const [editError, setEditError] = useState('');
    // LF-1819 — a confirmação aparece no próprio cartão dos saldos iniciais
    // (antes ia para o cartão «Registar Abate», mais abaixo, e não se via).
    const [openingMsg, setOpeningMsg] = useState('');

    const submitOpeningBalances = async (e) => {
        e.preventDefault();
        setEditSubmitting(true);
        setEditError('');
        setSuccessMsg('');
        setOpeningMsg('');

        try {
            // LF-100722 — só o que mudou: guardar o fundo de retenção não pode
            // reescrever a dívida (nem, antes, o crédito do consultor).
            const payload = {};
            const debt = parseFloat(editDebt) || 0;
            const retention = parseFloat(editRetention) || 0;
            if (debt !== Number(opening_debt ?? 0)) payload.opening_debt = debt;
            if (retention !== Number(opening_retention_fund ?? 0)) payload.opening_retention = retention;
            if (Object.keys(payload).length === 0) {
                setOpeningMsg('Sem alterações: os saldos iniciais ficam como estavam.');
                setEditOpening(false);
                setEditSubmitting(false);
                return;
            }
            const res = await window.axios.post(route('cancellation-debt.opening-balances', agent.id), payload);
            const data = res.data;
            if (data.success) {
                setOpeningMsg('Saldos iniciais guardados.');
                setEditOpening(false);
                router.reload({ only: ['debt_balance', 'retention_fund', 'opening_debt', 'opening_credit', 'opening_retention_fund', 'ledger'] });
            } else {
                setEditError(data.message || 'Erro ao atualizar saldos iniciais.');
            }
        } catch {
            setEditError('Erro ao comunicar com o servidor.');
        }
        setEditSubmitting(false);
    };

    const submit = async (e) => {
        e.preventDefault();
        setSubmitting(true);
        setSuccessMsg('');
        setErrorMsg('');

        try {
            const res = await window.axios.post(route('cancellation-debt.recover', agent.id), {
                amount: parseFloat(amount), description,
            });

            const data = res.data;

            if (data.success) {
                setSuccessMsg('Abate registado com sucesso.');
                setAmount('');
                setDescription('');
                router.reload({ only: ['debt_balance', 'ledger'] });
            } else {
                setErrorMsg(data.message || 'Erro ao registar abate.');
            }
        } catch {
            setErrorMsg('Erro ao comunicar com o servidor.');
        }

        setSubmitting(false);
    };

    return (
        <ComissoesLayout auth={auth} documentTitle={`Gestão de Cancelados — ${agent.name}`}>
            <div className="space-y-6">
                {/* Header */}
                <div className="flex items-center gap-4">
                    <Button variant="secondary" size="sm" onClick={() => window.history.back()}>
                        <ArrowLeft size={16} className="mr-1" />
                        Voltar
                    </Button>
                    <div>
                        <h1 className="text-2xl font-bold text-primary">{agent.name}</h1>
                        <p className="text-sm text-neutral-600">Gestão de Cancelados</p>
                    </div>
                </div>

                {/* Summary Cards */}
                <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <Card className="border-2 shadow-sm rounded-2xl bg-gradient-to-br from-amber-50 to-orange-50 border-amber-200">
                        <CardContent className="p-6">
                            <div className="flex items-center gap-2 mb-1">
                                <TrendingDown size={18} className="text-amber-600" />
                                <p className="text-sm font-medium text-amber-700">
                                    Dívida de Cancelados
                                </p>
                            </div>
                            <p className="text-3xl font-bold mt-1 text-amber-900">
                                {formatarCurrency(debt_balance)}
                            </p>
                            <p className="text-xs text-amber-600 mt-2">
                                Valor acumulado de cancelamentos. É descontado automaticamente sempre que o agente tiver um líquido positivo a receber, amortizando a dívida gradualmente.
                            </p>
                            <p className="text-xs text-amber-600 mt-1">
                                Saldo inicial importado: <span className="font-semibold">{formatarCurrency(opening_debt)}</span>
                            </p>
                            {opening_credit > 0 && (
                                <p className="text-xs text-amber-700 mt-1">
                                    Crédito inicial a favor do consultor: <span className="font-semibold">{formatarCurrency(opening_credit)}</span> (em «Comissões a guardar»; não se edita aqui)
                                </p>
                            )}
                        </CardContent>
                    </Card>
                    <Card className="border-0 shadow-sm rounded-2xl bg-gradient-to-br from-green-50 to-green-100">
                        <CardContent className="p-6">
                            <p className="text-sm text-green-600 font-medium mb-1">Fundo de Retenção de Cancelados</p>
                            <p className="text-3xl font-bold text-green-800 mt-1">
                                {formatarCurrency(retention_fund)}
                            </p>
                            <p className="text-xs text-green-700 mt-2">
                                Saldo inicial importado: <span className="font-semibold">{formatarCurrency(opening_retention_fund)}</span>
                            </p>
                        </CardContent>
                    </Card>
                    <Card className="border-2 shadow-sm rounded-2xl bg-gradient-to-br from-sky-50 to-blue-50 border-sky-200">
                        <CardContent className="p-6">
                            <div className="flex items-center gap-2 mb-1">
                                <Wallet size={18} className="text-sky-600" />
                                <p className="text-sm font-medium text-sky-700">Total a Receber</p>
                            </div>
                            <p className="text-3xl font-bold mt-1 text-sky-900">
                                {formatarCurrency(total_receivable)}
                            </p>
                            <p className="text-xs text-sky-600 mt-2">
                                Comissões já geradas que ainda estão por pagar a este agente — à espera
                                de recibo ou de pagamento. Os meses já pagos não contam.
                            </p>
                        </CardContent>
                    </Card>
                </div>

                {/* Monthly commission history (LF-274) */}
                <Card className="border-0 shadow-sm rounded-2xl">
                    <CardHeader>
                        <CardTitle>Comissões por Mês</CardTitle>
                    </CardHeader>
                    <CardContent>
                        {commission_history.length === 0 ? (
                            <p className="text-neutral-600 text-sm">Sem comissões geradas para este agente.</p>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="border-b">
                                            <th className="text-left py-2 px-3 font-medium text-neutral-700">Mês</th>
                                            <th className="text-right py-2 px-3 font-medium text-neutral-700">A receber</th>
                                            <th className="text-right py-2 px-3 font-medium text-neutral-700">Comissão a devolver</th>
                                            <th className="text-right py-2 px-3 font-medium text-neutral-700">Dívida gerada</th>
                                            <th className="text-right py-2 px-3 font-medium text-neutral-700">Descontado</th>
                                            <th className="text-right py-2 px-3 font-medium text-neutral-700">Acertos</th>
                                            <th className="text-left py-2 px-3 font-medium text-neutral-700">Estado</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {commission_history.map((row) => (
                                            <tr key={row.commission_id} className="border-b last:border-0 hover:bg-neutral-50">
                                                <td className="py-2 px-3 whitespace-nowrap font-medium text-neutral-800">
                                                    {MONTH_NAMES[row.month - 1]} {row.year}
                                                </td>
                                                <td className={`py-2 px-3 text-right font-bold whitespace-nowrap ${row.is_outstanding ? 'text-sky-700' : 'text-neutral-800'}`}>
                                                    {formatarCurrency(row.net_amount)}
                                                </td>
                                                <td className="py-2 px-3 text-right whitespace-nowrap text-red-600">
                                                    {row.commission_refund_total > 0 ? formatarCurrency(row.commission_refund_total) : '—'}
                                                </td>
                                                <td className="py-2 px-3 text-right whitespace-nowrap text-red-600">
                                                    {row.cancellation_debt_created > 0 ? formatarCurrency(row.cancellation_debt_created) : '—'}
                                                </td>
                                                <td className="py-2 px-3 text-right whitespace-nowrap text-green-600">
                                                    {row.cancellation_debt_deducted > 0 ? formatarCurrency(row.cancellation_debt_deducted) : '—'}
                                                </td>
                                                <td className={`py-2 px-3 text-right whitespace-nowrap ${row.adjustments_total < 0 ? 'text-red-600' : 'text-neutral-800'}`}>
                                                    {row.adjustments_total !== 0 ? formatarCurrency(row.adjustments_total) : '—'}
                                                </td>
                                                <td className="py-2 px-3">
                                                    <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_STYLES[row.status_slug] || 'bg-neutral-50 text-neutral-700'}`}>
                                                        {row.status_name}
                                                    </span>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                    <tfoot>
                                        <tr className="border-t-2">
                                            <td className="py-2 px-3 font-semibold text-neutral-800">Total por pagar</td>
                                            <td className="py-2 px-3 text-right font-bold text-sky-700 whitespace-nowrap">
                                                {formatarCurrency(total_receivable)}
                                            </td>
                                            <td colSpan={5} className="py-2 px-3 text-xs text-neutral-600">
                                                Soma dos meses pendentes de recibo ou de pagamento.
                                            </td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        )}
                    </CardContent>
                </Card>

                {/* Editable opening balances (CEO/FD only, endpoint already enforces) */}
                <Card className="border border-neutral-100 shadow-sm rounded-2xl">
                    <CardHeader className="flex flex-row items-center justify-between">
                        <CardTitle className="text-base">Saldos Iniciais</CardTitle>
                        {!editOpening && (
                            <Button variant="secondary" size="sm" onClick={() => { setOpeningMsg(''); setEditOpening(true); }}>
                                <Pencil size={14} className="mr-1" />
                                Editar
                            </Button>
                        )}
                    </CardHeader>
                    <CardContent>
                        {openingMsg && !editOpening && (
                            <div role="status" className="mb-4 p-3 bg-green-50 border border-green-200 rounded-lg text-green-700 text-sm">
                                {openingMsg}
                            </div>
                        )}
                        {!editOpening ? (
                            <div className="text-sm text-neutral-700">
                                Os saldos iniciais foram importados dos ficheiros da Liliana
                                (<code className="text-xs">Comissões em atraso</code> para a dívida e{' '}
                                <code className="text-xs">Saldos dos Cancelados</code> para o fundo de retenção).
                                Carrega em <strong>Editar</strong> para ajustar manualmente qualquer um deles.
                            </div>
                        ) : (
                            <form onSubmit={submitOpeningBalances} className="space-y-4">
                                {editError && (
                                    <div className="p-3 bg-red-50 border border-red-200 rounded-lg text-red-700 text-sm">
                                        {editError}
                                    </div>
                                )}
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div>
                                        <label className="block text-sm font-medium mb-1">
                                            Saldo inicial de dívida (€)
                                        </label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={editDebt}
                                            onChange={(e) => setEditDebt(e.target.value)}
                                            className={cn(fieldClass(), "w-full")}
                                        />
                                        <p className="text-xs text-neutral-600 mt-1">Substitui o saldo inicial importado do ficheiro «Comissões em atraso».</p>
                                    </div>
                                    <div>
                                        <label className="block text-sm font-medium mb-1">
                                            Saldo inicial de fundo de retenção (€)
                                        </label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={editRetention}
                                            onChange={(e) => setEditRetention(e.target.value)}
                                            className={cn(fieldClass(), "w-full")}
                                        />
                                        <p className="text-xs text-neutral-600 mt-1">Substitui o saldo inicial importado do ficheiro «Saldos dos Cancelados».</p>
                                    </div>
                                </div>
                                <div className="flex gap-2">
                                    <Button variant="dark" type="submit" disabled={editSubmitting}>
                                        {editSubmitting ? 'A guardar...' : 'Guardar'}
                                    </Button>
                                    <Button variant="secondary" type="button" onClick={() => {
                                        setEditOpening(false);
                                        setEditDebt(String(opening_debt ?? 0));
                                        setEditRetention(String(opening_retention_fund ?? 0));
                                        setEditError('');
                                    }}>
                                        Cancelar
                                    </Button>
                                </div>
                            </form>
                        )}
                    </CardContent>
                </Card>

                {/* Recovery Form */}
                <Card className="border-0 shadow-sm rounded-2xl">
                    <CardHeader>
                        <CardTitle>Registar Abate</CardTitle>
                    </CardHeader>
                    <CardContent>
                        {successMsg && (
                            <div className="mb-4 p-3 bg-green-50 border border-green-200 rounded-lg text-green-700 text-sm">
                                {successMsg}
                            </div>
                        )}
                        {errorMsg && (
                            <div className="mb-4 p-3 bg-red-50 border border-red-200 rounded-lg text-red-700 text-sm">
                                {errorMsg}
                            </div>
                        )}
                        <form onSubmit={submit} className="space-y-4">
                            <div>
                                <label className="block text-sm font-medium mb-1">
                                    Valor a abater (€) <span className="text-red-500">*</span>
                                </label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    value={amount}
                                    onChange={e => setAmount(e.target.value)}
                                    className={cn(fieldClass(), "w-full")}
                                    placeholder="0.00"
                                />
                            </div>
                            <div>
                                <label className="block text-sm font-medium mb-1">Descrição (opcional)</label>
                                <textarea
                                    value={description}
                                    onChange={e => setDescription(e.target.value)}
                                    className={cn(fieldClass({ multiline: true }), "w-full")}
                                    rows={2}
                                    placeholder="Abate manual do fundo de retenção"
                                />
                            </div>
                            <div className="flex items-center gap-3">
                                <Button variant="dark" type="submit" disabled={submitting || debt_balance <= 0 || !amount}>
                                    <TrendingDown size={16} className="mr-1" />
                                    {submitting ? 'A registar...' : 'Registar Abate'}
                                </Button>
                                {debt_balance <= 0 && (
                                    <p className="text-sm text-neutral-600">Sem saldo de dívida para abater.</p>
                                )}
                            </div>
                        </form>
                    </CardContent>
                </Card>

                {/* LF-1140 — the agent's receipts in cancellation, with the
                    Multibanco reference Real Vida issued for each. */}
                <Card className="border-0 shadow-sm rounded-2xl">
                    <CardHeader>
                        <CardTitle>Recibos em anulação e anulados — referências Multibanco</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <MbReceiptsTable
                            rows={mb_receipts}
                            showPolicy
                            emptyText="Sem recibos em processo de anulação nem anulados na última sincronização da Real Vida."
                        />
                    </CardContent>
                </Card>

                {/* Ledger */}
                <Card className="border-0 shadow-sm rounded-2xl">
                    <CardHeader>
                        <CardTitle>Histórico de Movimentos</CardTitle>
                    </CardHeader>
                    <CardContent>
                        {ledger.length === 0 ? (
                            <p className="text-neutral-600 text-sm">Sem movimentos registados.</p>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="border-b">
                                            <th className="text-left py-2 px-3 font-medium text-neutral-700">Data</th>
                                            <th className="text-left py-2 px-3 font-medium text-neutral-700">Tipo</th>
                                            <th className="text-right py-2 px-3 font-medium text-neutral-700">Valor</th>
                                            <th className="text-right py-2 px-3 font-medium text-neutral-700">Saldo</th>
                                            <th className="text-left py-2 px-3 font-medium text-neutral-700">Descrição</th>
                                            <th className="text-left py-2 px-3 font-medium text-neutral-700">Realizado por</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {ledger.map((entry) => (
                                            <tr key={entry.id} className="border-b last:border-0 hover:bg-neutral-50">
                                                <td className="py-2 px-3 text-neutral-700 whitespace-nowrap">
                                                    {new Date(entry.created_at).toLocaleDateString('pt-PT')}
                                                </td>
                                                <td className="py-2 px-3">
                                                    <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${
                                                        isDebitEntry(entry)
                                                            ? 'bg-red-100 text-red-700'
                                                            : 'bg-green-100 text-green-700'
                                                    }`}>
                                                        {entryLabel(entry)}
                                                    </span>
                                                </td>
                                                <td className={`py-2 px-3 text-right font-bold whitespace-nowrap ${entry.amount >= 0 ? 'text-red-600' : 'text-green-600'}`}>
                                                    {entry.amount >= 0 ? '+' : ''}{formatarCurrency(entry.amount)}
                                                </td>
                                                <td className="py-2 px-3 text-right font-bold whitespace-nowrap">
                                                    {formatarCurrency(entry.balance_after)}
                                                </td>
                                                <td className="py-2 px-3 text-neutral-700">{entry.description || '—'}</td>
                                                <td className="py-2 px-3 text-neutral-700 whitespace-nowrap">
                                                    {entry.performed_by?.name || '—'}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>
        </ComissoesLayout>
    );
}
