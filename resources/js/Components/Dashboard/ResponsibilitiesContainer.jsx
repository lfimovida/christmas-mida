import { useState } from "react";

import AdministrationResponsibilities from "@/Components/Dashboard/AdministrationResponsibilities";
import CommercialResponsibilities from "@/Components/Dashboard/CommercialResponsibilities";
import AcademicResponsibilities from "@/Components/Dashboard/AcademicResponsibilities";
import MarketingResponsibilities from "@/Components/Dashboard/MarketingResponsibilities";
import CreditManagementResponsibilities from "@/Components/Dashboard/CreditManagementResponsibilities";
import FinancialResponsibilities from "@/Components/Dashboard/FinancialResponsibilities";
import GeneralResponsibilities from "@/Components/Dashboard/GeneralResponsibilities";
import ResponsibilityButton from "./ResponsibilityButton";

export default function ResponsibilitiesContainer({}) {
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
            />

            <ResponsibilityButton
                title="Área Comercial"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={CommercialResponsibilities}
            />

            <ResponsibilityButton
                title="Área da Academia"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={AcademicResponsibilities}
            />

            <ResponsibilityButton
                title="Área de Marketing"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={MarketingResponsibilities}
            />

            <ResponsibilityButton
                title="Gestão de Crédito"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={CreditManagementResponsibilities}
            />

            <ResponsibilityButton
                title="Gestão Financeira"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={FinancialResponsibilities}
            />

            <ResponsibilityButton
                title="Geral"
                onButtonClicked={onButtonClicked}
                checkIfVisible={checkIfVisible}
                Responsibility={GeneralResponsibilities}
            />
        </>
    );
}
