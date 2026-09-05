import { 
    AcademicHatIcon, 
    PersonIcon, 
    CalendarIcon, 
    DocumentsIcon,
    DashboardIcon,
    HandPointIcon,
    BooksIcon
} from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import PostTrainingFollowupCard from "../ResponsibilityCards/PostTrainingFollowup";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";
import CreditSimulatorCard from "../ResponsibilityCards/CreditSimulator";

export default function AcademyDirectorResponsibilities() {
    return (
        <div className="flex flex-wrap justify-center gap-4 sm:gap-6 md:gap-8 px-4">
            {<ResponsibilityCard
                title="Dashboard"
                Icon={DashboardIcon}
                onClick={route("academy.dashboard")}
            />}
            <AcademyCandidatesCard onClick={route("academy.candidates.index")} />
            <ResponsibilityCard
                title="Turmas"
                Icon={PersonIcon}
                onClick={route("academy.classes.index")}
            />
            <ResponsibilityCard
                title="Formandos"
                Icon={HandPointIcon}
                onClick={route("academy.trainees.index")}
            />
            <ResponsibilityCard
                title="Testes de Avaliação"
                Icon={BooksIcon}
                onClick={route("academy.quizzes.index")}
            />
            <ResponsibilityCard
                title="Documentos"
                Icon={DocumentsIcon}
                onClick={route("academy.documents.index")}
            />
            <ResponsibilityCard
                title="Calendário"
                Icon={CalendarIcon}
                onClick={route("academy.schedule.index")}
            />
            <ResponsibilityCard
                title="Módulos"
                Icon={AcademicHatIcon}
                onClick={route("academy.modules.index")}
            />
            <ResponsibilityCard
                title="Perguntas dos Formandos"
                Icon={BooksIcon}
                onClick={route("academy.trainer.questions")}
            />
            <PostTrainingFollowupCard />
            <CreditSimulatorCard />
        </div>
    );
}
