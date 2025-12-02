import PaymentsLayout from "@/Layouts/PaymentsLayout";
import PaymentsConsultant from "@/Components/Payments/Consultant";

export default function PaymentsConsultorScreen({ auth, role, reference, resultados }) {
    return (
        <PaymentsLayout auth={auth} news={true}>
            <PaymentsConsultant resultados={resultados} />
        </PaymentsLayout>
    );
}
