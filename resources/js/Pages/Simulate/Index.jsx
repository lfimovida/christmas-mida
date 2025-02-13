import { Head } from "@inertiajs/react";
import SimulatorHealth from "@/Components/Simulator/SimulatorHealth";
import SimulatorVP from "@/Components/Simulator/SimulatorVP";
import SimulatorVH from "@/Components/Simulator/SimulatorVH";

export default function Simulate({ title, type, ...props }) {

    return (
        <>
            <Head title={title ?? 'Simular'} />

            {(type === 'vh') && <SimulatorVH {...props} />}
            {(type === 'vp') && <SimulatorVP {...props} />}
            {(type === 'health') && <SimulatorHealth {...props} />}

        </>
    );
}
