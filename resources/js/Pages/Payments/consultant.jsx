import PaymentsLayout from "@/Layouts/PaymentsLayout";
import PaymentsConsultant from "@/Components/Payments/Consultant";

export default function PaymentsConsultorScreen({ auth, role, reference, resultados }) {
    // Ensure resultados has the expected structure
    const safeResultados = resultados || { groups: {} };
    
    // Ensure auth is available (should be from shared props, but add safety check)
    const safeAuth = auth || { user: null };
    
    return (
        <PaymentsLayout auth={safeAuth} news={true}>
            <PaymentsConsultant resultados={safeResultados} />
        </PaymentsLayout>
    );
}
