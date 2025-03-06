import GenericResponsibilityLayout from "./GenericResponsibilityLayout";

export default function AnalisePerformanceLayout({ auth, children, news = true }) {
    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Performance"
            title="Performance"
            subtitle="Indica os teus objetivos para este mês"
            news={news}
        >
            {children}
        </GenericResponsibilityLayout>
    );
}
