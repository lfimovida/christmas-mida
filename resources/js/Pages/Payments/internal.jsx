import PaymentsInternal from "@/Components/Payments/Internal";
import PaymentsLayout from "@/Layouts/PaymentsLayout";

export default function PaymentsInternalScreen({ auth, role, reference, internos }) {    return (
        <PaymentsLayout auth={auth} news={true}>
            <PaymentsInternal internos={internos || []} />
        </PaymentsLayout>
    );
}
