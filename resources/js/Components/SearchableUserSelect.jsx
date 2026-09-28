import React, { useState, useRef, useEffect } from "react";
import { BiChevronDown } from "react-icons/bi";
import { matchesPersonQuery } from "@/lib/personSearch";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

export default function SearchableUserSelect({
    options,
    value,
    onChange,
    title,
    placeholder = "Pesquisar utilizador...",
    optional = false,
}) {
    const [isOpen, setIsOpen] = useState(false);
    const [searchTerm, setSearchTerm] = useState("");
    const dropdownRef = useRef(null);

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

    const filteredOptions = options.filter((option) =>
        matchesPersonQuery(option, searchTerm)
    );

    const selectedOption = options.find((opt) => String(opt.id) === String(value));

    const handleSelect = (optionId) => {
        onChange(optionId);
        setIsOpen(false);
        setSearchTerm("");
    };

    return (
        <div className="flex flex-col" ref={dropdownRef}>
            <div className="inline-flex">
                <span className="text-primary uppercase font-bold">{title}</span>
                {!optional && (
                    <span className="text-accent-ink uppercase font-bold">*</span>
                )}
            </div>

            <div className="relative mt-2">
                <button
                    type="button"
                    onClick={() => setIsOpen(!isOpen)}
                    className="w-full rounded-full bg-primary-light text-black border-none focus:border-none focus:ring-0 px-4 py-2 text-left flex items-center justify-between"
                >
                    <span className={selectedOption ? "text-black" : "text-neutral-600"}>
                        {selectedOption ? selectedOption.name : placeholder}
                    </span>
                    <BiChevronDown
                        className={`text-accent-ink transition-transform ${
                            isOpen ? "transform rotate-180" : ""
                        }`}
                        size="20"
                    />
                </button>

                {isOpen && (
                    <div className="absolute z-50 w-full mt-1 bg-white border border-neutral-200 rounded-lg shadow-lg max-h-60 overflow-hidden">
                        <div className="p-2 border-b border-neutral-100">
                            <input
                                type="text"
                                placeholder="Pesquisar..."
                                value={searchTerm}
                                onChange={(e) => setSearchTerm(e.target.value)}
                                className={cn(fieldClass(), "w-full")}
                                autoFocus
                            />
                        </div>
                        <div className="max-h-48 overflow-y-auto">
                            {filteredOptions.length > 0 ? (
                                filteredOptions.map((option) => (
                                    <button
                                        key={option.id}
                                        type="button"
                                        onClick={() => handleSelect(option.id)}
                                        className={`w-full text-left px-4 py-2 hover:bg-primary-light transition-colors ${
                                            String(value) === String(option.id)
                                                ? "bg-primary-light font-semibold"
                                                : ""
                                        }`}
                                    >
                                        {option.name}
                                    </button>
                                ))
                            ) : (
                                <div className="px-4 py-2 text-neutral-600 text-sm">
                                    Nenhum utilizador encontrado
                                </div>
                            )}
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}








