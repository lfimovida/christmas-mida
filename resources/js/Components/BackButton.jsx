import SecondaryButton from "./SecondaryButton";
import { Link } from "@inertiajs/react";

export default function BackButton({ previousRoute }) {
    return (
        <SecondaryButton href={route(previousRoute)}>Anterior</SecondaryButton>
    );
}
