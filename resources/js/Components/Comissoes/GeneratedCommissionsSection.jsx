import { useEffect, useState, useCallback } from "react";
import { handleToast } from "@/Components/toast";
import { formatarCurrency } from "@/lib/format-currency";
import { Eye, CheckCircle2, Lock } from "lucide-react";
import { ViewMoreCommission } from "./viewMoreCommission";

const MONTH_NAMES = [
  "Janeiro", "Fevereiro", "Março", "Abril", "Maio", "Junho",
  "Julho", "Agosto", "Setembro", "Outubro", "Novembro", "Dezembro",
];

/**
 * CEO/FD-only section to list generated commissions per month with publish toggle
 * and quick access to each commission detail (where they can soft-delete lines).
 */
export default function GeneratedCommissionsSection() {
  const [months, setMonths] = useState([]);
  const [loading, setLoading] = useState(true);
  const [expandedKey, setExpandedKey] = useState(null);

  const fetchMonths = useCallback(async () => {
    setLoading(true);
    try {
      const res = await window.axios.get('/web-api/commission-months');
      setMonths(res.data?.months ?? []);
    } catch (e) {
      handleToast({ type: 'error', message: 'Erro a carregar meses', description: e.message });
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => { fetchMonths(); }, [fetchMonths]);

  const togglePublish = async (year, month) => {
    try {
      const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
      const res = await fetch(`/web-api/commission-publish/${year}/${month}`, {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data?.error || 'Erro');
      handleToast({
        type: 'success',
        message: data.published ? 'Comissões publicadas para a equipa' : 'Comissões ocultadas da equipa',
      });
      fetchMonths();
    } catch (e) {
      handleToast({ type: 'error', message: 'Erro a alterar publicação', description: e.message });
    }
  };

  const toggleExpanded = (year, month) => {
    const key = `${year}-${month}`;
    setExpandedKey(prev => (prev === key ? null : key));
  };

  if (loading) {
    return (
      <div className="rounded-2xl border border-slate-200 bg-white p-6">
        <p className="text-slate-500">A carregar comissões geradas...</p>
      </div>
    );
  }

  if (!months.length) {
    return (
      <div className="rounded-2xl border border-slate-200 bg-white p-6">
        <h2 className="text-lg font-semibold text-primary mb-2">Comissões Geradas</h2>
        <p className="text-sm text-slate-500">Ainda não foram geradas comissões.</p>
      </div>
    );
  }

  return (
    <div className="rounded-2xl border border-slate-200 bg-white p-6">
      <div className="flex items-center justify-between mb-4">
        <h2 className="text-lg font-semibold text-primary">Comissões Geradas</h2>
        <p className="text-xs text-slate-500">Carrega num mês para validar e publicar para a equipa.</p>
      </div>

      <div className="space-y-3">
        {months.map((m) => {
          const key = `${m.year}-${m.month}`;
          const isExpanded = expandedKey === key;
          return (
            <div key={key} className="border border-slate-200 rounded-xl overflow-hidden">
              <div className="flex items-center justify-between bg-slate-50 px-4 py-3">
                <button
                  onClick={() => toggleExpanded(m.year, m.month)}
                  className="flex items-center gap-3 text-left flex-1"
                >
                  <span className="font-bold text-primary">
                    {MONTH_NAMES[m.month - 1]} / {m.year}
                  </span>
                  <span className="text-xs px-2 py-0.5 rounded bg-blue-100 text-blue-700">
                    {m.total} comissões
                  </span>
                  <span className="text-xs text-slate-500">
                    Total líquido: {formatarCurrency(m.net_total)}
                  </span>
                </button>
                <div className="flex items-center gap-2">
                  {m.published ? (
                    <span className="flex items-center gap-1 text-xs px-2 py-1 rounded bg-green-100 text-green-700">
                      <CheckCircle2 size={14} /> Publicada
                    </span>
                  ) : (
                    <span className="flex items-center gap-1 text-xs px-2 py-1 rounded bg-amber-100 text-amber-700">
                      <Lock size={14} /> Por publicar
                    </span>
                  )}
                  <button
                    onClick={() => togglePublish(m.year, m.month)}
                    className={`text-xs px-3 py-1 rounded font-medium ${
                      m.published
                        ? 'bg-amber-600 hover:bg-amber-700 text-white'
                        : 'bg-green-600 hover:bg-green-700 text-white'
                    }`}
                  >
                    {m.published ? 'Despublicar' : 'Publicar'}
                  </button>
                </div>
              </div>

              {isExpanded && (
                <div className="bg-white px-4 py-3">
                  <CommissionsListForMonth
                    year={m.year}
                    month={m.month}
                  />
                </div>
              )}
            </div>
          );
        })}
      </div>
    </div>
  );
}

/**
 * Lists every commission for a given month and lets CEO/FD open the detail dialog.
 */
function CommissionsListForMonth({ year, month }) {
  const [items, setItems] = useState(null);
  const [error, setError] = useState(null);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const res = await window.axios.get(`/web-api/commission-list?year=${year}&month=${month}`);
        if (!cancelled) setItems(res.data?.commissions ?? []);
      } catch (e) {
        if (!cancelled) setError(e.message);
      }
    })();
    return () => { cancelled = true; };
  }, [year, month]);

  if (error) {
    return <p className="text-sm text-red-500">Erro a carregar comissões: {error}</p>;
  }
  if (!items) {
    return <p className="text-sm text-slate-500">A carregar...</p>;
  }
  if (items.length === 0) {
    return <p className="text-sm text-slate-500">Nenhuma comissão neste mês.</p>;
  }

  return (
    <div className="divide-y divide-slate-100">
      {items.map((c) => (
        <div key={c.id} className="flex items-center justify-between py-2">
          <div className="flex flex-col">
            <span className="font-medium text-sm text-slate-800">{c.user_name}</span>
            <span className="text-xs text-slate-500">{c.user_role}</span>
          </div>
          <div className="flex items-center gap-4">
            <div className="text-right">
              <div className="text-xs text-slate-500">Líquido</div>
              <div className="text-sm font-semibold text-primary">{formatarCurrency(c.net_amount)}</div>
            </div>
            <ViewMoreCommission commissionId={c.id} month={month} year={year}>
              <button className="flex items-center gap-1 text-xs px-3 py-1 rounded bg-primary text-white hover:bg-primary/90">
                <Eye size={14} /> Ver
              </button>
            </ViewMoreCommission>
          </div>
        </div>
      ))}
    </div>
  );
}
