import { Link } from "@inertiajs/react";
import { FaUser } from "react-icons/fa";

/**
 * Ícone de «Iniciar sessão» do cabeçalho público (LF-100369 C3/E4).
 *
 * Era um link só com o ícone: sem nome acessível e com 24×24 no telemóvel.
 * O padding dá 44×44 de alvo e a margem negativa devolve o espaço, para o
 * cabeçalho não mudar de desenho.
 */
export default function LoginIconLink({
    iconClassName = "w-6 h-6 sm:w-[30px] sm:h-[30px] text-white",
}) {
    return (
        <Link
            href={route("login")}
            aria-label="Iniciar sessão"
            title="Iniciar sessão"
            className="inline-flex items-center justify-center p-2.5 -m-2.5 rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
        >
            <FaUser className={iconClassName} aria-hidden="true" />
        </Link>
    );
}
