import ComissoesLayout from "@/Layouts/ComissoesLayout";
import ComissaoMonth from "@/Components/Comissoes/ComissaoMonth";

export default function ComissoesConsultor({ auth, role, reference, resultados }) {
    return (
        <ComissoesLayout auth={auth} news={true}>
            <ComissaoMonth />
        </ComissoesLayout>
    );
}
