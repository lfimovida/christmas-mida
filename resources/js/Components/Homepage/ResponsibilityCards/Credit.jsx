import { CreditCardIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function CreditCard({ ...props }) {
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
