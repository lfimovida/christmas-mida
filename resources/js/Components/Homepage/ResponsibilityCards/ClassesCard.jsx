import { PeopleIcon } from "@/Components/Icons";
import ResponsibilityCard from "@/Components/Homepage/ResponsibilityCard";

export default function ClassesCard({ ...props }) {
    return <ResponsibilityCard title="Turmas" Icon={PeopleIcon} {...props} />;
}
