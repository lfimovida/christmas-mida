import { useForm } from "@inertiajs/react";


export default function NavButton({ label, path, reference, active = false }) {

    const { get } = useForm();

    const nextDash = (ref) => {
        if (ref !== reference) {
            get(ref);
        }
    };

    return (
        <div
            onClick={() => nextDash(path)}
            className={` 
            cursor-pointer py-3 text-xs px-10 flex justify-center 
            text-center uppercase rounded-2xl rounded-br-none rounded-bl-none ml-4 
            ${active ? "bg-white font-black" : "bg-gray-200"} 
            text-lf-blue 
        `}
        >
            {label}
        </div>
    )
}
