import { useState, useEffect } from 'react';
import PaymentsLayout from '@/Layouts/PaymentsLayout';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { formatarCurrency } from '@/lib/format-currency';
import { Download, CheckCircle2, Clock } from 'lucide-react';
import { apiUrl } from '@/Utils/apiUrl';

const MONTHS = [
    '', 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho',
    'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro',
];

// LF-286 — o utilizador interno vê os seus pagamentos de salário e descarrega os
// seus recibos. O servidor só devolve os do próprio (user_id = autenticado).
export default function MyReceipts({ auth }) {
    const [payments, setPayments] = useState([]);
    const [loading, setLoading] = useState(true);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        let active = true;
        (async () => {
            try {
                const response = await window.axios.get(apiUrl('/api/my-salaries'));
                if (active) setPayments(response.data?.data ?? []);
            } catch (e) {
                if (active) setFailed(true);
            } finally {
                if (active) setLoading(false);
            }
        })();
        return () => { active = false; };
    }, []);

    const download = (id) => {
        window.open(apiUrl(`/api/my-salaries/${id}/receipt/download`), '_blank');
    };

    return (
        <PaymentsLayout auth={auth} news={true}>
            <div className="p-4 md:p-6">
                <h1 className="text-xl font-semibold mb-4">Os meus recibos</h1>

                {loading && <p className="text-sm text-muted-foreground">A carregar…</p>}

                {!loading && failed && (
                    <p className="text-sm text-red-600">Não foi possível carregar os pagamentos. Tente novamente.</p>
                )}

                {!loading && !failed && payments.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        Ainda não existem pagamentos registados.
                    </p>
                )}

                <div className="space-y-3">
                    {payments.map((p) => (
                        <Card key={p.id}>
                            <CardContent className="flex flex-wrap items-center justify-between gap-3 py-4">
                                <div>
                                    <p className="font-medium">
                                        {MONTHS[p.month] || p.month} {p.year}
                                    </p>
                                    <p className="text-sm text-muted-foreground">
                                        {formatarCurrency(p.amount)}
                                    </p>
                                </div>

                                <div className="flex items-center gap-3">
                                    {p.is_paid ? (
                                        <span className="inline-flex items-center gap-1 text-sm text-green-600">
                                            <CheckCircle2 className="h-4 w-4" /> Pago
                                        </span>
                                    ) : (
                                        <span className="inline-flex items-center gap-1 text-sm text-amber-600">
                                            <Clock className="h-4 w-4" /> Pendente
                                        </span>
                                    )}

                                    {p.has_receipt && (
                                        <Button variant="outline" size="sm" onClick={() => download(p.id)}>
                                            <Download className="h-4 w-4 mr-1" /> Descarregar recibo
                                        </Button>
                                    )}
                                </div>
                            </CardContent>
                        </Card>
                    ))}
                </div>
            </div>
        </PaymentsLayout>
    );
}
