import GenericResponsibilityLayout from "./GenericResponsibilityLayout";

export default function ComissoesLayout({ auth, children, news = true, documentTitle }) {
    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Comissões"
            documentTitle={documentTitle}
            news={news}
        >
            {children}
        </GenericResponsibilityLayout>
    );
}
