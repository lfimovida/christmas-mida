import { useState } from 'react';
import { router } from '@inertiajs/react';
import ComissoesLayout from '@/Layouts/ComissoesLayout';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { formatarCurrency } from '@/lib/format-currency';
import { ArrowLeft, TrendingDown, AlertCircle } from 'lucide-react';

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

const isDebitType = (type) => type === 'debt_created' || type === 'imported';

export default function CancellationDebt({ auth, agent, debt_balance, retention_fund, ledger }) {
    const [amount, setAmount] = useState('');
    const [description, setDescription] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [successMsg, setSuccessMsg] = useState('');
    const [errorMsg, setErrorMsg] = useState('');

    const submit = async (e) => {
        e.preventDefault();
        setSubmitting(true);
        setSuccessMsg('');
        setErrorMsg('');

        try {
            const res = await fetch(route('cancellation-debt.recover', agent.id), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ amount: parseFloat(amount), description }),
            });

            const data = await res.json();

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
        <ComissoesLayout auth={auth}>
            <div className="space-y-6">
                {/* Header */}
                <div className="flex items-center gap-4">
                    <Button variant="outline" size="sm" onClick={() => window.history.back()}>
                        <ArrowLeft size={16} className="mr-1" />
                        Voltar
                    </Button>
                    <div>
                        <h1 className="text-2xl font-bold text-primary">{agent.name}</h1>
                        <p className="text-sm text-gray-500">Gestão de Cancelados</p>
                    </div>
                </div>

                {/* Summary Cards */}
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <Card className="border-2 shadow-xl rounded-3xl bg-gradient-to-br from-amber-50 to-orange-50 border-amber-200">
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
                                Valor acumulado de cancelamentos. Descontado ao recibo apenas quando existem novos cancelamentos.
                            </p>
                        </CardContent>
                    </Card>
                    <Card className="border-0 shadow-xl rounded-3xl bg-gradient-to-br from-green-50 to-green-100">
                        <CardContent className="p-6">
                            <p className="text-sm text-green-600 font-medium mb-1">Fundo de Retenção Acumulado</p>
                            <p className="text-3xl font-bold text-green-800 mt-1">
                                {formatarCurrency(retention_fund)}
                            </p>
                        </CardContent>
                    </Card>
                </div>

                {/* Recovery Form */}
                <Card className="border-0 shadow-xl rounded-3xl">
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
                                    className="w-full border rounded-lg px-3 py-2"
                                    placeholder="0.00"
                                />
                            </div>
                            <div>
                                <label className="block text-sm font-medium mb-1">Descrição (opcional)</label>
                                <textarea
                                    value={description}
                                    onChange={e => setDescription(e.target.value)}
                                    className="w-full border rounded-lg px-3 py-2"
                                    rows={2}
                                    placeholder="Abate manual do fundo de retenção"
                                />
                            </div>
                            <div className="flex items-center gap-3">
                                <Button type="submit" disabled={submitting || debt_balance <= 0 || !amount}>
                                    <TrendingDown size={16} className="mr-1" />
                                    {submitting ? 'A registar...' : 'Registar Abate'}
                                </Button>
                                {debt_balance <= 0 && (
                                    <p className="text-sm text-gray-500">Sem saldo de dívida para abater.</p>
                                )}
                            </div>
                        </form>
                    </CardContent>
                </Card>

                {/* Ledger */}
                <Card className="border-0 shadow-xl rounded-3xl">
                    <CardHeader>
                        <CardTitle>Histórico de Movimentos</CardTitle>
                    </CardHeader>
                    <CardContent>
                        {ledger.length === 0 ? (
                            <p className="text-gray-500 text-sm">Sem movimentos registados.</p>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="border-b">
                                            <th className="text-left py-2 px-3 font-medium text-gray-600">Data</th>
                                            <th className="text-left py-2 px-3 font-medium text-gray-600">Tipo</th>
                                            <th className="text-right py-2 px-3 font-medium text-gray-600">Valor</th>
                                            <th className="text-right py-2 px-3 font-medium text-gray-600">Saldo</th>
                                            <th className="text-left py-2 px-3 font-medium text-gray-600">Descrição</th>
                                            <th className="text-left py-2 px-3 font-medium text-gray-600">Realizado por</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {ledger.map((entry) => (
                                            <tr key={entry.id} className="border-b last:border-0 hover:bg-gray-50">
                                                <td className="py-2 px-3 text-gray-600 whitespace-nowrap">
                                                    {new Date(entry.created_at).toLocaleDateString('pt-PT')}
                                                </td>
                                                <td className="py-2 px-3">
                                                    <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${
                                                        isDebitType(entry.entry_type)
                                                            ? 'bg-red-100 text-red-700'
                                                            : 'bg-green-100 text-green-700'
                                                    }`}>
                                                        {translateEntryType(entry.entry_type)}
                                                    </span>
                                                </td>
                                                <td className={`py-2 px-3 text-right font-bold whitespace-nowrap ${entry.amount >= 0 ? 'text-red-600' : 'text-green-600'}`}>
                                                    {entry.amount >= 0 ? '+' : ''}{formatarCurrency(entry.amount)}
                                                </td>
                                                <td className="py-2 px-3 text-right font-bold whitespace-nowrap">
                                                    {formatarCurrency(entry.balance_after)}
                                                </td>
                                                <td className="py-2 px-3 text-gray-600">{entry.description || '—'}</td>
                                                <td className="py-2 px-3 text-gray-600 whitespace-nowrap">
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
