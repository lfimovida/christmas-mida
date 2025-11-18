import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router } from "@inertiajs/react";
import { PersonIcon } from "@/Components/Icons";
import { useState, useCallback } from "react";
import { FaCheck, FaBars, FaFile, FaPlus, FaSpinner, FaArrowLeft } from "react-icons/fa";
import ProcessManagementSideMenu from "@/Components/ProcessManagement/ProcessManagementSideMenu";
import { useSimulationMapPdfGenerator } from "@/Components/ProcessManagement/SimulationMapPdfGenerator";

// Contact Card Component
function ContactCard({ title, name, phone, email }) {
    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below w-full lg:w-auto lg:min-w-[200px] xl:min-w-[240px]">
            <h3 className="text-neutral-800 font-extrabold text-sm sm:text-base mb-4">{title}</h3>
            <div className="flex items-start gap-3">
                <div className="bg-lf-orange rounded-full w-10 h-10 sm:w-12 sm:h-12 flex items-center justify-center flex-shrink-0">
                    <PersonIcon className="w-6 h-6 text-white" />
                </div>
                <div className="flex flex-col gap-1">
                    <p className="text-black font-medium text-sm sm:text-base">{name}</p>
                    <p className="text-gray-600 text-xs sm:text-sm">{phone}</p>
                    <p className="text-gray-600 text-xs sm:text-sm">{email}</p>
                </div>
            </div>
        </div>
    );
}

// Pending Side Card Component
function PendingSideCard({ pendingSide, onSideChange }) {
    const sides = [
        { id: "client", label: "Cliente", icon: PersonIcon },
        { id: "bank", label: "Banco", icon: PersonIcon },
        { id: "c", label: "C", icon: PersonIcon },
    ];

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below w-full h-full flex flex-col">
            <h3 className="text-neutral-800 font-extrabold text-base sm:text-lg mb-6">
                De que lado estão as pendências?
            </h3>
            <div className="flex flex-col items-center flex-1">
                <div
                    className="bg-lf-orange rounded-full w-24 h-24 sm:w-28 sm:h-28 md:w-32 md:h-32 flex items-center justify-center mb-4 cursor-pointer hover:scale-105 transition-transform"
                    onClick={() => onSideChange(pendingSide)}
                >
                    <PersonIcon className="w-12 h-12 sm:w-16 sm:h-16 text-white" />
                </div>
                <p className="text-black font-medium text-base sm:text-lg mb-6">{pendingSide}</p>
                <div className="flex gap-3 sm:gap-4">
                    {sides.map((side) => (
                        <div key={side.id} className="flex flex-col items-center">
                            <div className="bg-lf-blue rounded-full w-10 h-10 sm:w-12 sm:h-12 flex items-center justify-center">
                                <side.icon className="w-6 h-6 text-white" />
                            </div>
                            <span className="mt-2 text-xs sm:text-sm text-black">{side.label}</span>
                        </div>
                    ))}
                </div>
            </div>
        </div>
    );
}

// Process Stage Card Component
function ProcessStageCard({ stages, currentStage, onStageChange, onSave }) {
    const allStages = [
        "Novo",
        "RGPD Submetido",
        "Documentos Submetidos",
        "Simulações Enviadas",
        "Banco Selecionado",
        "Crédito Aprovado",
        "Escritura Agendada",
        "Escriturado",
        "Cancelado",
        "Descontinuado"
    ];

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below w-full h-full flex flex-col">
            <h3 className="text-neutral-800 font-extrabold text-base sm:text-lg mb-6">
                Em que etapa se encontra o processo?
            </h3>
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4 mb-6 flex-1">
                {allStages.map((stage) => (
                    <label key={stage} className="flex items-center gap-2 cursor-pointer">
                        <div className="relative">
                            <input
                                type="checkbox"
                                checked={currentStage === stage}
                                onChange={() => onStageChange(stage)}
                                className="sr-only"
                            />
                            <div className={`w-5 h-5 border-2 rounded ${
                                currentStage === stage
                                    ? 'bg-lf-blue border-lf-blue'
                                    : 'border-gray-300'
                            } flex items-center justify-center`}>
                                {currentStage === stage && (
                                    <FaCheck className="w-3 h-3 text-white" />
                                )}
                            </div>
                        </div>
                        <span className="text-sm sm:text-base text-black">{stage}</span>
                    </label>
                ))}
            </div>
            <button
                onClick={onSave}
                className="w-full lg:w-auto lg:self-start lg:px-8 bg-lf-blue text-white text-sm py-3 rounded-lg font-medium hover:bg-lf-blue/90 transition-colors mt-auto"
            >
                Guardar
            </button>
        </div>
    );
}

// Document Item Component
function DocumentItem({ name, isFirst = false, isAddNew = false }) {
    if (isAddNew) {
        return (
            <div className="flex flex-col items-center gap-2 flex-shrink-0 w-24 sm:w-28">
                <div className="bg-white border-2 border-lf-blue rounded-lg w-20 h-20 sm:w-24 sm:h-24 flex items-center justify-center cursor-pointer hover:bg-lf-blue/5 transition-colors">
                    <FaPlus className="w-6 h-6 sm:w-8 sm:h-8 text-lf-blue" />
                </div>
                <div className="text-center">
                    <p className="text-xs sm:text-sm text-black font-medium leading-tight">{name}</p>
                    <p className="text-xs text-gray-500">Pdf</p>
                </div>
            </div>
        );
    }

    return (
        <div className="flex flex-col items-center gap-2 flex-shrink-0 w-24 sm:w-28">
            <div className="bg-white rounded-lg w-20 h-20 sm:w-24 sm:h-24 flex items-center justify-center shadow-below hover:bg-lf-blue transition-colors cursor-pointer group">
                <FaFile className="w-6 h-6 sm:w-8 sm:h-8 text-lf-orange group-hover:text-white transition-colors" />
            </div>
            <div className="text-center">
                <p className="text-xs sm:text-sm text-black font-medium leading-tight">{name}</p>
                <p className="text-xs text-gray-500">Pdf</p>
            </div>
        </div>
    );
}

// Holder Card Component
function HolderCard({ holderNumber, holderName, email, phone, documents = [] }) {
    const [isEditing, setIsEditing] = useState(false);
    const [emailValue, setEmailValue] = useState(email);
    const [phoneValue, setPhoneValue] = useState(phone);

    // Dummy documents data
    const defaultDocuments = [
        { name: "Última declaração...", isFirst: true },
        { name: "Mapa de Responsabi...", isFirst: false },
        { name: "Nota de Liquidação", isFirst: false },
        { name: "Documento de Identif...", isFirst: false },
        { name: "Recibos de Venciment...", isFirst: false },
        { name: "Extratos Bancários...", isFirst: false },
        { name: "Declaração de Efetivida...", isFirst: false },
    ];

    const documentsToShow = documents.length > 0 ? documents : defaultDocuments;

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            {/* Header: Title and Edit Button */}
            <div className="flex justify-between items-center mb-6">
                <h3 className="text-neutral-800 font-extrabold text-base sm:text-lg">
                    Nome do {holderNumber}° Titular
                </h3>
                <button
                    onClick={() => {
                        if (isEditing) {
                            // Handle save logic here
                            setIsEditing(false);
                        } else {
                            setIsEditing(true);
                        }
                    }}
                    className="bg-lf-orange text-white px-4 py-2 rounded-lg text-sm font-medium hover:bg-lf-orange/90 transition-colors"
                >
                    {isEditing ? "Guardar" : "Editar"}
                </button>
            </div>

            {/* Contact Information - Side by Side */}
            <div className="mb-6 grid grid-cols-1 sm:grid-cols-2 gap-4">
                {/* Email Field */}
                <div>
                    <label className="block text-sm font-bold text-gray-700 mb-2">Email</label>
                    <input
                        type="email"
                        value={emailValue}
                        onChange={(e) => setEmailValue(e.target.value)}
                        disabled={!isEditing}
                        className={`w-full px-4 py-2 border rounded-lg text-sm ${
                            isEditing
                                ? 'bg-white border-gray-300 text-gray-700'
                                : 'bg-gray-100 border-gray-300 text-gray-700'
                        }`}
                        placeholder="cliente@email.pt"
                    />
                </div>

                {/* Phone Contact Field */}
                <div>
                    <label className="block text-sm font-bold text-gray-700 mb-2">
                        Contacto Telefónico do Cliente
                    </label>
                    <input
                        type="tel"
                        value={phoneValue}
                        onChange={(e) => setPhoneValue(e.target.value)}
                        disabled={!isEditing}
                        className={`w-full px-4 py-2 border rounded-lg text-sm ${
                            isEditing
                                ? 'bg-white border-gray-300 text-gray-700'
                                : 'bg-gray-100 border-gray-300 text-gray-700'
                        }`}
                        placeholder="+351 911 111 111"
                    />
                </div>
            </div>

            {/* Documents Section */}
            <div>
                <h4 className="text-neutral-800 font-extrabold text-base sm:text-lg mb-4">Documentos</h4>
                <div className="flex gap-3 sm:gap-4 overflow-x-auto pb-2 [&::-webkit-scrollbar]:hidden [-ms-overflow-style:none] [scrollbar-width:none]">
                    {documentsToShow.map((doc, index) => (
                        <DocumentItem
                            key={index}
                            name={doc.name}
                            isFirst={doc.isFirst}
                        />
                    ))}
                    <DocumentItem name="Outros Documentos" isAddNew={true} />
                </div>
            </div>
        </div>
    );
}

// Process Notes Card Component
function ProcessNotesCard() {
    const [notes, setNotes] = useState("");
    const [isEditing, setIsEditing] = useState(false);
    const [lastUpdated, setLastUpdated] = useState("12-03-2024");

    const handleSave = () => {
        // Handle save logic here
        setIsEditing(false);
        const today = new Date();
        const day = String(today.getDate()).padStart(2, '0');
        const month = String(today.getMonth() + 1).padStart(2, '0');
        const year = today.getFullYear();
        setLastUpdated(`${day}-${month}-${year}`);
    };

    const handleCancel = () => {
        // Reset notes to original value
        setIsEditing(false);
    };

    const handleHistory = () => {
        // Handle history logic here
        console.log("Show history");
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            {/* Header: Title and Histórico Button */}
            <div className="flex justify-between items-center mb-4">
                <h3 className="text-neutral-800 font-extrabold text-base sm:text-lg">
                    Notas sobre o processo
                </h3>
                <button
                    onClick={handleHistory}
                    className="bg-lf-blue text-white px-4 py-2 rounded-lg text-sm font-medium hover:bg-lf-blue/90 transition-colors"
                >
                    Histórico
                </button>
            </div>

            {/* Textarea */}
            <div className="mb-4">
                <textarea
                    value={notes}
                    onChange={(e) => {
                        setNotes(e.target.value);
                        setIsEditing(true);
                    }}
                    placeholder="Insere aqui as tuas observações..."
                    className="w-full px-4 py-3 border border-gray-300 rounded-lg text-sm text-gray-700 bg-white min-h-[150px] sm:min-h-[200px] resize-none focus:outline-none focus:ring-2 focus:ring-lf-blue focus:border-transparent"
                    rows={6}
                />
            </div>

            {/* Footer: Updated Date and Action Buttons */}
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
                <p className="text-lf-blue text-xs sm:text-sm">
                    Atualizado no dia {lastUpdated}
                </p>
                <div className="flex gap-3 w-full sm:w-auto">
                    <button
                        onClick={handleCancel}
                        disabled={!isEditing}
                        className="bg-lf-orange text-white px-6 py-2 rounded-lg text-sm font-medium hover:bg-lf-orange/90 transition-colors flex-1 sm:flex-none disabled:opacity-50 disabled:cursor-not-allowed"
                    >
                        Anular
                    </button>
                    <button
                        onClick={handleSave}
                        disabled={!isEditing}
                        className="bg-lf-blue text-white px-6 py-2 rounded-lg text-sm font-medium hover:bg-lf-blue/90 transition-colors flex-1 sm:flex-none disabled:opacity-50 disabled:cursor-not-allowed"
                    >
                        Guardar
                    </button>
                </div>
            </div>
        </div>
    );
}

// Simulation Map Card Component
function SimulationMapCard({ processId }) {
    const banks = ["CGD", "BPI", "SANTANDER", "UCI", "CA", "BANKINTER"];

    // Dummy data for expenses - realistic values
    const [expenses, setExpenses] = useState({
        mensalidade: ["450,00 €", "465,00 €", "455,00 €", "470,00 €", "460,00 €", "475,00 €"],
        duracao: ["360", "360", "360", "360", "360", "360"],
        seguroVida: ["35,50 €", "38,00 €", "36,00 €", "39,50 €", "37,00 €", "40,00 €"],
        multirriscos: ["28,00 €", "30,00 €", "29,00 €", "31,00 €", "29,50 €", "32,00 €"],
        outrasObrigacoes: ["15,00 €", "18,00 €", "16,00 €", "20,00 €", "17,00 €", "22,00 €"],
        custosOperacao: ["250,00 €", "280,00 €", "270,00 €", "300,00 €", "290,00 €", "320,00 €"],
        despesasTotais: ["778,50€", "831,00€", "806,00€", "860,50€", "833,50€", "889,00€"]
    });

    // Dummy data for rates
    const [rates, setRates] = useState({
        spread: ["1,25", "1,30", "1,28", "1,35", "1,32", "1,40"],
        euribor: ["3,50", "3,50", "3,50", "3,50", "3,50", "3,50"]
    });

    // Use the PDF generator hook
    const { handleDownloadPdf, isGenerating } = useSimulationMapPdfGenerator({
        expenses,
        rates,
        banks,
        processId
    });

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            {/* Title */}
            <h3 className="text-neutral-800 font-extrabold text-base sm:text-lg mb-6">
                Mapa de simulações
            </h3>

            {/* Expenses Table */}
            <div className="mb-6 overflow-x-auto -mx-4 sm:-mx-6 px-4 sm:px-6">
                <div className="min-w-[600px] sm:min-w-full">
                    {/* Table Header */}
                    <div className="grid grid-cols-7 gap-2 sm:gap-3 lg:gap-4 mb-3">
                        <div className="text-xs sm:text-sm md:text-base font-bold text-gray-700 flex items-center">Despesas</div>
                        {banks.map((bank, index) => (
                            <div key={index} className="text-[10px] sm:text-xs md:text-sm font-medium text-gray-700 text-center">
                                {bank}
                            </div>
                        ))}
                    </div>

                    {/* Expense Rows */}
                    {[
                        { key: "mensalidade", label: "Mensalidade" },
                        { key: "duracao", label: "Duração" },
                        { key: "seguroVida", label: "Seguro de Vida" },
                        { key: "multirriscos", label: "Multirriscos" },
                        { key: "outrasObrigacoes", label: "Outras Obrigações" },
                        { key: "custosOperacao", label: "Custos da operação" }
                    ].map((expense) => (
                        <div key={expense.key} className="grid grid-cols-7 gap-2 sm:gap-3 lg:gap-4 mb-2">
                            <div className="text-[10px] sm:text-xs md:text-sm font-medium text-gray-700 flex items-center">
                                {expense.label}
                            </div>
                            {banks.map((bank, bankIndex) => (
                                <input
                                    key={bankIndex}
                                    type="text"
                                    value={expenses[expense.key][bankIndex]}
                                    onChange={(e) => {
                                        const newExpenses = { ...expenses };
                                        newExpenses[expense.key][bankIndex] = e.target.value;
                                        setExpenses(newExpenses);
                                    }}
                                    className="bg-gray-100 rounded-lg px-2 sm:px-3 py-1.5 sm:py-2 text-[10px] sm:text-xs md:text-sm text-gray-700 border-none focus:outline-none focus:ring-2 focus:ring-lf-blue w-full"
                                />
                            ))}
                        </div>
                    ))}

                    {/* Total Expenses Row */}
                    <div className="grid grid-cols-7 gap-2 sm:gap-3 lg:gap-4 mt-4">
                        <div className="text-[10px] sm:text-xs md:text-sm font-bold text-gray-700 flex items-center">
                            Despesas Totais
                        </div>
                        {banks.map((bank, bankIndex) => (
                            <div
                                key={bankIndex}
                                className="bg-lf-blue rounded-lg px-2 sm:px-3 lg:px-4 py-2 sm:py-3 lg:py-4 text-[10px] sm:text-xs md:text-sm font-bold text-white text-center flex items-center justify-center min-h-[36px] sm:min-h-[44px] md:min-h-[48px]"
                            >
                                {expenses.despesasTotais[bankIndex]}
                            </div>
                        ))}
                    </div>
                </div>
            </div>

            {/* Rates Table */}
            <div className="mb-6 overflow-x-auto -mx-4 sm:-mx-6 px-4 sm:px-6">
                <div className="min-w-[600px] sm:min-w-full">
                    {[
                        { key: "spread", label: "Spread" },
                        { key: "euribor", label: "Euribor" }
                    ].map((rate) => (
                        <div key={rate.key} className="grid grid-cols-7 gap-2 sm:gap-3 lg:gap-4 mb-2">
                            <div className="text-[10px] sm:text-xs md:text-sm font-medium text-gray-700 flex items-center">
                                {rate.label}
                            </div>
                            {banks.map((bank, bankIndex) => (
                                <input
                                    key={bankIndex}
                                    type="text"
                                    value={rates[rate.key][bankIndex]}
                                    onChange={(e) => {
                                        const newRates = { ...rates };
                                        newRates[rate.key][bankIndex] = e.target.value;
                                        setRates(newRates);
                                    }}
                                    className="bg-gray-100 rounded-lg px-2 sm:px-3 py-1.5 sm:py-2 text-[10px] sm:text-xs md:text-sm text-gray-700 border-none focus:outline-none focus:ring-2 focus:ring-lf-blue w-full"
                                />
                            ))}
                        </div>
                    ))}
                </div>
            </div>

            {/* Download Button */}
            <button
                onClick={handleDownloadPdf}
                disabled={isGenerating}
                className="bg-lf-blue text-white px-6 py-2 rounded-lg text-sm font-medium hover:bg-lf-blue/90 transition-colors disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-2"
            >
                {isGenerating ? (
                    <>
                        <FaSpinner className="animate-spin" />
                        A gerar PDF...
                    </>
                ) : (
                    "Faz Download do PDF"
                )}
            </button>
        </div>
    );
}

// Details Card Component
function DetailsCard({ details, onEdit }) {
    const [isEditing, setIsEditing] = useState(false);
    const [formData, setFormData] = useState(details);

    const handleEdit = () => {
        setIsEditing(true);
    };

    const handleSave = () => {
        setIsEditing(false);
        // Here you would save the data
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below relative">
            <div className="flex justify-between items-center mb-6">
                <h3 className="text-neutral-800 font-extrabold text-base sm:text-lg">Detalhes</h3>
                <button
                    onClick={isEditing ? handleSave : handleEdit}
                    className="bg-lf-orange text-white px-4 py-2 rounded-lg text-sm font-medium hover:bg-lf-orange/90 transition-colors"
                >
                    {isEditing ? "Guardar" : "Editar"}
                </button>
            </div>

            <div className="space-y-4">
                <div>
                    <label className="block text-sm font-bold text-gray-700 mb-2">
                        Tipo de Financiamento
                    </label>
                    {isEditing ? (
                        <input
                            type="text"
                            value={formData.financingType}
                            onChange={(e) => setFormData({ ...formData, financingType: e.target.value })}
                            className="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-lf-blue"
                        />
                    ) : (
                        <div className="w-full px-4 py-2 bg-gray-100 rounded-lg text-gray-700">
                            {details.financingType}
                        </div>
                    )}
                </div>

                <div>
                    <label className="block text-sm font-bold text-gray-700 mb-2">
                        Notas sobre o processo
                    </label>
                    {isEditing ? (
                        <textarea
                            value={formData.notes}
                            onChange={(e) => setFormData({ ...formData, notes: e.target.value })}
                            rows={4}
                            className="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-lf-blue"
                        />
                    ) : (
                        <div className="w-full px-4 py-2 bg-gray-100 rounded-lg text-gray-700 min-h-[100px]">
                            {details.notes || "A resposta"}
                        </div>
                    )}
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label className="block text-sm font-bold text-gray-700 mb-2">
                            Valor de Entrada
                        </label>
                        {isEditing ? (
                            <input
                                type="text"
                                value={formData.downPayment}
                                onChange={(e) => setFormData({ ...formData, downPayment: e.target.value })}
                                className="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-lf-blue"
                            />
                        ) : (
                            <div className="w-full px-4 py-2 bg-gray-100 rounded-lg text-gray-700">
                                {details.downPayment}
                            </div>
                        )}
                    </div>

                    <div>
                        <label className="block text-sm font-bold text-gray-700 mb-2">
                            Capital de Empréstimo
                        </label>
                        {isEditing ? (
                            <input
                                type="text"
                                value={formData.loanCapital}
                                onChange={(e) => setFormData({ ...formData, loanCapital: e.target.value })}
                                className="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-lf-blue"
                            />
                        ) : (
                            <div className="w-full px-4 py-2 bg-gray-100 rounded-lg text-gray-700">
                                {details.loanCapital}
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}

export default function Detail({ auth, processId = "12345678", from = null, filter = null }) {
    const [pendingSide, setPendingSide] = useState("Cliente");
    const [currentStage, setCurrentStage] = useState("Documentos Submetidos");
    const [isMobileMenuOpen, setIsMobileMenuOpen] = useState(false);

    // Dummy data for side menu
    const defaultStages = [
        { number: 3, label: "Novo" },
        { number: 12, label: "RGPD Submetido" },
        { number: 8, label: "Documentos Submetidos" },
        { number: 8, label: "Simulação de Bancos Enviada" },
        { number: 3, label: "Banco Selecionado" },
        { number: 3, label: "Crédito Aprovado" },
        { number: 1, label: "Escrituras Agendada" },
    ];

    const defaultIssuers = [
        "João Silva",
        "Maria Santos",
        "Pedro Costa",
        "Ana Oliveira",
        "Carlos Ferreira",
        "Sofia Rodrigues",
        "Miguel Alves",
        "Rita Martins",
        "Luís Pereira",
        "Catarina Sousa",
    ];

    // Dummy data
    const consultantData = {
        name: "Nome do Consultor",
        phone: "911 111 001",
        email: "emal@consultor.pt"
    };

    const superiorData = {
        name: "Nome do Responsável",
        phone: "911 111 001",
        email: "emal@consultor.pt"
    };

    const detailsData = {
        financingType: "Transferência ou Aquisição",
        notes: "A resposta",
        downPayment: "15.000€",
        loanCapital: "150.000€"
    };

    // Dummy data for holders
    const holder1Data = {
        holderName: "Nome do 1° Titular",
        email: "cliente@email.pt",
        phone: "+351 911 111 111"
    };

    const holder2Data = {
        holderName: "Nome do 2° Titular",
        email: "cliente@email.pt",
        phone: "+351 911 111 111"
    };

    const handleStageChange = (stage) => {
        setCurrentStage(stage);
    };

    const handleSave = () => {
        // Here you would save the stage
        console.log("Saving stage:", currentStage);
    };

    // Handle back navigation based on where user came from
    // Memoized with useCallback to prevent re-renders of ProcessManagementSideMenu
    const handleBack = useCallback(() => {
        if (!from || !filter) {
            // Default: go to processes index
            router.visit(route('processes'));
            return;
        }

        const decodedFilter = decodeURIComponent(filter);

        switch (from) {
            case 'priority':
                router.visit(route('process.priority', { priority: decodedFilter }));
                break;
            case 'stage':
                const encodedStage = encodeURIComponent(decodedFilter);
                router.visit(route('process.stage', { stage: encodedStage }));
                break;
            case 'completed':
                router.visit(route('process.completed', { status: decodedFilter }));
                break;
            case 'issuer':
                const encodedIssuer = encodeURIComponent(decodedFilter);
                router.visit(route('process.issuer', { issuer: encodedIssuer }));
                break;
            default:
                router.visit(route('processes'));
        }
    }, [from, filter]);

    return (
        <AuthenticatedLayout
            bgColor="bg-neutral-100"
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Detalhes do Processo
                </h2>
            }
        >
            <Head title={`Processo N° GC ${processId}`} />
            <div className="pt-6 sm:pt-8 md:pt-12 bg-neutral-100 min-h-screen">
                <div className="flex flex-col lg:flex-row gap-6 lg:gap-8 px-2 sm:px-6 md:px-12 lg:px-6 xl:px-12">
                    {/* Side Menu */}
                    <ProcessManagementSideMenu
                        stages={defaultStages}
                        issuers={defaultIssuers}
                        currentPriority={from === 'priority' && filter ? decodeURIComponent(filter) : null}
                        currentStage={from === 'stage' && filter ? decodeURIComponent(filter) : null}
                        currentCompleted={from === 'completed' && filter ? decodeURIComponent(filter) : null}
                        currentIssuer={from === 'issuer' && filter ? decodeURIComponent(filter) : null}
                        onBack={handleBack}
                        isMobileMenuOpen={isMobileMenuOpen}
                        setIsMobileMenuOpen={setIsMobileMenuOpen}
                    />

                    {/* Main Content */}
                    <div className="flex-1 min-w-0">
                        {/* Header Section with Contact Cards */}
                        <section className="mb-6 sm:mb-8">
                            {/* Mobile Layout (<=1023px): Process Title + Menu Button on top, Contact Cards below */}
                            <div className="lg:hidden">
                                {/* Top Row: Back Button + Menu Button */}
                                <div className="flex justify-between items-center mb-4">
                                    <button
                                        onClick={handleBack}
                                        className="flex items-center gap-2 text-lf-blue font-bold text-base hover:underline transition-colors"
                                    >
                                        <FaArrowLeft className="w-4 h-4" />
                                        Voltar
                                    </button>
                                    <button
                                        onClick={() => setIsMobileMenuOpen(true)}
                                        className="bg-white rounded-lg p-3 shadow-below hover:shadow-lg transition-shadow flex-shrink-0"
                                        aria-label="Abrir menu"
                                    >
                                        <FaBars className="w-6 h-6 text-lf-blue" />
                                    </button>
                                </div>
                                {/* Process Title */}
                                <div className="flex flex-col mb-4">
                                    <span className="uppercase font-black text-2xl sm:text-3xl text-neutral-800">
                                        PROCESSO
                                    </span>
                                    <span className="font-black text-xl sm:text-2xl text-lf-orange mt-1">
                                        N° GC {processId}
                                    </span>
                                </div>
                                {/* Contact Cards on Mobile */}
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 sm:gap-6">
                                    <ContactCard
                                        title="Submetido por"
                                        name={consultantData.name}
                                        phone={consultantData.phone}
                                        email={consultantData.email}
                                    />
                                    <ContactCard
                                        title="Superior Hierárquico"
                                        name={superiorData.name}
                                        phone={superiorData.phone}
                                        email={superiorData.email}
                                    />
                                </div>
                            </div>

                            {/* Desktop Layout (>1023px): Process Title + Contact Cards side by side */}
                            <div className="hidden lg:flex flex-row flex-wrap justify-between items-start gap-6">
                                <div className="flex flex-col flex-shrink-0">
                                    <span className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-neutral-800">
                                        PROCESSO
                                    </span>
                                    <span className="font-black text-xl sm:text-2xl md:text-3xl lg:text-4xl text-lf-orange mt-1">
                                        N° GC {processId}
                                    </span>
                                </div>
                                {/* Contact Cards on Desktop - aligned to end */}
                                <div className="flex flex-wrap gap-4 xl:gap-6 flex-shrink-0">
                                    <ContactCard
                                        title="Submetido por"
                                        name={consultantData.name}
                                        phone={consultantData.phone}
                                        email={consultantData.email}
                                    />
                                    <ContactCard
                                        title="Superior Hierárquico"
                                        name={superiorData.name}
                                        phone={superiorData.phone}
                                        email={superiorData.email}
                                    />
                                </div>
                            </div>
                        </section>

                        {/* Main Content Section */}
                        <section className="mb-6 sm:mb-8">
                            <div className="flex flex-col lg:flex-row lg:items-stretch gap-4 sm:gap-6">
                                <div className="w-full lg:w-[30%] flex">
                                    <PendingSideCard
                                        pendingSide={pendingSide}
                                        onSideChange={setPendingSide}
                                    />
                                </div>
                                <div className="w-full lg:w-[70%] flex">
                                    <ProcessStageCard
                                        stages={[]}
                                        currentStage={currentStage}
                                        onStageChange={handleStageChange}
                                        onSave={handleSave}
                                    />
                                </div>
                            </div>
                        </section>

                        {/* Details Section */}
                        <section className="mb-6 sm:mb-8">
                            <DetailsCard
                                details={detailsData}
                                onEdit={() => {}}
                            />
                        </section>

                        {/* Holders Section */}
                        <section className="mb-6 sm:mb-8">
                            <div className="flex flex-col gap-4 sm:gap-6">
                                <HolderCard
                                    holderNumber={1}
                                    holderName={holder1Data.holderName}
                                    email={holder1Data.email}
                                    phone={holder1Data.phone}
                                />
                                <HolderCard
                                    holderNumber={2}
                                    holderName={holder2Data.holderName}
                                    email={holder2Data.email}
                                    phone={holder2Data.phone}
                                />
                            </div>
                        </section>

                        {/* Process Notes Section */}
                        <section className="mb-6 sm:mb-8">
                            <ProcessNotesCard />
                        </section>

                        {/* Simulation Map Section */}
                        <section>
                            <SimulationMapCard processId={processId} />
                        </section>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

