import PaymentsInternal from "@/Components/Payments/Internal";
import PaymentsLayout from "@/Layouts/PaymentsLayout";

export default function PaymentsInternalScreen({ auth, role, reference, resultados }) {
    return (
        <PaymentsLayout auth={auth} news={true}>
            <PaymentsInternal resultados={resultados} />
        </PaymentsLayout>
    );
}
