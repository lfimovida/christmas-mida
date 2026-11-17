// LF-100369 B4 — página de fixture do modalA11y.test.mjs: um modal migrado
// real (CancelReasonModal, sobre o Modal partilhado) com um botão que o abre,
// e ligações antes e depois para o Tab ter para onde fugir.
import { useState } from 'react';
import CancelReasonModal from '@/Components/ProcessManagement/CancelReasonModal';
import Modal from '@/Components/Modal';

export default function ModalA11yPage() {
    const [open, setOpen] = useState(false);
    const [value, setValue] = useState('');
    const [saving, setSaving] = useState(false);
    const [short, setShort] = useState(false);
    window.__setSaving = setSaving;
    return (
        <div>
            <a href="#antes" id="antes">Antes</a>
            <button type="button" id="abrir" onClick={() => setOpen(true)}>Cancelar processo</button>
            <a href="#depois" id="depois">Depois</a>
            <button type="button" id="abrir-curto" onClick={() => setShort(true)}>Confirmação curta</button>
            {/* como as páginas que passavam mb-0 para anular o antigo mb-6 */}
            <Modal show={short} onClose={() => setShort(false)} labelledBy="curto-titulo" panelClassName="mb-0 p-6">
                <h2 id="curto-titulo">Confirmar?</h2>
            </Modal>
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
