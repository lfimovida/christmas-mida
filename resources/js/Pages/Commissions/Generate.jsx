import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import React from "react";
import TitleInput from "@/Components/TitleInput";
import PrimaryButton from "@/Components/PrimaryButton";
import CheckboxInput from "@/Components/CheckboxInput";
import { FiUploadCloud } from "react-icons/fi";
import { useForm } from "@inertiajs/react";
import DatePicker from "react-datepicker";
import { registerLocale } from "react-datepicker";
import { pt } from "date-fns/locale";
import "react-datepicker/dist/react-datepicker.css";
import styled from "styled-components";
import { handleToast } from "@/Components/toast";
import { useEffect, useState } from "react";

// Register Portuguese Locale
registerLocale("pt", pt);

// Styled DatePicker with larger first letter
const StyledDatePicker = styled(DatePicker)`
  text-transform: capitalize; /* Ensure first letter is uppercase */
  font-size: 14px; /* Normal text size */

  &::first-letter {
    font-size: 1.5em; /* Larger first letter */
    font-weight: bold;
    color: #007bff; /* Optional: Make it blue */
  }
`;

export default function GenerateCommissions({ auth }) {
    const currentDate = new Date();
    const [skipFile, setSkipFile] = useState(false);

    const { data, setData, post, processing } = useForm({
        file: null,
        skipFile: false,
        month: currentDate, // Default to current month
        year: currentDate, // Default to current year
    }, {
        onSuccess: (page) => {
            handleToast({
                message: 'Comissões geradas com sucesso!',
                type: 'success',
                description: 'As comissões foram calculadas e guardadas na base de dados.'
            });
        },
        onError: (errors) => {
            handleToast({
                message: 'Erro ao gerar comissões',
                type: 'error',
                description: 'Ocorreu um erro durante o processamento. Tente novamente.'
            });
        }
    });

    const handleFileChange = (event) => {
        const file = event.target.files[0];
        if (file) {
            setData("file", file);
        }
    };

    const handleCheckboxChange = (event) => {
        const isChecked = event.target.checked;
        console.log("Checkbox changed:", isChecked);
        
        setSkipFile(isChecked);
        if (isChecked) {
            setData("file", null);
        }
    };



    const handleSubmit = async (event) => {
        event.preventDefault();
        console.log("Form submit triggered!");
        
        // Convert dates to integers immediately
        const monthValue = data.month ? data.month.getMonth() + 1 : new Date().getMonth() + 1;
        const yearValue = data.year ? data.year.getFullYear() : new Date().getFullYear();
        
        console.log("Month value:", data.month);
        console.log("Year value:", data.year);
        console.log("Converted month:", monthValue);
        console.log("Converted year:", yearValue);
        console.log("SkipFile value:", skipFile);
        
        // Prepare the form data manually
        const formData = new FormData();
        formData.append('month', parseInt(monthValue));
        formData.append('year', parseInt(yearValue));
        formData.append('skipFile', skipFile);
        
        if (!skipFile && data.file) {
            formData.append('file', data.file);
        }
        
        console.log("Form data prepared:", {
            month: parseInt(monthValue),
            year: parseInt(yearValue),
            skipFile: skipFile,
            file: skipFile ? null : data.file
        });
        
        try {
            console.log("Sending request to:", route("commissions.generate-post"));
            
            const response = await fetch(route("commissions.generate-post"), {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                },
                body: formData
            });
            
            if (response.ok) {
                console.log("Request successful");
                handleToast({
                    message: 'Comissões geradas com sucesso!',
                    type: 'success',
                    description: 'As comissões foram calculadas e guardadas na base de dados.'
                });
            } else {
                const errorData = await response.json();
                console.log("Request failed", errorData);
                handleToast({
                    message: 'Erro ao gerar comissões',
                    type: 'error',
                    description: 'Ocorreu um erro durante o processamento. Tente novamente.'
                });
            }
        } catch (error) {
            console.log("Request error", error);
            handleToast({
                message: 'Erro ao gerar comissões',
                type: 'error',
                description: 'Ocorreu um erro durante o processamento. Tente novamente.'
            });
        }
    };

    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Comissões"
            title="Gerar comissões"
        >
            <form
                onSubmit={handleSubmit}
                className="mt-10 py-12 px-20 bg-white rounded-3xl rounded-tr-none"
            >
                <div className="flex flex-col space-y-8">
                    {/* File Upload */}
                    <div className="flex flex-col space-y-2">
                        <TitleInput title="Importar ficheiro de cancelados" />
                        <div>
                            <input
                                type="file"
                                id="fileInput"
                                className="hidden"
                                onChange={handleFileChange}
                                disabled={skipFile}
                            />

                            <label
                                htmlFor="fileInput"
                                className={`flex flex-col space-y-2 cursor-pointer ${skipFile ? "opacity-50 cursor-not-allowed" : ""
                                    }`}
                            >
                                <div className="flex items-center space-x-2">
                                    <FiUploadCloud size={40} className="text-lf-blue" />
                                    {data.file && (
                                        <p className="text-sm text-gray-700">
                                            {data.file.name}
                                        </p>
                                    )}
                                </div>
                                <span className="text-lf-blue">Upload</span>
                            </label>
                        </div>

                        {/* Checkbox */}
                        <div className="inline-flex items-center space-x-2">
                            <input
                                type="checkbox"
                                id="skipFile"
                                checked={skipFile}
                                onChange={handleCheckboxChange}
                                className="w-4 h-4 text-lf-blue bg-gray-100 border-gray-300 rounded focus:ring-lf-blue focus:ring-2"
                            />
                            <label htmlFor="skipFile" className="text-sm font-medium text-gray-700 cursor-pointer">
                                Sem ficheiro de cancelados
                            </label>
                        </div>
                    </div>

                    {/* Month & Year Selectors with Larger First Letter */}
                    <div className="flex flex-col space-y-2">
                        <TitleInput title="Data para gerar as comissões" />

                        {/* Row Layout with Compact Spacing */}
                        <div className="flex items-end gap-6">
                            {/* Month Selector */}
                            <div className="flex flex-col">
                                <label className="font-medium text-lf-blue text-sm">Mês</label>
                                <StyledDatePicker
                                    selected={data.month}
                                    onChange={(date) => setData("month", date)}
                                    dateFormat="MMMM" // Show full month name
                                    showMonthYearPicker
                                    locale="pt" // Portuguese language
                                    className="border p-2 rounded-md text-black text-sm w-28 focus:border-lf-blue"
                                />
                            </div>

                            {/* Year Selector */}
                            <div className="flex flex-col">
                                <label className="font-medium text-lf-blue text-sm">Ano</label>
                                <DatePicker
                                    selected={data.year}
                                    onChange={(date) => setData("year", date)}
                                    dateFormat="yyyy" // Year format
                                    showYearPicker
                                    locale="pt"
                                    className="border p-2 rounded-md text-sm w-20 focus:border-lf-blue"
                                />
                            </div>
                        </div>
                    </div>

                    {/* Submit Button */}
                    <div className="flex justify-end">
                        <PrimaryButton type="submit" disabled={processing}>
                            {processing ? "Gerando..." : "Gerar comissões"}
                        </PrimaryButton>
                    </div>
                </div>
            </form>
        </GenericResponsibilityLayout>
    );
}
