import ResponsibilityCard from "../ResponsibilityCard";
import { ClipboardList } from "lucide-react";

// LF-100242 — as duas checklists de documentos exigidos (imóvel e
// financiamento), editáveis pela L&F. CEO/SuperAdmin e Gestora de Crédito (LF-1494).
export default function RequiredDocumentsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={ClipboardList}
            title="Documentos Exigidos"
            onClick={route("admin.required-documents.index")}
            {...props}
        />
    );
}
