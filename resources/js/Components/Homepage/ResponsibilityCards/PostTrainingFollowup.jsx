import { PostTrainingFollowupIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function PostTrainingFollowupCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={PostTrainingFollowupIcon}
            title="Acompanhamento Pós-Formação"
            onClick={route("post-training-followup.index")}
            {...props}
        />
    );
}

