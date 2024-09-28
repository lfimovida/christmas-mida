import { DocumentsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function DocumentsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={DocumentsIcon}
            title="Documentos"
            {...props}
        />
    );
}
