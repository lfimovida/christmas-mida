import SecondaryButton from "./SecondaryButton";
import { Link } from "@inertiajs/react";

export default function BackButton({ previousRoute }) {
    return (
        <Link href={route(previousRoute)}>
            <SecondaryButton >Anterior</SecondaryButton>
        </Link>
    );
}
