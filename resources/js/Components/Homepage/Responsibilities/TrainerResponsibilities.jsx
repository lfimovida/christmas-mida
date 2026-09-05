import {
    DashboardIcon,
    PersonIcon,
    BooksIcon,
    HandPointIcon,
    CalendarIcon,
    DocumentsIcon
} from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import ModulesCard from "../ResponsibilityCards/Modules";
import CreditSimulatorCard from "../ResponsibilityCards/CreditSimulator";

export default function TrainerResponsibilities() {
    return (
        <div className="flex flex-wrap justify-center gap-4 sm:gap-6 md:gap-8 px-4">
            {<ResponsibilityCard
                title="Dashboard"
                Icon={DashboardIcon}
                onClick={route("academy.trainer.dashboard")}
                invertColors
            />}
            <ResponsibilityCard
                title="Turmas"
                Icon={PersonIcon}
                onClick={route("academy.trainer.classes.index")}
                invertColors
            />
            <ResponsibilityCard
                title="Formandos"
                Icon={HandPointIcon}
                onClick={route("academy.trainer.trainees.index")}
                invertColors
            />
            <ResponsibilityCard
                title="Testes de Avaliação"
                Icon={BooksIcon}
                onClick={route("academy.trainer.quizzes.index")}
                invertColors
            />
            <ResponsibilityCard
                title="Perguntas dos Formandos"
                Icon={BooksIcon}
                onClick={route("academy.trainer.questions")}
                invertColors
            />
            <ResponsibilityCard
                title="Calendário"
                Icon={CalendarIcon}
                onClick={route("academy.trainer.schedule.index")}
                invertColors
            />
            <ResponsibilityCard
                title="Documentos"
                Icon={DocumentsIcon}
                onClick={route("academy.trainer.documents.index")}
                invertColors
            />
            <ModulesCard onClick={route("academy.trainer.modules.index")} invertColors />
            <CreditSimulatorCard invertColors />
        </div>
    );
}

