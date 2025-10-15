import { useState } from "react";

import AdministrationResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/AdministrationResponsibilities";
import CommercialResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/CommercialResponsibilities";
import AcademicResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/AcademicResponsibilities";
import MarketingResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/MarketingResponsibilities";
import CreditManagementResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/CreditManagementResponsibilities";
import FinancialResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/FinancialResponsibilities";
import GeneralResponsibilities from "@/Components/Homepage/Responsibilities/TopLevel/GeneralResponsibilities";
import ResponsibilityButton from "./ResponsibilityButton";

export default function ResponsibilitiesContainer({ disableFinancial, userRole }) {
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
        <>
            <ResponsibilityButton
                title="Área Administrativa"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={AdministrationResponsibilities}
                userRole={userRole}
            />

            <ResponsibilityButton
                title="Área Comercial"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={CommercialResponsibilities}
                userRole={userRole}
            />

            <ResponsibilityButton
                title="Área da Academia"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={AcademicResponsibilities}
                userRole={userRole}
            />

            <ResponsibilityButton
                title="Área de Marketing"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={MarketingResponsibilities}
                userRole={userRole}
            />

            <ResponsibilityButton
                title="Gestão de Crédito"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={CreditManagementResponsibilities}
                userRole={userRole}
            />

            {disableFinancial ?? (
                <ResponsibilityButton
                    title="Gestão Financeira"
                    onButtonClicked={onButtonClicked}
                    checkIfVisible={checkIfVisible}
                    Responsibility={FinancialResponsibilities}
                    userRole={userRole}
                />
            )}

            <ResponsibilityButton
                title="Geral"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={GeneralResponsibilities}
                userRole={userRole}
            />
        </>
    );
}
