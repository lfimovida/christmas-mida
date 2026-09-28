import { usePage } from "@inertiajs/react";
import { PersonIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

// LF-100308 — o cartão só existe para quem o servidor deixa registar
// utilizadores (`canRegisterStaff` = StaffManagementAccess::canRegister, a
// mesma função que guarda /equipa/criar). Nenhuma lista de papéis aqui: um DE
// ou DDJ deixou de o ver porque a rota os recusa, não por uma segunda lista.
export default function StaffRegistrationsCard({ ...props }) {
    const canRegisterStaff = usePage().props?.canRegisterStaff === true;

    if (!canRegisterStaff) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={PersonIcon}
            title="Registos Internos"
            onClick={route("staff")}
            {...props}
        />
    );
}
