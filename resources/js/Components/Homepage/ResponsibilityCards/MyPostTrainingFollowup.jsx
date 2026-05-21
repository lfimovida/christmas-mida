import { PostTrainingFollowupIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function MyPostTrainingFollowupCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={PostTrainingFollowupIcon}
            title="O Meu Acompanhamento Pós-Formação"
            onClick={route("my-post-training-followup.index")}
            {...props}
        />
    );
}

