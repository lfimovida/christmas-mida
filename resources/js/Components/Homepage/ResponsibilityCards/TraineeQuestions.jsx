import { BooksIcon } from "@/Components/Icons";
import ResponsibilityCard from "@/Components/Homepage/ResponsibilityCard";

export default function TraineeQuestionsCard({ ...props }) {
    return (
        <ResponsibilityCard
            title="Perguntas dos Formandos"
            Icon={BooksIcon}
            onClick={route("academy.trainer.questions")}
            {...props}
        />
    );
}
