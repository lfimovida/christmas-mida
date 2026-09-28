// LF-100369 B4 — página de fixture do modalA11y.test.mjs: um modal migrado
// real (CancelReasonModal, sobre o Modal partilhado) com um botão que o abre,
// e ligações antes e depois para o Tab ter para onde fugir.
import { useState } from 'react';
import CancelReasonModal from '@/Components/ProcessManagement/CancelReasonModal';

export default function ModalA11yPage() {
    const [open, setOpen] = useState(false);
    const [value, setValue] = useState('');
    const [saving, setSaving] = useState(false);
    window.__setSaving = setSaving;
    return (
        <div>
            <a href="#antes" id="antes">Antes</a>
            <button type="button" id="abrir" onClick={() => setOpen(true)}>Cancelar processo</button>
            <a href="#depois" id="depois">Depois</a>
            <CancelReasonModal
                open={open}
                value={value}
                onChange={setValue}
                onConfirm={() => {}}
                onClose={() => setOpen(false)}
                saving={saving}
            />
        </div>
    );
}
