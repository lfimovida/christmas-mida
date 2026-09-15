import React, { useMemo, useState } from 'react';
import { usePage, router } from '@inertiajs/react';
import PopupClientDetails from './PopupClientDetails';

// Pop-up de prioridade alta: apólices em risco de cancelamento por atraso de
// pagamento. Cinco níveis de gravidade, cada um com o seu design/mensagem:
//   1 atraso inicial · 2 ≥11 dias · 3 ≥21 dias · 4 2º mês (com ref. MB) · 5 cancelada
// Aparece na homepage (só para perfis com carteira própria — o backend decide).
// Mostra uma apólice de cada vez; ao "Fechar" passa à seguinte e a fechada não
// reaparece no mesmo dia (localStorage).

const eur = (v) => {
    if (v === null || v === undefined || v === '') return '—';
    try {
        return new Intl.NumberFormat('pt-PT', { style: 'currency', currency: 'EUR' }).format(Number(v));
    } catch {
        return `${v} €`;
    }
};

// Configuração visual + textual por nível.
// The client's number, name and phone sit above the text (PopupClientDetails),
// so the text itself says "o cliente" rather than repeating the name.
function levelConfig(p) {
    const days = p.days ?? 0;
    switch (Number(p.level)) {
        case 5:
            return {
                gradient: 'linear-gradient(135deg, #E5382F 0%, #C71D1D 100%)',
                title: 'Cliente Cancelado',
                body: <>A apólice deste cliente foi cancelada por falta de pagamento. Poderá existir oportunidade de recuperação mediante novo contacto.</>,
                mb: false,
            };
        case 4:
            return {
                gradient: 'linear-gradient(135deg, #EE9422 0%, #E2760F 100%)',
                title: <>2º Mês em Atraso de Pagamento</>,
                body: <>Este cliente já tem dois meses de atraso. Sugerimos contacto urgente. A L&amp;F garante a possibilidade de oferecer até 15% de desconto para apoiar a regularização.</>,
                mb: true,
            };
        case 3:
            return {
                gradient: 'linear-gradient(135deg, #EC9E28 0%, #E07E14 60%, #D06A0C 100%)',
                title: 'Atraso de Pagamento',
                body: <>Já se passaram <strong>{days} dias</strong> desde que o cliente recebeu a primeira notificação de atraso de pagamento.</>,
                mb: false,
            };
        case 2:
            return {
                gradient: 'linear-gradient(135deg, #F4B72E 0%, #E89A1E 60%, #DD8412 100%)',
                title: 'Atraso de Pagamento',
                body: <>Já se passaram <strong>{days} dias</strong> desde que o cliente recebeu a primeira notificação de atraso de pagamento.</>,
                mb: false,
            };
        case 1:
        default:
            return {
                gradient: 'linear-gradient(135deg, #F6C63C 0%, #EFA92C 55%, #E08A1E 100%)',
                title: 'Atraso de Pagamento',
                body: <>Este cliente encontra-se com o pagamento em atraso. Recomendamos contacto para regularização e evitar impacto na apólice.</>,
                mb: false,
            };
    }
}

// Caixa de referência Multibanco. A entidade e a referência vêm do snapshot da
// Real Vida (colunas «Entidade MB» / «Referencia MB», que todos os relatórios
// trazem). Sem referência a caixa NÃO é desenhada: uma caixa de pagamento com
// os campos vazios é pior do que não haver caixa nenhuma — o consultor lê-a
// como avaria e o cliente fica à espera de números que ninguém lhe dá
// (LF-100229, que era exatamente o que acontecia com os literais vazios).
function MbBox({ amount, entity, reference }) {
    // Sem os DOIS números não há pagamento possível: a Real Vida manda "0" na
    // entidade dos recibos de débito direto, e uma referência sem entidade não
    // se marca no multibanco.
    if (!reference || !entity) return null;

    const Row = ({ label, value }) => (
        <div className="flex items-center gap-2">
            <span className="w-20 shrink-0 text-[11px] font-semibold text-gray-500 text-left">{label}</span>
            <span className="flex-1 rounded-md bg-gray-100 px-3 py-1.5 text-sm font-semibold text-gray-700 text-left">{value || ' '}</span>
        </div>
    );
    return (
        <div className="mx-auto mt-5 max-w-sm rounded-2xl bg-white p-4 flex items-center gap-4 shadow-inner">
            <div className="shrink-0 w-16 h-16 rounded-xl bg-gray-50 border border-gray-200 flex flex-col items-center justify-center">
                <span className="text-[#003DA5] font-black text-xl leading-none">MB</span>
                <span className="text-[7px] font-bold text-gray-400 mt-0.5 tracking-wider">MULTIBANCO</span>
            </div>
            <div className="flex-1 space-y-1.5">
                <Row label="Entidade" value={entity} />
                <Row label="Referência" value={reference} />
                <Row label="Montante" value={eur(amount)} />
            </div>
        </div>
    );
}

export default function AtRiskPopup() {
    const { atRiskPolicies = [] } = usePage().props;

    const todayKey = useMemo(() => {
        const d = new Date();
        return `atrisk-popup-dismissed-${d.getFullYear()}-${d.getMonth() + 1}-${d.getDate()}`;
    }, []);

    const [dismissed, setDismissed] = useState(() => {
        try { return new Set(JSON.parse(localStorage.getItem(todayKey) || '[]')); } catch { return new Set(); }
    });

    const idOf = (p, i) => String(p.number || i);
    const pending = (atRiskPolicies || []).filter((p, i) => !dismissed.has(idOf(p, i)));
    const current = pending[0];

    if (!current) return null;

    const cfg = levelConfig(current);

    const close = () => {
        const id = idOf(current, atRiskPolicies.indexOf(current));
        const next = new Set(dismissed);
        next.add(id);
        setDismissed(next);
        try { localStorage.setItem(todayKey, JSON.stringify([...next])); } catch { /* noop */ }
    };

    const goToProcess = () => {
        try { router.visit(route('reminders.at-risk')); } catch { /* rota indisponível */ }
    };

    return (
        <div className="fixed inset-0 z-[100] flex items-center justify-center bg-black/70 p-4">
            <div
                className="relative w-full max-w-xl rounded-[36px] px-8 sm:px-12 py-12 text-center text-white shadow-2xl"
                style={{ background: cfg.gradient }}
            >
                <h2 className="text-4xl sm:text-5xl font-black leading-tight">{cfg.title}</h2>

                <PopupClientDetails number={current.number} name={current.name} phone={current.phone} />

                <p className="mt-4 text-sm sm:text-base max-w-md mx-auto opacity-95">
                    {cfg.body}
                </p>

                {cfg.mb && <MbBox amount={current.amount} entity={current.entity} reference={current.reference} />}

                <div className="mt-8 flex flex-wrap justify-center gap-3">
                    <button type="button" onClick={close} className="bg-black text-white px-8 py-3 rounded-full font-bold hover:bg-black/80 transition-colors">
                        Fechar
                    </button>
                    <button type="button" onClick={goToProcess} className="bg-white text-gray-900 px-8 py-3 rounded-full font-bold hover:bg-gray-100 transition-colors">
                        Acede ao processo
                    </button>
                </div>
            </div>
        </div>
    );
}
