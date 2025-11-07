import { IoIosCheckmarkCircle } from "react-icons/io";
import PolicyStatusCounter from "@/Components/Dashboard/PolicyStatusCounter";
PolicyStatusCounter;
import { MdCancel } from "react-icons/md";
import { TbClockHour9Filled } from "react-icons/tb";

export default function PoliciesStatusCounter({}) {
    return (
        <div className="grid grid-cols-2 sm:grid-cols-4 gap-4 sm:gap-5 lg:gap-x-5">
            <PolicyStatusCounter
                status="Aprovadas"
                numberOfPolicies={8}
                plusHyperLinkRoute={route("policies")}
                Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
            />
            <PolicyStatusCounter
                status="Negadas"
                numberOfPolicies={0}
                plusHyperLinkRoute={route("policies")}
                Icon={<MdCancel size="20" color="#FF0000" />}
            />
            <PolicyStatusCounter
                status="Pendentes"
                numberOfPolicies={12}
                plusHyperLinkRoute={route("policies")}
                Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
            />
            <PolicyStatusCounter
                status="Canceladas"
                numberOfPolicies={0}
                plusHyperLinkRoute={route("policies")}
                Icon={<MdCancel size="20" color="#FF0000" />}
            />
        </div>
    );
}
