import { useState, useEffect } from "react";
import Modal from "@/Components/Modal";
import { Button } from "@headlessui/react";

export default function ContactPreferenceModal({ simulationId, onClose }) {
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
        if (!simulationId) {
            setShow(false);
            if (onClose) onClose();
            return;
        }

        setLoading(true);
        try {
            const csrfToken = document
                .querySelector('meta[name="csrf-token"]')
                ?.getAttribute("content");

            const response = await fetch(route('simulations.update-contact', simulationId), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({ wants_contact: wantsContact }),
            });

            if (response.ok) {
                setShow(false);
                if (onClose) onClose();
            }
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

