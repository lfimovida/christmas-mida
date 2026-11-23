// LF-101105 — fixture page of askDialogReturnFocus.test.mjs: the real shared
// confirmation (useAskDialog) and the real DialogShell, opened from buttons the
// way the platform's screens open them. Test material, not a test.
import { useEffect, useRef, useState } from 'react';
import { DialogShell, useAskDialog } from '@/Components/AskDialog';

export default function AskDialogFocusPage() {
    const [ask, askDialog] = useAskDialog();
    const [answers, setAnswers] = useState([]);
    const [openerShown, setOpenerShown] = useState(true);
    const [busy, setBusy] = useState(false);
    const [shellOpen, setShellOpen] = useState(false);
    // A caller that moves the focus itself once answered (e.g. to a field to fix).
    const [focusTarget, setFocusTarget] = useState(0);
    const target = useRef(null);
    useEffect(() => {
        if (focusTarget > 0) target.current?.focus();
    }, [focusTarget]);
    const note = (answer) => setAnswers((list) => [...list, answer]);
    // For a dialog opened with nothing focused (no opener).
    window.__ask = async (options) => note(await ask(options));

    // A plain yes/no question.
    const confirm = async () => note(await ask({ title: 'Remover?', confirmLabel: 'Remover', tone: 'danger' }));
    // A question with a field (the insurance refusal asks for the NIF this way).
    const withField = async () => note(await ask({ title: 'Recusar?', confirmLabel: 'Recusar', input: { label: 'O seu NIF', required: true, single: true } }));
    // Three questions in a row, as «Guardar» on the real estate process detail.
    const chained = async () => {
        if (!(await ask({ title: 'Fechar o processo?', confirmLabel: 'Fechar processo' }))) return note('chain-1');
        if (!(await ask({ title: 'Passar para a etapa?', confirmLabel: 'Continuar' }))) return note('chain-2');
        note((await ask({ title: 'Mudar para a etapa?', confirmLabel: 'Continuar' })) ? 'chain-done' : 'chain-3');
    };
    // Two questions with a step in between (code that awaits something first):
    // the first dialog unmounts before the second opens, while the focus is on
    // <body> and the first one's focus return is still pending.
    const chainedAfterAwait = async () => {
        if (!(await ask({ title: 'Primeira pergunta?', confirmLabel: 'Sim' }))) return note('await-1');
        await Promise.resolve();
        note((await ask({ title: 'Segunda pergunta?', confirmLabel: 'Sim' })) ? 'await-done' : 'await-2');
    };
    const thenFocus = async () => {
        note(await ask({ title: 'Continuar para o campo?', confirmLabel: 'Continuar' }));
        setFocusTarget((n) => n + 1);
    };
    // The opener leaves the page while the dialog is open.
    const removing = async () => {
        const ok = await ask({ title: 'Apagar a linha?', confirmLabel: 'Apagar' });
        if (ok) setOpenerShown(false);
        note(ok);
    };
    // The opener is disabled by the action it confirmed (a request on its way).
    const saving = async () => {
        if (!(await ask({ title: 'Gravar?', confirmLabel: 'Gravar' }))) return;
        setBusy(true);
        note('saving');
    };

    return (
        <div>
            <a href="#antes" id="antes">Antes</a>
            {askDialog}
            <button type="button" id="confirmar" onClick={confirm}>Remover</button>
            <button type="button" id="com-campo" onClick={withField}>Recusar</button>
            <button type="button" id="encadeado" onClick={chained}>Guardar</button>
            <button type="button" id="encadeado-espera" onClick={chainedAfterAwait}>Continuar</button>
            {openerShown && <button type="button" id="remove-se" onClick={removing}>Apagar a linha</button>}
            <button type="button" id="ocupado" onClick={saving} disabled={busy}>Gravar</button>
            <button type="button" id="foca-depois" onClick={thenFocus}>Ir para o campo</button>
            <input id="alvo" ref={target} aria-label="Campo a corrigir" />
            <button type="button" id="shell" onClick={() => setShellOpen(true)}>Registar oferta</button>
            {shellOpen && (
                <DialogShell
                    title="Registar oferta"
                    onCancel={() => setShellOpen(false)}
                    footer={<button type="button" id="shell-cancelar" onClick={() => setShellOpen(false)}>Cancelar</button>}
                >
                    <input id="shell-valor" aria-label="Valor" />
                </DialogShell>
            )}
            <a href="#depois" id="depois">Depois</a>
            <output id="respostas">{JSON.stringify(answers)}</output>
        </div>
    );
}
