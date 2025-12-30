import { Head, useForm, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import CheckboxInput from "@/Components/CheckboxInput";
import NumberInput from "@/Components/NumberInput";
import TextInput from "@/Components/TextInput";
import { handleToast } from "@/Components/toast";
import { useEffect } from "react";

export default function GeneralSettings({ auth, settings }) {
    const { flash } = usePage().props;
    
    const { data, setData, put, processing, errors } = useForm({
        cc_upload_mandatory: settings?.cc_upload_mandatory?.value ?? true,
        vh_default_euribor: settings?.vh_default_euribor?.value ?? '2.217',
        homepage_simulate_url_normal: settings?.homepage_simulate_url_normal?.value ?? 'simulate',
        homepage_simulate_url_god: settings?.homepage_simulate_url_god?.value ?? 'simulate',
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
                news={true}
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

                                {/* VH Simulator Section */}
                                <div className="border-b border-gray-200 pb-6">
                                    <h3 className="text-lg font-semibold text-primary mb-4">Simulador Vida Habitação</h3>
                                    
                                    <div className="flex flex-col space-y-4">
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <NumberInput
                                                    name="vh_default_euribor"
                                                    title="Euribor Padrão"
                                                    value={data.vh_default_euribor}
                                                    onChange={(e) => setData("vh_default_euribor", e.target.value)}
                                                    min="0"
                                                    max="5"
                                                    step="0.001"
                                                    className="bg-white text-primary p-4"
                                                />
                                                <p className="text-sm text-gray-600 mt-1">
                                                    {settings?.vh_default_euribor?.description || 
                                                     'Valor padrão da taxa Euribor para o simulador de Vida Habitação. Valor entre 0 e 5%.'}
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                {/* Homepage Simulate Redirect Section */}
                                <div className="border-b border-gray-200 pb-6">
                                    <h3 className="text-lg font-semibold text-primary mb-4">Botão "Simular" na Página Inicial</h3>
                                    
                                    <div className="flex flex-col space-y-4">
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <TextInput
                                                    name="homepage_simulate_url_normal"
                                                    title="URL de Redirecionamento (Modo Normal)"
                                                    value={data.homepage_simulate_url_normal}
                                                    onChange={(e) => setData("homepage_simulate_url_normal", e.target.value)}
                                                    className="bg-white text-primary p-4"
                                                    noUppercase={true}
                                                />
                                                <p className="text-sm text-gray-600 mt-1">
                                                    {settings?.homepage_simulate_url_normal?.description || 
                                                     'URL ou nome da rota para redirecionar quando o botão "Simular" é clicado na página inicial (modo normal). Pode ser um nome de rota (ex: "simulate") ou uma URL externa (ex: "https://www.realvidaseguros.pt/area-reservada-agentes").'}
                                                </p>
                                            </div>
                                        </div>
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <TextInput
                                                    name="homepage_simulate_url_god"
                                                    title="URL de Redirecionamento (Modo God)"
                                                    value={data.homepage_simulate_url_god}
                                                    onChange={(e) => setData("homepage_simulate_url_god", e.target.value)}
                                                    className="bg-white text-primary p-4"
                                                    noUppercase={true}
                                                />
                                                <p className="text-sm text-gray-600 mt-1">
                                                    {settings?.homepage_simulate_url_god?.description || 
                                                     'URL ou nome da rota para redirecionar quando o botão "Simular" é clicado na página inicial (modo god). Pode ser um nome de rota (ex: "simulate") ou uma URL externa (ex: "https://www.realvidaseguros.pt/area-reservada-agentes").'}
                                                </p>
                                            </div>
                                        </div>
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

