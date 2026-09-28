import { DocumentsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { usePage } from "@inertiajs/react";

export default function DocumentsCard({title, ...props }) {
    // Hidden only when the server says the route refuses (the Coordenador
    // Nacional — NationalCoordinatorBlockedRoutes); open to everyone else.
    if (usePage().props?.routeAccess?.documents === false) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={DocumentsIcon}
            title={title ? title : "Documentos"}
            onClick={route("documents")}
            {...props}
        />
    );
}
