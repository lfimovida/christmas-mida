import { usePage } from "@inertiajs/react";
import { FaCube } from "react-icons/fa";
import ResponsibilityCard from "../ResponsibilityCard";

export default function DesignerResponsibilities() {
    const { canManageMidaVisualAssets = false } = usePage().props;

    return canManageMidaVisualAssets && (
        <ResponsibilityCard
            Icon={FaCube}
            title="Assets visuais da MIDA"
            onClick={route("admin.mida-assets.index")}
        />
    );
}
