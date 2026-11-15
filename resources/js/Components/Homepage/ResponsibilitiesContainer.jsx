import { useState } from "react";

import AdministrationResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/AdministrationResponsibilities";
import CommercialResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/CommercialResponsibilities";
import AcademicResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/AcademicResponsibilities";
import MarketingResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/MarketingResponsibilities";
import CreditManagementResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/CreditManagementResponsibilities";
import FinancialResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/FinancialResponsibilities";
import RealEstateResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/RealEstateResponsibilities";
import GeneralResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/GeneralResponsibilities";
import ResponsibilityButton from "./ResponsibilityButton";
import { useRouteAccess } from "@/Utils/routeAccess";

export default function ResponsibilitiesContainer({ disableFinancial, user, userRole }) {
    // Set default expanded section for AdministrativeCoordinator
    const getDefaultArea = () => {
        if (userRole === 'AdministrativeCoordinator') {
            return 'ÁREA ADMINISTRATIVA';
        }
        return "";
    };

    const [areaToShow, setAreaToShow] = useState(getDefaultArea());

    // LF-100338 — a «Gestão Imobiliário» só tem os três cartões do imobiliário;
    // quando a rota de nenhum deles deixa entrar, a área ficava um botão que
    // abre vazio. Lê a mesma entrada de `routeAccess` que os três cartões.
    // LF-1166 — the area also holds «Processos de Imobiliário», which roles
    // without housing management can open (e.g. the Diretora Financeira).
    const canOpenRealEstateProcesses = useRouteAccess("realEstateProcesses");
    const hasRealEstateCards = useRouteAccess("housingManagement") || canOpenRealEstateProcesses;

    const onButtonClicked = (event) => {
        const currentText = event.target.innerText;

        if (areaToShow == currentText) setAreaToShow("");
        else setAreaToShow(currentText);
    };

    const checkIfVisible = (title) => {
        return areaToShow == title.toUpperCase();
    };

    // For AdministrativeCoordinator, only show "Área Administrativa" and "Geral"
    // For Coordinator and NationalCoordinator, hide "Gestão Financeira"
    // NationalCoordinator also has no "Área Administrativa", "Área de Marketing"
    // or "Geral" — their pages refuse the role too (NationalCoordinatorBlockedRoutes)
    const shouldShowSection = (sectionName) => {
        if (userRole === 'AdministrativeCoordinator') {
            return sectionName === 'Área Administrativa' || sectionName === 'Geral';
        }
        if (userRole === 'NationalCoordinator') {
            return !['Gestão Financeira', 'Área Administrativa', 'Área de Marketing', 'Geral'].includes(sectionName);
        }
        if (userRole === 'Coordinator') {
            return sectionName !== 'Gestão Financeira';
        }
        // For CEO and others, show all sections
        return true;
    };

    return (
        <div data-tour="homepage-areas" className="flex flex-col items-center gap-4 sm:gap-6 w-full px-4 sm:px-0">
            {shouldShowSection('Área Administrativa') && (
                <ResponsibilityButton
                    title="Área Administrativa"
                    onButtonClicked={onButtonClicked}
                    checkIfVisible={checkIfVisible}
                    Responsibility={AdministrationResponsibilities}
                    user={user}
                    userRole={userRole}
                />
            )}

            {shouldShowSection('Área Comercial') && (
                <ResponsibilityButton
                    title="Área Comercial"
                    onButtonClicked={onButtonClicked}
                    checkIfVisible={checkIfVisible}
                    Responsibility={CommercialResponsibilities}
                    user={user}
                    userRole={userRole}
                />
            )}

            {shouldShowSection('Área da Academia') && (
                <ResponsibilityButton
                    title="Área da Academia"
                    onButtonClicked={onButtonClicked}
                    checkIfVisible={checkIfVisible}
                    Responsibility={AcademicResponsibilities}
                    user={user}
                />
            )}

            {shouldShowSection('Área de Marketing') && (
                <ResponsibilityButton
                    title="Área de Marketing"
                    onButtonClicked={onButtonClicked}
                    checkIfVisible={checkIfVisible}
                    Responsibility={MarketingResponsibilities}
                    user={user}
                />
            )}

            {shouldShowSection('Gestão de Crédito') && (
                <ResponsibilityButton
                    title="Gestão de Crédito"
                    onButtonClicked={onButtonClicked}
                    checkIfVisible={checkIfVisible}
                    Responsibility={CreditManagementResponsibilities}
                    user={user}
                />
            )}

            {shouldShowSection('Gestão Imobiliário') && hasRealEstateCards && (
                <ResponsibilityButton
                    title="Gestão Imobiliário"
                    onButtonClicked={onButtonClicked}
                    checkIfVisible={checkIfVisible}
                    Responsibility={RealEstateResponsibilities}
                    user={user}
                />
            )}

            {shouldShowSection('Gestão Financeira') && (disableFinancial ?? (
                <ResponsibilityButton
                    title="Gestão Financeira"
                    onButtonClicked={onButtonClicked}
                    checkIfVisible={checkIfVisible}
                    Responsibility={FinancialResponsibilities}
                    user={user}
                    userRole={userRole}
                />
            ))}

            {shouldShowSection('Geral') && (
                <ResponsibilityButton
                    title="Geral"
                    onButtonClicked={onButtonClicked}
                    checkIfVisible={checkIfVisible}
                    Responsibility={GeneralResponsibilities}
                    user={user}
                />
            )}
        </div>
    );
}
