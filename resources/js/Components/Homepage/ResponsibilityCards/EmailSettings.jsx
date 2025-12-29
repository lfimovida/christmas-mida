import { EmailIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function EmailSettingsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={EmailIcon}
            title="Configurações de Email"
            onClick={route("admin.email-settings.index")}
            {...props}
        />
    );
}





