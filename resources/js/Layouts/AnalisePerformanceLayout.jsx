import GenericResponsibilityLayout from "./GenericResponsibilityLayout";

export default function AnalisePerformanceLayout({ auth, children, news = true }) {
    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Performance"
            title="Performance"
            news={news}
        >
            {children}
        </GenericResponsibilityLayout>
    );
}
