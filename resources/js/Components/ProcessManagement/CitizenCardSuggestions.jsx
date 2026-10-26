import React, { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { router, usePage } from '@inertiajs/react';
import { CC_OCR_FIELDS, citizenCardResponseMatches, selectedCitizenCardFields } from '@/lib/citizenCardOcr';
import Modal from '@/Components/Modal';

const labels = { name: 'Nome completo', birth_date: 'Data de nascimento' };
const readingStatus = {
    missing: 'Não foi possível ler este campo.',
    ambiguous: 'Leitura ambígua. Confirma o valor ou preenche manualmente.',
    inconsistent: 'Dados inconsistentes. Confirma o valor ou preenche manualmente.',
    low_confidence: 'Leitura com baixa confiança. Confirma cuidadosamente.',
    readable: 'Sugestão sujeita à tua confirmação.',
};
const unavailable = 'Não foi possível extrair os dados do CC. O documento mantém-se carregado; podes preencher os dados manualmente.';

export function CitizenCardExtractionCheckbox({ checked, onChange, disabled = false }) {
    return <label className="flex items-center gap-2 px-3 py-3 text-sm text-neutral-800">
        <input type="checkbox" checked={checked} disabled={disabled} onChange={(e) => onChange(e.target.checked)} className="accent-accent" />
        Extrair os dados do CC
    </label>;
}

// Authenticated staff may also extract a CC received through the client's public link.
export function CitizenCardExtractionAction({ proposalId, holderId, documentId }) {
    const ocr = useCitizenCardOcr(proposalId, holderId, documentId);
    const titleId = React.useId();
    return <>
        <button type="button" className="rounded-full border border-neutral-200 px-3 py-1.5 text-xs font-semibold text-neutral-800" onClick={() => { const token = ocr.begin(); ocr.extract(documentId, token); }}>Extrair dados do CC</button>
        <Modal show={!!ocr.state} onClose={() => ocr.begin()} maxWidth="md" labelledBy={titleId}>
            <div className="p-4"><h2 id={titleId} className="font-bold text-primary">Dados do Cartão de Cidadão</h2><CitizenCardSuggestions state={ocr.state} onConfirm={ocr.confirm} /></div>
        </Modal>
    </>;
}

export function useCitizenCardOcr(proposalId, holderId, scope = '') {
    const actorId = usePage().props.auth?.user?.id ?? '';
    const key = `${actorId}:${proposalId}:${holderId}:${scope}`;
    const request = useRef({ generation: 0, controller: null, key });
    const [state, setState] = useState(null);
    // Updating the key during render also invalidates responses before effects run.
    if (request.current.key !== key) {
        request.current.controller?.abort();
        request.current = { generation: request.current.generation + 1, controller: null, key };
    }
    useEffect(() => () => {
        request.current.generation += 1;
        request.current.controller?.abort();
    }, [key]);
    const begin = () => {
        request.current.controller?.abort();
        const generation = ++request.current.generation;
        setState(null);
        return { generation, key };
    };
    const active = (token) => token.key === request.current.key && token.generation === request.current.generation;
    const extract = async (documentId, token) => {
        if (!active(token)) return;
        if (!documentId) {
            setState({ key, error: unavailable });
            return;
        }
        const controller = new AbortController();
        request.current.controller = controller;
        setState({ key, processing: true });
        try {
            const { data } = await axios.post(route('process.cc-ocr.extract', { proposalId, holderId, documentId }), {}, { signal: controller.signal });
            if (!active(token)) return;
            if (!citizenCardResponseMatches(data, proposalId, holderId, documentId)) throw new Error('Invalid document scope');
            setState({ key, result: data, token });
        } catch {
            if (active(token)) setState({ key, error: unavailable });
        }
    };
    const confirm = async (fields) => {
        const snapshot = state;
        if (!snapshot?.result || !active(snapshot.token)) return;
        const { document_id: documentId, revision, document_revision: documentRevision } = snapshot.result;
        const controller = new AbortController();
        request.current.controller = controller;
        setState({ ...snapshot, saving: true, error: null });
        try {
            await axios.post(route('process.cc-ocr.confirm', { proposalId, holderId, documentId }), {
                fields, revision, document_revision: documentRevision, confirmed: true,
            }, { signal: controller.signal });
            if (!active(snapshot.token)) return;
            setState({ key, saved: true });
            router.reload({ preserveScroll: true, preserveState: true });
        } catch {
            if (active(snapshot.token)) setState({ key, error: 'Não foi possível guardar as sugestões. Os dados ou o documento podem ter mudado. Confirma os dados manualmente ou carrega novamente o CC.' });
        }
    };
    return { begin, extract, confirm, state: state?.key === key ? state : null };
}

export default function CitizenCardSuggestions({ state, onConfirm }) {
    const result = state?.result;
    const [draft, setDraft] = useState({});
    const [selected, setSelected] = useState({});
    useEffect(() => {
        setDraft(Object.fromEntries(CC_OCR_FIELDS.map((field) => [field, result?.suggestions?.[field]?.value ?? ''])));
        setSelected({});
    }, [result]);
    if (!state) return null;
    return <section aria-label="Extração do Cartão de Cidadão" className="m-3 rounded-2xl border border-neutral-200 p-4 text-sm text-neutral-800">
        {state.processing && <p role="status">A extrair os dados do CC… Podes continuar a trabalhar no processo.</p>}
        {state.error && <p role="alert">{state.error}</p>}
        {state.saved && <p role="status">Campos escolhidos guardados.</p>}
        {result && <>
            <p className="font-semibold">Confirma os dados extraídos antes de guardar.</p>
            <p className="mt-1 text-neutral-600">Seleciona apenas os campos que pretendes guardar. Os dados atuais mantêm-se até confirmares.</p>
            {CC_OCR_FIELDS.map((field) => {
                const suggestion = result.suggestions?.[field];
                return <div key={field} className="mt-3">
                    <label className="flex items-center gap-2 font-semibold">
                        <input type="checkbox" checked={selected[field] === true} disabled={state.saving} onChange={(e) => setSelected((s) => ({ ...s, [field]: e.target.checked }))} className="accent-accent" />
                        Guardar {labels[field].toLowerCase()}
                    </label>
                    <p className="my-1 text-neutral-600">Atual: {result.current?.[field] || 'Por preencher'}</p>
                    <label className="block">{labels[field]}
                        <input type={field === 'birth_date' ? 'date' : 'text'} value={draft[field] ?? ''} disabled={state.saving} maxLength={field === 'name' ? 255 : undefined} onChange={(e) => setDraft((d) => ({ ...d, [field]: e.target.value }))} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm" />
                    </label>
                    <p className="mt-1 text-xs text-neutral-600">{readingStatus[suggestion?.status] || readingStatus.missing}</p>
                </div>;
            })}
            <button type="button" disabled={state.saving || !Object.keys(selectedCitizenCardFields(draft, selected)).length} onClick={() => onConfirm(selectedCitizenCardFields(draft, selected))} className="mt-4 rounded-full bg-primary px-4 py-2 font-semibold text-white disabled:opacity-50">
                {state.saving ? 'A guardar…' : 'Confirmar e guardar campos escolhidos'}
            </button>
        </>}
    </section>;
}
