import GenericResponsibilityLayout from "./GenericResponsibilityLayout";

export default function DashboardLayout({ auth, children }) {
    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Dashboard"
            title="Dashboard"
        >
            {children}
        </GenericResponsibilityLayout>
    );
}
