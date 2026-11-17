import { useForm } from '@inertiajs/react';
import ComissoesLayout from '@/Layouts/ComissoesLayout';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Upload, Info, CheckCircle2 } from 'lucide-react';

export default function CancellationDebtImport({ auth, result }) {
    const { data, setData, post, processing, errors } = useForm({
        file: null,
        force: false,
    });

    const submit = (e) => {
        e.preventDefault();
        post(route('cancellation-debt.import-csv'), {
            forceFormData: true,
        });
    };

    return (
        <ComissoesLayout auth={auth}>
            <div className="space-y-6">
                <h1 className="text-2xl font-bold text-primary">Importar Dívida de Cancelados</h1>

                {/* Instructions */}
                <Card className="border-2 border-blue-200 shadow-sm rounded-2xl bg-blue-50">
                    <CardContent className="p-6">
                        <div className="flex gap-3">
                            <Info size={20} className="text-blue-600 flex-shrink-0 mt-0.5" />
                            <div>
                                <p className="font-medium text-blue-800 mb-2">Formato esperado do CSV (Real Vida Seguros)</p>
                                <p className="text-sm text-blue-700">
                                    O ficheiro CSV deve conter as colunas:{' '}
                                    <code className="bg-blue-100 px-1 rounded-lg">agent_code</code> (ou{' '}
                                    <code className="bg-blue-100 px-1 rounded-lg">codigo_agente</code>),{' '}
                                    <code className="bg-blue-100 px-1 rounded-lg">amount</code> (ou{' '}
                                    <code className="bg-blue-100 px-1 rounded-lg">valor</code>), e opcionalmente{' '}
                                    <code className="bg-blue-100 px-1 rounded-lg">description</code> (ou{' '}
                                    <code className="bg-blue-100 px-1 rounded-lg">descricao</code>).
                                </p>
                                <p className="text-sm text-blue-700 mt-1">
                                    Entradas duplicadas (mesmo agente, valor e descrição) são automaticamente ignoradas.
                                    Use "Forçar reimportação" para substituir.
                                </p>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Result from previous import */}
                {result && (
                    <Card className="border-2 border-green-200 shadow-sm rounded-2xl bg-green-50">
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-green-800">
                                <CheckCircle2 size={20} />
                                Resultado da Importação
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-4">
                                <div className="text-center">
                                    <p className="text-3xl font-bold text-green-600">{result.imported}</p>
                                    <p className="text-sm text-neutral-700">Importados</p>
                                </div>
                                <div className="text-center">
                                    <p className="text-3xl font-bold text-yellow-600">{result.duplicates}</p>
                                    <p className="text-sm text-neutral-700">Duplicados (ignorados)</p>
                                </div>
                                <div className="text-center">
                                    <p className="text-3xl font-bold text-red-600">{result.skipped}</p>
                                    <p className="text-sm text-neutral-700">Ignorados (erros)</p>
                                </div>
                            </div>
                            {result.warnings && result.warnings.length > 0 && (
                                <div className="mt-4 space-y-1">
                                    <p className="font-medium text-sm text-neutral-800">Avisos:</p>
                                    {result.warnings.map((w, i) => (
                                        <p key={i} className="text-sm text-yellow-700 bg-yellow-50 rounded-lg px-2 py-1">{w}</p>
                                    ))}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                )}

                {/* Upload Form */}
                <Card className="border-0 shadow-sm rounded-2xl">
                    <CardHeader>
                        <CardTitle>Carregar Ficheiro CSV</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="space-y-4">
                            <div>
                                <label className="block text-sm font-medium mb-1">
                                    Ficheiro CSV <span className="text-red-500">*</span>
                                </label>
                                <input
                                    type="file"
                                    accept=".csv,.txt"
                                    onChange={e => setData('file', e.target.files[0])}
                                    className="w-full border rounded-lg px-3 py-2 text-sm"
                                />
                                {errors.file && <p className="text-red-500 text-sm mt-1">{errors.file}</p>}
                            </div>
                            <div className="flex items-center gap-2">
                                <input
                                    type="checkbox"
                                    id="force"
                                    checked={data.force}
                                    onChange={e => setData('force', e.target.checked)}
                                    className="rounded-none"
                                />
                                <label htmlFor="force" className="text-sm text-neutral-700 cursor-pointer">
                                    Forçar reimportação (ignora verificação de duplicados)
                                </label>
                            </div>
                            <Button variant="dark" type="submit" disabled={processing || !data.file}>
                                <Upload size={16} className="mr-1" />
                                {processing ? 'A importar...' : 'Importar'}
                            </Button>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </ComissoesLayout>
    );
}
