import { Inertia } from '@inertiajs/inertia';
import SecondaryButton from "./SecondaryButton";

const handleBack = () => {
    Inertia.post(route("proposal.go-back"));
};

export default function BackButton() {
    return <SecondaryButton onClick={handleBack}>Anterior</SecondaryButton>;
}
