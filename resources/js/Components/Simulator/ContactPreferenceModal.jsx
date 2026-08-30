import { useState, useEffect } from "react";
import Modal from "@/Components/Modal";
import { Button } from "@headlessui/react";

// LF-100143 — a preferência de contacto é agora autenticada pelo public_token
// da própria simulação (o padrão de publico/docs/{token} e publico/rgpd/{token}),
// e já não pelo id da linha, que qualquer pessoa podia percorrer.
export default function ContactPreferenceModal({ simulationToken, onClose }) {
    const [show, setShow] = useState(false);
    const [loading, setLoading] = useState(false);

    useEffect(() => {
        // Show modal after 3 seconds
        const timer = setTimeout(() => {
            setShow(true);
        }, 3000);

        return () => clearTimeout(timer);
    }, []);

    const handleResponse = async (wantsContact) => {
        if (!simulationToken) {
            setShow(false);
            if (onClose) onClose();
            return;
        }

        setLoading(true);
        try {
            await window.axios.post(route('simulations.update-contact', simulationToken), {
                wants_contact: wantsContact,
            });

            setShow(false);
            if (onClose) onClose();
        } catch (error) {
            console.error('Error updating contact preference:', error);
        } finally {
            setLoading(false);
        }
    };

    if (!show) return null;

    return (
        <Modal show={show} onClose={() => {}} closeable={false}>
            <div className="p-6 md:p-8">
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
            </div>
        </Modal>
    );
}

