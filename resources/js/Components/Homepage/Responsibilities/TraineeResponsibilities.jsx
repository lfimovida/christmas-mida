import {
    CalendarIcon,
    DocumentsIcon,
    BooksIcon,
    PersonIcon
} from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import CreditSimulatorCard from "../ResponsibilityCards/CreditSimulator";

export default function TraineeResponsibilities() {
    return (
        <div className="flex flex-wrap justify-center gap-4 sm:gap-6 md:gap-8 px-4">
            <ResponsibilityCard
                title="Os Meus Módulos"
                Icon={BooksIcon}
                onClick={route("academy.trainee.modules")}
                invertColors
            />
            <ResponsibilityCard
                title="Meu Progresso"
                Icon={PersonIcon}
                onClick={route("academy.trainee.progress")}
                invertColors
            />
            <ResponsibilityCard
                title="Meus Testes de Avaliação"
                Icon={BooksIcon}
                onClick={route("academy.trainee.quizzes")}
                invertColors
            />
            <ResponsibilityCard
                title="Meus Documentos"
                Icon={DocumentsIcon}
                onClick={route("academy.trainee.documents")}
                invertColors
            />
            <ResponsibilityCard
                title="Meu Calendário"
                Icon={CalendarIcon}
                onClick={route("academy.trainee.schedule")}
                invertColors
            />
            <ResponsibilityCard
                title="O Meu Contrato"
                Icon={DocumentsIcon}
                onClick={route("academy.trainee.contract")}
                invertColors
            />
            <CreditSimulatorCard invertColors />
        </div>
    );
}

