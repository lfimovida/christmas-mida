import { 
    DashboardIcon,
    PersonIcon, 
    BooksIcon,
    HandPointIcon,
    CalendarIcon,
    DocumentsIcon
} from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { isGodMode } from "@/Utils/featureFlags";

export default function TrainerResponsibilities() {
    return (
        <div className="flex flex-wrap justify-center gap-4 sm:gap-6 md:gap-8 px-4">
            {isGodMode() && <ResponsibilityCard
                title="Dashboard"
                Icon={DashboardIcon}
                onClick={route("academy.trainer.dashboard")}
            />}
            <ResponsibilityCard
                title="Turmas"
                Icon={PersonIcon}
                onClick={route("academy.trainer.classes.index")}
            />
            <ResponsibilityCard
                title="Formandos"
                Icon={HandPointIcon}
                onClick={route("academy.trainer.trainees.index")}
            />
            <ResponsibilityCard
                title="Testes de Avaliação"
                Icon={BooksIcon}
                onClick={route("academy.trainer.quizzes.index")}
            />
            <ResponsibilityCard
                title="Calendário"
                Icon={CalendarIcon}
                onClick={route("academy.trainer.schedule.index")}
            />
            <ResponsibilityCard
                title="Documentos"
                Icon={DocumentsIcon}
                onClick={route("academy.trainer.documents.index")}
            />
        </div>
    );
}

