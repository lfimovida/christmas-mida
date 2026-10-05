import { CreditCardIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { usePage } from "@inertiajs/react";

export default function CreditCard({ ...props }) {
    if (usePage().props?.homepageNavigation?.personalCommissions === false) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={CreditCardIcon}
            title="Comissões"
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : route("comissoes")
            }
            {...props}
        />
    );
}
