import React, { useEffect, useMemo, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import PopupClientDetails, { ProcessLink } from './PopupClientDetails';
import { useFocusTrap } from '@/lib/focusTrap';

// Pop-up de prioridade alta: apólices em risco de cancelamento por atraso de
// pagamento. Cinco níveis de gravidade, cada um com o seu design/mensagem:
//   1 atraso inicial · 2 ≥11 dias · 3 ≥21 dias · 4 2º mês (com ref. MB) · 5 cancelada
// Aparece na homepage (só para perfis com carteira própria — o backend decide).
// UM só pop-up (LF-100311): destaque quando há uma apólice, lista deslizante
// quando há várias — antes eram modais empilhados, um por apólice, e o consultor
// fechava N. Cada linha fecha-se sozinha («Fechar») ou abre a apólice; «Fechar
// tudo» fecha as que faltam. O que se fecha não reaparece no mesmo dia
// (localStorage, por apólice).
//
// Acessibilidade (LF-100330): os dois modais são `role="dialog"` com
// `aria-modal` e o título como nome acessível; ao abrir, o foco vai para o
// título (o leitor de ecrã lê-o e o Tab começa dentro do modal); Esc fecha o
// modal SÓ nesta visita, sem o guardar como «fechado hoje»: um Esc por engano
// (ou por reflexo) não pode esconder avisos de risco até amanhã. Os botões
// «Fechar» e «Fechar tudo» continuam a ser a forma de os dar por vistos.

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
            <div className="shrink-0 w-24 h-16 rounded-xl bg-gray-50 border border-gray-200 flex flex-col items-center justify-center">
                <span className="text-[#003DA5] font-black text-xl leading-none">MB</span>
                <span className="text-xs font-bold text-neutral-600 mt-0.5">MULTIBANCO</span>
            </div>
            <div className="flex-1 space-y-1.5">
                <Row label="Entidade" value={entity} />
                <Row label="Referência" value={reference} />
                <Row label="Montante" value={eur(amount)} />
            </div>
        </div>
    );
}

// Fundo da caixa da lista: branco (neutro), porque cada linha já traz a cor do seu nível.
// Antes a caixa levava a cor da pior apólice e, com um cancelado na lista, as
// linhas de atraso (brancas translúcidas por cima) ficavam todas vermelhas.
const LIST_BACKGROUND = '#FFFFFF';

// Uma linha da lista: o mesmo conteúdo do pop-up de uma apólice, compacto, com
// o fundo do seu nível — só o cancelado é vermelho, os atrasos são laranja.
function PolicyRow({ policy, onClose }) {
    const cfg = levelConfig(policy);
    return (
        <li
            data-testid="at-risk-row"
            data-level={Number(policy.level) || 1}
            className="rounded-2xl px-4 py-4 text-center text-white shadow-md"
            style={{ background: cfg.gradient }}
        >
            <span
                className="inline-block rounded-full bg-black/20 px-3 py-1 text-xs font-black text-white"
            >
                {cfg.title}
            </span>
            <PopupClientDetails number={policy.number} name={policy.name} phone={policy.phone} />
            <p className="mt-2 text-xs sm:text-sm opacity-95">{cfg.body}</p>
            {cfg.mb && <MbBox amount={policy.amount} entity={policy.entity} reference={policy.reference} />}
            <div className="mt-4 flex flex-wrap justify-center gap-2">
                <button type="button" onClick={onClose} className="border-2 border-white text-white px-5 py-2 rounded-full text-sm font-bold hover:bg-white/15 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-white">
                    Fechar
                </button>
                <ProcessLink url={policy.process_url} onOpen={onClose} className="px-5 py-2 text-sm" />
            </div>
        </li>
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

    const all = atRiskPolicies || [];
    const idOf = (p) => String(p.number || all.indexOf(p));
    const pending = all.filter((p) => !dismissed.has(idOf(p)));

    const dismiss = (policies) => {
        const next = new Set(dismissed);
        policies.forEach((p) => next.add(idOf(p)));
        setDismissed(next);
        try { localStorage.setItem(todayKey, JSON.stringify([...next])); } catch { /* noop */ }
    };

    // Esc esconde o modal nesta visita, sem gravar nada (ver o topo): volta na
    // próxima visita à página inicial com as mesmas apólices por ver.
    const [hiddenNow, setHiddenNow] = useState(false);

    const titleRef = useRef(null);
    const dialogRef = useRef(null);
    const open = pending.length > 0 && !hiddenNow;
    // LF-100369 U12 — o Tab já não foge para trás do fundo escuro.
    useFocusTrap(dialogRef, open);
    const mode = pending.length === 1 ? `one:${idOf(pending[0])}` : `list`;

    useEffect(() => {
        if (!open || typeof document === 'undefined') return undefined;
        const onKey = (e) => {
            if (e.key === 'Escape') {
                e.preventDefault?.();
                setHiddenNow(true);
            }
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [open]);

    // Foco no título quando o modal abre e quando muda de forma (lista → uma).
    useEffect(() => {
        if (open) titleRef.current?.focus?.();
    }, [open, mode]);

    if (!open) return null;

    // Uma só: o pop-up de sempre, em destaque.
    if (pending.length === 1) {
        const current = pending[0];
        const cfg = levelConfig(current);
        const close = () => dismiss([current]);

        return (
            <div className="fixed inset-0 z-[100] flex items-center justify-center bg-black/70 p-4">
                <div
                    ref={dialogRef}
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="at-risk-popup-title"
                    className="relative w-full max-w-xl rounded-[36px] px-8 sm:px-12 py-12 text-center text-white shadow-2xl"
                    style={{ background: cfg.gradient }}
                >
                    <h2 id="at-risk-popup-title" ref={titleRef} tabIndex={-1} className="text-4xl sm:text-5xl font-black leading-tight outline-none">{cfg.title}</h2>

                    <PopupClientDetails number={current.number} name={current.name} phone={current.phone} />

                    <p className="mt-4 text-sm sm:text-base max-w-md mx-auto opacity-95">
                        {cfg.body}
                    </p>

                    {cfg.mb && <MbBox amount={current.amount} entity={current.entity} reference={current.reference} />}

                    <div className="mt-8 flex flex-wrap justify-center gap-3">
                        <button type="button" onClick={close} className="border-2 border-white text-white px-8 py-3 rounded-full font-bold hover:bg-white/15 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-white">
                            Fechar
                        </button>
                        {/* Opens this policy, not the whole at-risk list (LF-100240). */}
                        <ProcessLink url={current.process_url} onOpen={close} className="px-8 py-3" />
                    </div>
                </div>
            </div>
        );
    }

    // Várias: uma lista num só pop-up, em fundo branco; a cor está em cada linha
    // (o servidor ordena do pior para o menos grave).
    return (
        <div className="fixed inset-0 z-[100] flex items-center justify-center bg-black/70 p-4">
            <div
                ref={dialogRef}
                role="dialog"
                aria-modal="true"
                aria-labelledby="at-risk-popup-title"
                className="relative flex max-h-[92vh] w-full max-w-xl flex-col rounded-[36px] px-5 sm:px-10 py-8 sm:py-10 text-center text-gray-900 shadow-2xl"
                style={{ background: LIST_BACKGROUND }}
            >
                <p className="text-base sm:text-lg font-semibold text-gray-500">{pending.length} apólices</p>
                <h2 id="at-risk-popup-title" ref={titleRef} tabIndex={-1} className="mt-1 text-3xl sm:text-4xl font-black leading-tight outline-none">Clientes em risco</h2>
                <p className="mt-2 text-sm text-gray-600 max-w-md mx-auto">
                    Apólices da sua carteira com atraso de pagamento, em anulação ou canceladas.
                </p>

                <ul className="mt-5 min-h-0 flex-1 space-y-3 overflow-y-auto pr-1">
                    {pending.map((p) => (
                        <PolicyRow key={idOf(p)} policy={p} onClose={() => dismiss([p])} />
                    ))}
                </ul>

                <div className="mt-5 flex justify-center">
                    <button type="button" onClick={() => dismiss(pending)} className="border-2 border-gray-900 text-gray-900 px-10 py-3 rounded-full font-bold hover:bg-gray-900/5 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-900">
                        Fechar tudo
                    </button>
                </div>
            </div>
        </div>
    );
}
