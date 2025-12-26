import { 
    CalendarIcon, 
    DocumentsIcon,
    BooksIcon,
    PersonIcon
} from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import MyPostTrainingFollowupCard from "../ResponsibilityCards/MyPostTrainingFollowup";

export default function TraineeResponsibilities() {
    return (
        <div className="flex flex-wrap justify-center gap-4 sm:gap-6 md:gap-8 px-4">
            <ResponsibilityCard
                title="Meu Progresso"
                Icon={PersonIcon}
                onClick={route("academy.trainee.progress")}
            />
            <ResponsibilityCard
                title="Meus Testes de Avaliação"
                Icon={BooksIcon}
                onClick={route("academy.trainee.quizzes")}
            />
            <ResponsibilityCard
                title="Meus Documentos"
                Icon={DocumentsIcon}
                onClick={route("academy.trainee.documents")}
            />
            <ResponsibilityCard
                title="Meu Calendário"
                Icon={CalendarIcon}
                onClick={route("academy.trainee.schedule")}
            />
            <MyPostTrainingFollowupCard />
        </div>
    );
}

