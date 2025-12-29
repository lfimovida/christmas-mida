import { DocumentsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function DocumentsManagementCard({ ...props }) {
    return (
        <ResponsibilityCard
            title="Gerir Documentos"
            Icon={DocumentsIcon}
            onClick={route("documents.manage")}
            {...props}
        />
    );
}








