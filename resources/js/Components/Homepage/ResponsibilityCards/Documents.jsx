import { DocumentsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function DocumentsCard({title, ...props }) {
    return (
        <ResponsibilityCard
            Icon={DocumentsIcon}
            title={title ? title : "Documentos"}
            onClick={route("documents")}
            {...props}
        />
    );
}
