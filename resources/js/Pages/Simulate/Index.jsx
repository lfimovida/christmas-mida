import { Head, Link, usePage } from "@inertiajs/react";
import SimulatorHealth from "@/Components/Simulator/SimulatorHealth";
import SimulatorVP from "@/Components/Simulator/SimulatorVP";
import SimulatorVH from "@/Components/Simulator/SimulatorVH";
import SimulatorPersonalAccidents from "@/Components/Simulator/SimulatorPersonalAccidents";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";

export default function Simulate({ title, type, ...props }) {
    const { auth } = usePage().props;
    
    // If no type is provided, show the selection page
    if (!type) {
        return (
            <>
                <Head title="Simuladores" />
                <AuthenticatedLayout
                    user={auth?.user}
                    header={
                        <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                            Simuladores
                        </h2>
                    }
                >
                    <div className="py-12">
                        <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                            <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                                <div className="p-6 text-gray-900">
                                    <h1 className="text-3xl font-bold text-lf-blue mb-8 text-center">
                                        Selecione o Simulador
                                    </h1>
                                    
                                    <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">
                                        <Link
                                            href={route("simulate.vp")}
                                            className="flex flex-col items-center p-6 bg-white border-2 border-lf-blue rounded-3xl hover:bg-lf-blue hover:text-white transition-all duration-300 transform hover:scale-105"
                                        >
                                            <div className="text-4xl mb-4">📋</div>
                                            <h3 className="text-xl font-bold mb-2 text-center">
                                                Vida Pleno
                                            </h3>
                                            <p className="text-sm text-center text-gray-600 hover:text-white">
                                                Simular seguro de vida pleno
                                            </p>
                                        </Link>

                                        <Link
                                            href={route("simulate.vh")}
                                            className="flex flex-col items-center p-6 bg-white border-2 border-lf-blue rounded-3xl hover:bg-lf-blue hover:text-white transition-all duration-300 transform hover:scale-105"
                                        >
                                            <div className="text-4xl mb-4">🏠</div>
                                            <h3 className="text-xl font-bold mb-2 text-center">
                                                Vida Habitação
                                            </h3>
                                            <p className="text-sm text-center text-gray-600 hover:text-white">
                                                Simular seguro de vida habitação
                                            </p>
                                        </Link>

                                        <Link
                                            href={route("simulate.health")}
                                            className="flex flex-col items-center p-6 bg-white border-2 border-lf-blue rounded-3xl hover:bg-lf-blue hover:text-white transition-all duration-300 transform hover:scale-105"
                                        >
                                            <div className="text-4xl mb-4">🏥</div>
                                            <h3 className="text-xl font-bold mb-2 text-center">
                                                Saúde
                                            </h3>
                                            <p className="text-sm text-center text-gray-600 hover:text-white">
                                                Simular seguro de saúde
                                            </p>
                                        </Link>

                                        <Link
                                            href={route("simulate.personal-accidents")}
                                            className="flex flex-col items-center p-6 bg-white border-2 border-lf-blue rounded-3xl hover:bg-lf-blue hover:text-white transition-all duration-300 transform hover:scale-105"
                                        >
                                            <div className="text-4xl mb-4">🛡️</div>
                                            <h3 className="text-xl font-bold mb-2 text-center">
                                                Acidentes Pessoais
                                            </h3>
                                            <p className="text-sm text-center text-gray-600 hover:text-white">
                                                Simular seguro de acidentes pessoais
                                            </p>
                                        </Link>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </AuthenticatedLayout>
            </>
        );
    }

    // If type is provided, show the specific simulator
    return (
        <>
            <Head title={title ?? 'Simular'} />

            {(type === 'vh') && <SimulatorVH {...props} />}
            {(type === 'vp') && <SimulatorVP {...props} />}
            {(type === 'health') && <SimulatorHealth {...props} />}
            {(type === 'personal-accidents') && <SimulatorPersonalAccidents {...props} />}
        </>
    );
}
