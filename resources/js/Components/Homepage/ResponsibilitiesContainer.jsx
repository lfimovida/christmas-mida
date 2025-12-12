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

export default function ResponsibilitiesContainer({ disableFinancial, user, userRole }) {
    const [areaToShow, setAreaToShow] = useState("");

    const onButtonClicked = (event) => {
        const currentText = event.target.innerText;

        if (areaToShow == currentText) setAreaToShow("");
        else setAreaToShow(currentText);
    };

    const checkIfVisible = (title) => {
        return areaToShow == title.toUpperCase();
    };

    return (
        <div className="flex flex-col items-center gap-4 sm:gap-6 w-full px-4 sm:px-0">
            <ResponsibilityButton
                title="Área Administrativa"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={AdministrationResponsibilities}
                user={user}
            />

            <ResponsibilityButton
                title="Área Comercial"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={CommercialResponsibilities}
                user={user}
                userRole={userRole}
            />

            <ResponsibilityButton
                title="Área da Academia"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={AcademicResponsibilities}
                user={user}
            />

            <ResponsibilityButton
                title="Área de Marketing"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={MarketingResponsibilities}
                user={user}
            />

            <ResponsibilityButton
                title="Gestão de Crédito"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={CreditManagementResponsibilities}
                user={user}
            />

            <ResponsibilityButton
                title="Gestão Imobiliário"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={RealEstateResponsibilities}
                user={user}
            />

            {disableFinancial ?? (
                <ResponsibilityButton
                    title="Gestão Financeira"
                    onButtonClicked={onButtonClicked}
                    checkIfVisible={checkIfVisible}
                    Responsibility={FinancialResponsibilities}
                    user={user}
                />
            )}

            <ResponsibilityButton
                title="Geral"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={GeneralResponsibilities}
                user={user}
            />
        </div>
    );
}
