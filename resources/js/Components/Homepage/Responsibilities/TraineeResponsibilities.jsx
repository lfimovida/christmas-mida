import {
    CalendarIcon,
    DocumentsIcon,
    BooksIcon,
    PersonIcon
} from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import SimulateCard from "../ResponsibilityCards/Simulate";
import OrganizationalChartCard from "../ResponsibilityCards/OrganizationalChart";

/**
 * Área do Formando (XD "Formando - Homepage" → "NAVEGA AQUI"): O Meu
 * Progresso, A Minha Formação (vídeos), Os Meus Testes, Documentos +
 * O Meu Calendário. A antiga página "Os Meus Módulos" foi absorvida pela
 * página da Formação (player com Conteúdo da Formação).
 */
export default function TraineeResponsibilities() {
    return (
        <div className="flex flex-wrap justify-center gap-4 sm:gap-6 md:gap-8 px-4">
            <ResponsibilityCard
                title="O Meu Progresso"
                Icon={PersonIcon}
                onClick={route("academy.trainee.progress")}
                invertColors
            />
            <ResponsibilityCard
                title="A Minha Formação"
                Icon={BooksIcon}
                onClick={route("academy.trainee.formacao")}
                invertColors
            />
            <ResponsibilityCard
                title="Os Meus Testes"
                Icon={BooksIcon}
                onClick={route("academy.trainee.quizzes")}
                invertColors
            />
            <ResponsibilityCard
                title="Documentos"
                Icon={DocumentsIcon}
                onClick={route("academy.trainee.documents")}
                invertColors
            />
            <ResponsibilityCard
                title="O Meu Calendário"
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
            <SimulateCard invertColors />
            {/* LF-100195 — guarda-se sozinho (routeAccess.organograma). */}
            <OrganizationalChartCard invertColors />
        </div>
    );
}
