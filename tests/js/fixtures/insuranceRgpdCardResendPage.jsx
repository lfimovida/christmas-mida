// LF-101093 — the staff card «Consentimento RGPD» with one person whose
// request failed. axios (aliased) answers the resend with a 422; router.reload
// (window.__RELOAD__) finishes on the next tick, as Inertia does after a reload.
import InsurancePeopleRgpd from '@/Components/Proposals/Review/InsurancePeopleRgpd';

window.route = (name) => '/__route__/' + name;

const data = {
    consent_enabled: true, edit_enabled: false, any_rejected: false, erasure: null, erased_on: null,
    people: [{
        type: 'insured_person', id: 7, role: '1.ª pessoa segura', name: 'Diana Primeira', email: 'diana@example.invalid',
        state: 'send_failed', send_failure: 'O servidor de email não respondeu. Tente reenviar mais tarde; se continuar, avise a equipa técnica.',
        sent_at: null, signed_at: null, rejected_at: null, birth_date: null, can_resend: true, can_edit: false, can_read_cc: false,
    }],
};

export default function InsuranceRgpdCardResendPageFixture() {
    return <main><InsurancePeopleRgpd proposalId={5} data={data} /></main>;
}
