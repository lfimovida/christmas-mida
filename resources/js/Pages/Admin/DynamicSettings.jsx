import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';

const show = v => v == null ? '—' : typeof v === 'object' ? JSON.stringify(v, null, 2) : String(v);
const day = v => v ? String(v).slice(0, 10) : '—';
const labels = { 'rates.euribor_6m': 'Euribor 6 meses', 'rates.euribor_12m': 'Euribor 12 meses', vh_default_euribor: 'Euribor padrão — Vida Habitação', imt_hpp_continente: 'IMT — HPP, Continente', selo: 'Imposto do Selo' };
const states = { pending: 'Pendente', approved: 'Aprovada', rejected: 'Rejeitada', stale: 'Desatualizada', reviewed: 'Revista' };

function Proposal({ proposal, canDecide, euriborFrequency }) {
    const form = useForm({ note: '' });
    const [processing, setProcessing] = useState(false);
    const o = proposal.observation || {};
    const bpstat = o.provider === 'bpstat' && o.value != null && euriborFrequency === 'monthly_average';
    const dre = o.provider === 'dre' && o.value == null;
    const submit = action => {
        router.post(route('admin.dynamic-settings.decide', proposal.id), { action, note: form.data.note }, {
            preserveScroll: true,
            onBefore: () => form.clearErrors(),
            onStart: () => setProcessing(true),
            onError: errors => form.setError(errors),
            onFinish: () => setProcessing(false),
        });
    };
    return <article className="bg-white rounded-lg shadow-sm p-5 space-y-3" id={`proposal-${proposal.id}`}>
        <div className="flex justify-between"><h3 className="font-semibold">{labels[o.variable_key] || o.variable_key}</h3><span>{states[proposal.status] || proposal.status}</span></div>
        <div className="grid md:grid-cols-2 gap-2 text-sm whitespace-pre-wrap [&>div]:min-w-0 [&>div]:break-words">
            <div>Valor ao criar a proposta: <strong>{show(proposal.current_value)}</strong></div>
            <div>Valor em vigor: <strong>{show(proposal.current_effective_value)}</strong></div>
            <div>Proposto: <strong>{dre ? 'Revisão necessária' : show(proposal.proposed_value)}</strong></div>
            <div>Unidade: {o.unit === 'percent' ? '%' : 'Revisão legislativa'}</div>
            <div>Referência: {day(o.reference_date)}</div>
            <div>Publicação: {day(o.publication_date)}</div>
            <div>Obtido: {o.fetched_at || '—'}</div>
            <div>Criado: {day(proposal.created_at)}</div>
            {dre && <div>Entrada em vigor: {proposal.effective_date || 'desconhecida'}</div>}
            <div>Aplicado: {show(proposal.applied_value)}</div>
            <div>Fonte: {o.source_url ? <a className="text-primary underline" href={o.source_url} target="_blank" rel="noreferrer">{o.provider || 'oficial'}</a> : '—'}</div>
        </div>
        {o.metadata?.diploma && <p className="text-sm font-semibold">{o.metadata.diploma} — {o.metadata.title}</p>}
        {o.variable_key === 'vh_default_euribor' && o.metadata?.source_value && <p className="text-sm text-neutral-600">Valor BPstat original: {o.metadata.source_value}% — proposta arredondada a três casas.</p>}
        {o.metadata?.evidence && <p className="text-sm">Evidência: {o.metadata.evidence}</p>}
        {o.provider === 'dre' && o.value == null && <p className="text-sm text-amber-700">Revisão necessária — sem valores extraídos</p>}
        {proposal.decider && <p className="text-sm text-neutral-600">Decidido por {proposal.decider} em {proposal.decided_at}: {proposal.decision_note || '—'}</p>}
        {proposal.status === 'pending' && canDecide && <form onSubmit={e => e.preventDefault()} className="space-y-2"><textarea aria-label="Nota da decisão" className="w-full rounded-lg border" value={form.data.note} onChange={e => form.setData('note', e.target.value)} placeholder="Nota (obrigatória na revisão)" />{form.errors.note && <p className="text-red-600 text-sm">{form.errors.note}</p>}<div className="flex gap-2 flex-wrap">{bpstat && <button disabled={processing} onClick={() => submit('approve')} className="px-3 py-2 rounded-lg bg-green-600 text-white">Aprovar</button>}<button disabled={processing} onClick={() => submit('reject')} className="px-3 py-2 rounded-lg bg-red-600 text-white">Rejeitar</button>{dre && <button disabled={processing} onClick={() => submit('review')} className="px-3 py-2 rounded-lg bg-neutral-600 text-white">Concluir revisão (sem aplicar valores)</button>}<Link className="px-3 py-2 text-primary underline" href={route(o.variable_key === 'vh_default_euribor' ? 'admin.general-settings.index' : 'admin.credit-simulator-settings.index')}>Abrir definições</Link></div></form>}
    </article>;
}

export default function DynamicSettings({ auth, proposals, canDecide, euriborFrequency, selectedProposal }) {
    const { flash = {} } = usePage().props;
    return <AuthenticatedLayout user={auth.user}><Head title="Variáveis dinâmicas" /><div className="py-10 max-w-6xl mx-auto px-4"><h1 className="text-2xl font-bold mb-2">Variáveis financeiras dinâmicas</h1><p className="text-neutral-600 mb-6">Referência Euribor: {euriborFrequency === 'monthly_average' ? 'Média mensal BPstat' : 'desativada'}</p>{selectedProposal && <Link href={route('admin.dynamic-settings.index')} className="inline-flex mb-4 text-primary underline">Voltar às propostas</Link>}{flash.success && <p className="mb-4 text-green-700">{flash.success}</p>}{flash.warning && <p className="mb-4 text-amber-700">{flash.warning}</p>}{proposals.data?.length ? <div className="space-y-4">{proposals.data.map(p => <Proposal key={p.id} proposal={p} canDecide={canDecide} euriborFrequency={euriborFrequency} />)}</div> : <p className="bg-white rounded-lg p-6 text-neutral-600">Sem propostas de alteração.</p>}<div className="mt-6 flex gap-2">{proposals.links?.map((link, i) => <Link key={i} href={link.url || '#'} className={link.active ? 'font-bold' : ''} dangerouslySetInnerHTML={{ __html: link.label }} />)}</div></div></AuthenticatedLayout>;
}
