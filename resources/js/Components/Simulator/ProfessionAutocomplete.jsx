import React, { useState, useRef, useEffect } from "react";
import { BiChevronDown } from "react-icons/bi";

export default function ProfessionAutocomplete({
    options = [],
    value,
    onChange,
    title,
    placeholder = "Pesquisar profissão...",
    optional = false,
    loading = false,
}) {
    const [isOpen, setIsOpen] = useState(false);
    const [searchTerm, setSearchTerm] = useState("");
    const dropdownRef = useRef(null);
    const searchInputRef = useRef(null);

    // Close dropdown when clicking outside
    useEffect(() => {
        const handleClickOutside = (event) => {
            if (dropdownRef.current && !dropdownRef.current.contains(event.target)) {
                setIsOpen(false);
                setSearchTerm("");
            }
        };

        document.addEventListener("mousedown", handleClickOutside);
        return () => {
            document.removeEventListener("mousedown", handleClickOutside);
        };
    }, []);

    // Focus search input when dropdown opens
    useEffect(() => {
        if (isOpen && searchInputRef.current) {
            setTimeout(() => {
                searchInputRef.current?.focus();
            }, 100);
        }
    }, [isOpen]);

    // Filter professions by name (case-insensitive) - only include professions with valid names
    const filteredOptions = options.filter((profession) => {
        const professionCode = profession.code || profession.Code || "";
        const professionName = profession.name || profession.Name || "";
        
        // Only include professions that have a valid name
        if (!professionName || professionName.trim() === "") {
            return false;
        }
        
        const search = searchTerm.toLowerCase();
        return professionName.toLowerCase().includes(search) || String(professionCode).includes(search);
    });

    // Find selected profession - use value directly if it's a valid profession object, otherwise find it in options
    const selectedProfession = value && (value.name || value.Name) 
        ? value 
        : (value && options.find((prof) => {
            const profCode = prof.code || prof.Code;
            const valueCode = value?.code || value?.Code;
            return profCode && valueCode && profCode === valueCode;
        }));

    const handleSelect = (profession) => {
        onChange(profession);
        setIsOpen(false);
        setSearchTerm("");
    };

    return (
        <div className="flex flex-col" ref={dropdownRef}>
            <div className="inline-flex">
                <span className="text-primary font-bold">{title}</span>
                {!optional && (
                    <span className="text-accent-ink font-bold">*</span>
                )}
            </div>

            <div className="relative mt-2">
                <button
                    type="button"
                    onClick={() => setIsOpen(!isOpen)}
                    disabled={loading}
                    className="w-full rounded-full bg-white text-primary border-2 border-neutral-100 focus:border-accent focus:ring-0 px-4 py-3 text-left flex items-center justify-between transition-all hover:border-primary disabled:opacity-50 disabled:cursor-not-allowed"
                >
                    <span className={selectedProfession ? "text-primary font-semibold" : "text-neutral-600"}>
                        {loading 
                            ? "A carregar profissões..." 
                            : selectedProfession && (selectedProfession.name || selectedProfession.Name)
                                ? `${selectedProfession.name || selectedProfession.Name} (Código: ${selectedProfession.code || selectedProfession.Code} | Risco: ${selectedProfession.risk || selectedProfession.Risk})`
                                : placeholder}
                    </span>
                    <BiChevronDown
                        className={`text-accent-ink transition-transform ${
                            isOpen ? "transform rotate-180" : ""
                        }`}
                        size="20"
                    />
                </button>

                {isOpen && (
                    <div className="absolute z-50 w-full mt-1 bg-white border-2 border-neutral-200 rounded-lg shadow-lg max-h-96 overflow-hidden">
                        <div className="p-2 border-b border-neutral-100 sticky top-0 bg-white">
                            <input
                                ref={searchInputRef}
                                type="text"
                                placeholder="Digite para pesquisar profissão..."
                                value={searchTerm}
                                onChange={(e) => setSearchTerm(e.target.value)}
                                className="w-full px-3 py-2 border border-neutral-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-accent"
                                onClick={(e) => e.stopPropagation()}
                            />
                        </div>
                        <div className="max-h-80 overflow-y-auto">
                            {filteredOptions.length > 0 ? (
                                filteredOptions.map((profession, index) => {
                                    const professionCode = profession.code || profession.Code;
                                    const professionName = profession.name || profession.Name;
                                    const professionRisk = profession.risk || profession.Risk;
                                    
                                    // Skip professions without valid code or name
                                    if (!professionCode || !professionName) {
                                        return null;
                                    }
                                    
                                    const isSelected = selectedProfession && 
                                        (selectedProfession.code || selectedProfession.Code) === professionCode;

                                    return (
                                        <button
                                            key={professionCode}
                                            type="button"
                                            onClick={() => handleSelect(profession)}
                                            className={`w-full text-left px-4 py-3 hover:bg-accent hover:bg-opacity-10 transition-colors border-b border-neutral-50 ${
                                                isSelected
                                                    ? "bg-accent bg-opacity-10 border-accent border-l-4"
                                                    : ""
                                            }`}
                                        >
                                            <div className="font-semibold text-primary">
                                                {professionName}
                                            </div>
                                            <div className="text-sm text-neutral-700 mt-1">
                                                Código: {professionCode} | Risco: {professionRisk || "N/A"}
                                            </div>
                                        </button>
                                    );
                                }).filter(Boolean) // Remove null entries
                            ) : (
                                <div className="px-4 py-3 text-neutral-600 text-sm">
                                    {searchTerm
                                        ? "Nenhuma profissão encontrada"
                                        : "Nenhuma profissão disponível"}
                                </div>
                            )}
                        </div>
                        {filteredOptions.length > 0 && (
                            <div className="p-2 border-t border-neutral-100 bg-neutral-50">
                                <div className="text-xs text-neutral-700">
                                    {filteredOptions.length}{" "}
                                    {filteredOptions.length === 1
                                        ? "profissão encontrada"
                                        : "profissões encontradas"}
                                </div>
                            </div>
                        )}
                    </div>
                )}
            </div>
        </div>
    );
}

