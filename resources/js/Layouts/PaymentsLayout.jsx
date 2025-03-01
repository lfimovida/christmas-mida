import GenericResponsibilityLayout from "./GenericResponsibilityLayout";

export default function PaymentsLayout({ auth, children, news = true }) {
    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Pagamentos" 
            news={news}
        >
            {children}
        </GenericResponsibilityLayout>
    );
}
