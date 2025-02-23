import GenericResponsibilityLayout from "./GenericResponsibilityLayout";

export default function ComissoesLayout({ auth, children, news = true }) {
    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Comissões" 
            news={news}
        >
            {children}
        </GenericResponsibilityLayout>
    );
}
