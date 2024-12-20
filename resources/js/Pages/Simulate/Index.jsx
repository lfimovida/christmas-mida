import { Head } from "@inertiajs/react";
import SimulatorHealth from "@/Components/Simulator/SimularHealth";
import SimulatorVP from "@/Components/Simulator/SimularVP";
import SimulatorVH from "@/Components/Simulator/SimulatorVH";

export default function Simulate({ title, type }) {

    return (
        <>
            <Head title={title ?? 'Simular'} />

            {(type === 'vh') && <SimulatorVH />}
            {(type === 'vp') && <SimulatorVP />}
            {(type === 'health') && <SimulatorHealth />}

        </>
    );
}
