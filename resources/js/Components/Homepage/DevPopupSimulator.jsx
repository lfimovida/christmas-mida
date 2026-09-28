import React, { useState } from 'react';
import { usePage, router } from '@inertiajs/react';
import axios from 'axios';

// Cartão DEV para testar os dois pop-ups da homepage sem esperar pelo dia certo
// nem ter carteira própria. Não inventa clientes nem escreve na base de dados:
// guarda na sessão "por quem" e "em que data" a homepage constrói os pop-ups, e
// os serviços reais correm com esses valores — o mesmo princípio do simulador
// de lembretes do processo de crédito. O backend dá 404 em produção.
//
// A data só mexe nos ANIVERSÁRIOS. As apólices em risco vêm do snapshot da Real
// Vida (o nível sai do relatório e dos dias de atraso gravados), por isso
// nenhuma data as faz aparecer: muda-se de consultor.
export default function DevPopupSimulator() {
    const { devPopupSim } = usePage().props;

    const [open, setOpen] = useState(false);
    const [date, setDate] = useState(devPopupSim?.date || '');
    const [viewer, setViewer] = useState(devPopupSim?.viewer_user_id || '');
    const [help, setHelp] = useState(null);
    const [loading, setLoading] = useState(false);
    const [note, setNote] = useState(null);

    if (!devPopupSim?.enabled) return null;

    const loadHelp = async (forDate) => {
        setLoading(true);
        try {
            const { data } = await axios.get(route('dev.popups.help'), {
                params: forDate ? { date: forDate } : {},
            });
            setHelp(data);
        } catch (e) {
            setNote('Não foi possível carregar as sugestões.');
        } finally {
            setLoading(false);
        }
    };

    const expand = () => {
        setOpen((v) => !v);
        if (!help) loadHelp(date || null);
    };

    const apply = () => {
        router.post(
            route('dev.popups.apply'),
            { viewer_user_id: viewer === '' ? null : Number(viewer), date: date === '' ? null : date },
            { preserveScroll: true },
        );
    };

    const clear = () => {
        router.delete(route('dev.popups.clear'), { preserveScroll: true });
    };

    // Ambos os pop-ups guardam no localStorage que já foram fechados hoje, por
    // isso sem isto só se consegue vê-los uma vez por dia e por navegador.
    //
    // Tem de ser um recarregamento a sério (`window.location.reload`) e não um
    // `router.reload()`: o Inertia troca as props mas NÃO volta a montar os
    // pop-ups, e o "já fechei este" vive no estado do componente (lido do
    // localStorage uma única vez, quando monta). Com o reload do Inertia as
    // chaves desapareciam e o pop-up continuava escondido — o botão parecia
    // avariado, que é exatamente o que este cartão existe para evitar.
    // Verificado na dev a 14/09/2026.
    const resetDismissed = () => {
        try {
            for (let i = localStorage.length - 1; i >= 0; i--) {
                const k = localStorage.key(i);
                if (k && (k.startsWith('bday-popup-dismissed-') || k.startsWith('atrisk-popup-dismissed-'))) {
                    localStorage.removeItem(k);
                }
            }
        } catch { /* noop */ }
        window.location.reload();
    };

    const pick = (d, ownerId) => {
        if (d) setDate(d);
        if (ownerId) setViewer(String(ownerId));
        if (d) loadHelp(d);
    };

    return (
        <div className="mx-4 sm:mx-6 md:mx-10 lg:mx-20 xl:mx-40 mt-4 rounded-2xl border-2 border-dashed border-amber-400 bg-amber-50">
            <button
                type="button"
                onClick={expand}
                className="w-full flex flex-wrap items-center gap-2 px-4 py-3 text-left"
            >
                <span className="font-extrabold text-amber-800">🛠️ DEV — Simulador de pop-ups</span>
                {devPopupSim.active ? (
                    <span className="text-xs font-bold text-white bg-amber-600 rounded-full px-3 py-1">
                        ativo{devPopupSim.viewer_name ? ` · como ${devPopupSim.viewer_name}` : ''}
                        {devPopupSim.date ? ` · ${devPopupSim.date}` : ''}
                    </span>
                ) : (
                    <span className="text-xs text-amber-700">desligado</span>
                )}
                <span className="ml-auto text-xs text-amber-700">{open ? 'fechar' : 'abrir'}</span>
            </button>

            {open && (
                <div className="px-4 pb-4">
                    <p className="text-xs text-amber-800 mb-3">
                        Mostra os pop-ups com <strong>dados reais</strong>, como se fosse outra pessoa e/ou noutra data.
                        Não altera nada na base de dados. Só existe fora de produção.
                        <br />
                        A data só afeta os <strong>aniversários</strong>: as apólices em risco vêm do snapshot da Real Vida
                        (o nível sai do relatório e dos dias de atraso já gravados), por isso para as ver muda-se de consultor.
                    </p>

                    <div className="flex flex-wrap items-end gap-3">
                        <label className="text-xs font-bold text-amber-800">
                            Data simulada
                            <input
                                type="date"
                                value={date}
                                onChange={(e) => setDate(e.target.value)}
                                className="block mt-1 rounded-lg border-amber-300 text-sm"
                            />
                        </label>
                        <label className="text-xs font-bold text-amber-800">
                            Ver como (id do utilizador)
                            <input
                                type="number"
                                value={viewer}
                                onChange={(e) => setViewer(e.target.value)}
                                placeholder="ex.: 54"
                                className="block mt-1 w-32 rounded-lg border-amber-300 text-sm"
                            />
                        </label>
                        <button type="button" onClick={apply}
                            className="px-4 py-2 rounded-lg bg-amber-500 hover:bg-amber-600 text-white text-sm font-bold">
                            Mostrar pop-ups
                        </button>
                        <button type="button" onClick={clear}
                            className="px-4 py-2 rounded-lg bg-white border border-amber-400 text-amber-800 text-sm font-bold">
                            Desligar simulação
                        </button>
                        <button type="button" onClick={resetDismissed}
                            className="px-4 py-2 rounded-lg bg-white border border-amber-400 text-amber-800 text-sm font-bold">
                            Repor pop-ups fechados hoje
                        </button>
                        <button type="button" onClick={() => loadHelp(date || null)}
                            className="px-3 py-2 rounded-lg text-amber-800 text-xs underline">
                            {loading ? 'a carregar…' : 'atualizar sugestões'}
                        </button>
                    </div>

                    {note && <p className="mt-2 text-xs text-amber-900">{note}</p>}

                    {help && (
                        <div className="mt-4 grid gap-4 md:grid-cols-2">
                            <div className="bg-white/70 rounded-2xl p-3">
                                <p className="text-xs font-extrabold text-amber-900 mb-2">
                                    Aniversários — datas com clientes (clique para escolher)
                                </p>
                                {help.birthday_dates?.length ? (
                                    <ul className="space-y-1 max-h-56 overflow-y-auto text-xs">
                                        {help.birthday_dates.map((d) => (
                                            <li key={d.date} className="flex flex-wrap items-center gap-2">
                                                <button type="button" onClick={() => pick(d.date, d.owners?.[0]?.user_id)}
                                                    className="font-bold text-amber-800 underline">
                                                    {d.date}
                                                </button>
                                                <span className="text-amber-700">
                                                    {d.clients} cliente(s) ·{' '}
                                                    {d.owners.map((o) => `${o.name} (#${o.user_id})`).join(', ')}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                ) : (
                                    <p className="text-xs text-amber-700">Sem aniversários nos próximos 90 dias.</p>
                                )}
                            </div>

                            <div className="bg-white/70 rounded-2xl p-3">
                                <p className="text-xs font-extrabold text-amber-900 mb-2">
                                    Apólices em risco — quem vê cada nível (clique no nome)
                                </p>
                                <ul className="space-y-2 text-xs">
                                    {help.at_risk_levels?.map((lv) => (
                                        <li key={lv.level}>
                                            <span className="font-bold text-amber-800">Nível {lv.level}</span>
                                            <span className="text-amber-700"> — {lv.label}: </span>
                                            {lv.owners?.length ? (
                                                lv.owners.map((o, i) => (
                                                    <React.Fragment key={o.user_id}>
                                                        {i > 0 && ', '}
                                                        <button type="button" onClick={() => pick(null, o.user_id)}
                                                            className="text-amber-800 underline">
                                                            {o.name} (#{o.user_id}, {o.policies})
                                                        </button>
                                                    </React.Fragment>
                                                ))
                                            ) : (
                                                <span className="text-amber-700">ninguém neste nível.</span>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
