import ComissoesLayout from "@/Layouts/ComissoesLayout";
import ComissaoLast from "@/Components/Comissoes/ComissaoLast";

export default function Last({ auth, role, reference, resultados }) {
    return (
        <ComissoesLayout auth={auth} news={true}>
            <ComissaoLast />
        </ComissoesLayout>
    );
}
