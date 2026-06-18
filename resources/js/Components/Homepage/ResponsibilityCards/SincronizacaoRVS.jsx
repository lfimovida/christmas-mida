import { FiRefreshCw } from "react-icons/fi";
import ResponsibilityCard from "../ResponsibilityCard";

export default function SincronizacaoRVSCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={FiRefreshCw}
            onClick={route("rvs.sync")}
            title={props.title ? props.title : "Sincronização RVS"}
            {...props}
        />
    );
}
