import GenericResponsibilityLayout from "./GenericResponsibilityLayout";

export default function DashboardLayout({ auth, children, news = true }) {
    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Dashboard"
            title="Dashboard"
            news={news}
        >
            {children}
        </GenericResponsibilityLayout>
    );
}
