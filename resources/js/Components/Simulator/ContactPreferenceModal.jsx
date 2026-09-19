import { useState, useEffect } from "react";
import Modal from "@/Components/Modal";
import TextInput from "@/Components/TextInput";
import MarketingConsentCheckbox from "@/Components/MarketingConsentCheckbox";
import { Button } from "@headlessui/react";

// LF-100143 — a preferência de contacto é agora autenticada pelo public_token
// da própria simulação (o padrão de publico/docs/{token} e publico/rgpd/{token}),
// e já não pelo id da linha, que qualquer pessoa podia percorrer.
// LF-100257 — o contacto (email/telefone + consentimento) saiu do formulário
// e chega aqui: o «Sim» abre o passo 2 para pedir os dados. Sem contacto não
// há lead nem registo de consentimento — só o booleano fica guardado.
export default function ContactPreferenceModal({ simulationToken, onClose }) {
    const [show, setShow] = useState(false);
    const [step, setStep] = useState(1);
    const [loading, setLoading] = useState(false);
    const [email, setEmail] = useState("");
    const [phone, setPhone] = useState("");
    const [marketingConsent, setMarketingConsent] = useState(false);
    const [error, setError] = useState("");

    useEffect(() => {
        // Show modal after 3 seconds
        const timer = setTimeout(() => {
            setShow(true);
        }, 3000);

        return () => clearTimeout(timer);
    }, []);

    const postPreference = async (payload) => {
        setLoading(true);
        try {
            await window.axios.post(route('simulations.update-contact', simulationToken), payload);
            setShow(false);
            if (onClose) onClose();
        } catch (error) {
            const message = error?.response?.data?.error
                || 'Não foi possível registar. Tente novamente.';
            setError(message);
            console.error('Error updating contact preference:', error);
        } finally {
            setLoading(false);
        }
    };

    const handleResponse = async (wantsContact) => {
        if (!simulationToken) {
            setShow(false);
            if (onClose) onClose();
            return;
        }

        if (!wantsContact) {
            await postPreference({ wants_contact: false });
            return;
        }

        setError("");
        setStep(2);
    };

    const handleConfirmContact = async () => {
        if (!email.trim() && !phone.trim()) {
            setError('Indique um email ou um telefone para podermos contactar.');
            return;
        }
        setError("");
        await postPreference({
            wants_contact: true,
            email: email.trim(),
            phone: phone.trim(),
            marketing_consent: marketingConsent,
        });
    };

    if (!show) return null;

    return (
        <Modal show={show} onClose={() => {}} closeable={false}>
            <div className="p-6 md:p-8">
                {step === 1 ? (
                    <>
                        <h2 className="text-2xl md:text-3xl font-bold text-primary mb-4 uppercase">
                            Deseja ser contactado?
                        </h2>
                        <p className="text-primary mb-6 text-base md:text-lg">
                            Gostaria que um dos nossos especialistas entrasse em contacto consigo para esclarecer dúvidas sobre esta simulação?
                        </p>
                        <div className="flex flex-col sm:flex-row gap-4 justify-end">
                            <Button
                                onClick={() => handleResponse(false)}
                                disabled={loading}
                                className="bg-gray-200 hover:bg-gray-300 text-primary p-3 md:p-4 text-base md:text-lg font-bold px-6 md:px-8 rounded-full w-full sm:w-auto"
                            >
                                Não, obrigado
                            </Button>
                            <Button
                                onClick={() => handleResponse(true)}
                                disabled={loading}
                                className="bg-accent hover:bg-lf-blue text-white p-3 md:p-4 text-base md:text-lg font-bold px-6 md:px-8 rounded-full w-full sm:w-auto"
                            >
                                Sim, contacte-me
                            </Button>
                        </div>
                    </>
                ) : (
                    <>
                        <h2 className="text-2xl md:text-3xl font-bold text-primary mb-4 uppercase">
                            Como o contactamos?
                        </h2>
                        <p className="text-primary mb-6 text-base md:text-lg">
                            Deixe um email ou um telefone e um especialista fala consigo.
                        </p>
                        <div className="space-y-4 mb-4">
                            <TextInput
                                name="contact_email"
                                title="Email"
                                value={email}
                                onChange={(e) => setEmail(e.target.value)}
                                type="email"
                                noUppercase={true}
                            />
                            <TextInput
                                name="contact_phone"
                                title="Telefone"
                                value={phone}
                                onChange={(e) => setPhone(e.target.value)}
                                type="tel"
                                noUppercase={true}
                            />
                        </div>
                        <MarketingConsentCheckbox
                            checked={marketingConsent}
                            onChange={setMarketingConsent}
                        />
                        {error && (
                            <p className="text-red-600 text-sm mt-3">{error}</p>
                        )}
                        <div className="flex flex-col sm:flex-row gap-4 justify-end mt-6">
                            <Button
                                onClick={() => { setStep(1); setError(""); }}
                                disabled={loading}
                                className="bg-gray-200 hover:bg-gray-300 text-primary p-3 md:p-4 text-base md:text-lg font-bold px-6 md:px-8 rounded-full w-full sm:w-auto"
                            >
                                Voltar
                            </Button>
                            <Button
                                onClick={handleConfirmContact}
                                disabled={loading}
                                className="bg-accent hover:bg-lf-blue text-white p-3 md:p-4 text-base md:text-lg font-bold px-6 md:px-8 rounded-full w-full sm:w-auto"
                            >
                                Confirmar
                            </Button>
                        </div>
                    </>
                )}
            </div>
        </Modal>
    );
}

