import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import React from "react";
import TitleInput from "@/Components/TitleInput";
import PrimaryButton from "@/Components/PrimaryButton";
import Checkbox from "@/Components/Checkbox";
import { FiUploadCloud } from "react-icons/fi";
import { useForm } from "@inertiajs/react";
import DatePicker from "react-datepicker";
import { registerLocale } from "react-datepicker";
import { pt } from "date-fns/locale";
import "react-datepicker/dist/react-datepicker.css";
import styled from "styled-components";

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

    const { data, setData, post, processing } = useForm({
        file: null,
        skipFile: false,
        month: currentDate, // Default to current month
        year: currentDate, // Default to current year
    });

    const handleFileChange = (event) => {
        const file = event.target.files[0];
        if (file) {
            setData("file", file);
        }
    };

    const handleCheckboxChange = (event) => {
        setData("skipFile", event.target.checked);
        if (event.target.checked) {
            setData("file", null);
        }
    };

    const handleSubmit = (event) => {
        event.preventDefault();
        post(route("commissions.generate-post"));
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
                                disabled={data.skipFile}
                            />

                            <label
                                htmlFor="fileInput"
                                className={`flex flex-col space-y-2 cursor-pointer ${
                                    data.skipFile ? "opacity-50 cursor-not-allowed" : ""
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
                            <Checkbox
                                checked={data.skipFile}
                                onChange={handleCheckboxChange}
                                className="bg-gray-100 p-3 checked:bg-lf-blue"
                            />
                            <span>Sem ficheiro de cancelados</span>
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
