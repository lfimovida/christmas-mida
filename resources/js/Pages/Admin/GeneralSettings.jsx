import { Head, useForm, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import CheckboxInput from "@/Components/CheckboxInput";
import { handleToast } from "@/Components/toast";
import { useEffect } from "react";

export default function GeneralSettings({ auth, settings }) {
    const { flash } = usePage().props;
    
    const { data, setData, put, processing, errors } = useForm({
        cc_upload_mandatory: settings?.cc_upload_mandatory?.value ?? true,
    });

    useEffect(() => {
        if (flash?.success) {
            handleToast({ message: flash.success, type: 'success' });
        }
        if (flash?.error) {
            handleToast({ message: flash.error, type: 'error' });
        }
    }, [flash]);

    const submit = (e) => {
        e.preventDefault();
        put(route("admin.general-settings.update"), {
            onSuccess: () => {
                handleToast({ message: 'Configurações atualizadas com sucesso!', type: 'success' });
            },
            onError: () => {
                handleToast({ message: 'Erro ao atualizar configurações', type: 'error' });
            }
        });
    };

    return (
        <>
            <Head title="Configurações Gerais" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
            >
                <div className="py-6 sm:py-12">
                    <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                        <div className="bg-white rounded-lg shadow-sm p-6">
                            <h2 className="text-2xl font-bold text-primary mb-6">Configurações Gerais</h2>
                            
                            <form onSubmit={submit} className="space-y-6">
                                {/* Proposals Section */}
                                <div className="border-b border-gray-200 pb-6">
                                    <h3 className="text-lg font-semibold text-primary mb-4">Propostas</h3>
                                    
                                    <div className="flex flex-col space-y-4">
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <div className="flex items-center gap-3">
                                                    <CheckboxInput
                                                        name="cc_upload_mandatory"
                                                        checked={data.cc_upload_mandatory}
                                                        onChange={(e) => setData("cc_upload_mandatory", e.target.checked)}
                                                    />
                                                    <div>
                                                        <span className="text-primary font-bold text-sm uppercase">
                                                            Upload de CC Obrigatório
                                                        </span>
                                                        <p className="text-sm text-gray-600 mt-1">
                                                            {settings?.cc_upload_mandatory?.description || 
                                                             'Define se o upload do Cartão de Cidadão é obrigatório no processo de criação de propostas.'}
                                                        </p>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        
                                        {!data.cc_upload_mandatory && (
                                            <div className="bg-yellow-50 border border-yellow-200 rounded-lg p-4 ml-8">
                                                <p className="text-sm text-yellow-800">
                                                    <strong>Atenção:</strong> Ao desativar esta opção, os utilizadores poderão 
                                                    submeter propostas sem fazer upload do Cartão de Cidadão. Certifique-se de 
                                                    que esta é a configuração desejada.
                                                </p>
                                            </div>
                                        )}
                                    </div>
                                </div>

                                {/* Submit Button */}
                                <div className="flex justify-end">
                                    <PrimaryButton disabled={processing}>
                                        {processing ? 'A guardar...' : 'Guardar Alterações'}
                                    </PrimaryButton>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}

