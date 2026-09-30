import { FaExclamationTriangle } from "react-icons/fa";
import ResponsibilityCard from "../ResponsibilityCard";
import { usePage } from "@inertiajs/react";

export default function PoliciesAtRiskCard({ ...props }) {
    if (usePage().props?.homepageNavigation?.atRiskPolicies === false) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={FaExclamationTriangle}
            onClick={route("reminders.at-risk")}
            title={props.title ? props.title : <>Apólices<br></br>em Risco</>}
            {...props}
        />
    );
}
