import { usePage } from "@inertiajs/react";
import NavButton from "@/Components/Dashboard/NavButton";

/**
 * O separador «Cobranças», com a única condição que ele tem.
 *
 * `DashboardController::charges()` começa por `abort_unless($user->can_access_insurance, 404)`
 * — a cobrança é dado de seguros, por isso uma conta só de crédito não lá
 * chega. O botão tem de desaparecer para essas contas: um atalho que aterra
 * num erro lê-se como a página estar avariada, não como uma recusa.
 *
 * Vive num componente próprio e não numa condição repetida em cada painel
 * porque o botão é desenhado em **seis** sítios (Consultor, Diretor de Equipa,
 * DDJ, Coordenadora Administrativa, Financeira e CEO) e a condição só estava
 * em um deles — e logo no único que, na prática, nunca precisa dela: as contas
 * sem `can_access_insurance` que existem são `CreditTeamManager`, um papel que
 * o `Pages/Dashboard/Index.jsx` não enumera e que por isso cai no painel de
 * **Consultor**. Quem precisa da guarda não é um papel, é o painel que calha
 * a essa pessoa — daí o teste em tests/js verificar painel a painel e não por
 * nome de papel.
 *
 * `!== false` e não `=== true`: a coluna tem `true` por defeito e uma página
 * que não partilhe o utilizador dá `undefined`; nesse caso mostra-se o botão,
 * como sempre se mostrou. Só um `false` explícito o esconde.
 */
export default function ChargesNavButton({ active = false, label = "Cobranças" }) {
    const user = usePage().props?.auth?.user;

    if (user && user.can_access_insurance === false) {
        return null;
    }

    return <NavButton label={label} path="dashboard.charges" active={active} />;
}
