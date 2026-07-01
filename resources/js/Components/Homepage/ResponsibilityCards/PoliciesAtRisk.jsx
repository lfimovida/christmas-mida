import { FaExclamationTriangle } from "react-icons/fa";
import ResponsibilityCard from "../ResponsibilityCard";

export default function PoliciesAtRiskCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={FaExclamationTriangle}
            onClick={route("reminders.at-risk")}
            title={props.title ? props.title : <>Apólices<br></br>em Risco</>}
            {...props}
        />
    );
}
