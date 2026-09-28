import React, { useState, useRef, useEffect } from "react";
import { BiChevronDown, BiX } from "react-icons/bi";
import InputError from "./InputError";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

export default function SearchableMultiSelect({
    options = [],
    value = [],
    onChange,
    title,
    placeholder = "Pesquisar utilizadores...",
    optional = false,
    errorMessage = null,
}) {
    const [isOpen, setIsOpen] = useState(false);
    const [searchTerm, setSearchTerm] = useState("");
    const [openUpward, setOpenUpward] = useState(false);
    const dropdownRef = useRef(null);
    const searchInputRef = useRef(null);
    const containerRef = useRef(null);
    const dropdownContentRef = useRef(null);

    // Convert value to array of strings for consistency
    const selectedIds = Array.isArray(value)
        ? value.map(v => String(v)).filter(v => v && v !== 'undefined' && v !== 'null')
        : [];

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

    // Calculate dropdown position when it opens
    useEffect(() => {
        if (isOpen && containerRef.current) {
            // Use setTimeout to ensure dropdown is rendered before calculating
            setTimeout(() => {
                if (containerRef.current && dropdownContentRef.current) {
                    const container = containerRef.current;
                    const rect = container.getBoundingClientRect();
                    const dropdownRect = dropdownContentRef.current.getBoundingClientRect();
                    const dropdownHeight = dropdownRect.height || 200; // Use actual height or fallback
                    const spaceBelow = window.innerHeight - rect.bottom;
                    const spaceAbove = rect.top;

                    // If not enough space below but enough space above, open upward
                    if (spaceBelow < dropdownHeight && spaceAbove > spaceBelow) {
                        setOpenUpward(true);
                    } else {
                        setOpenUpward(false);
                    }
                }
            }, 10);
        }
    }, [isOpen, searchTerm, options.length]);

    // Focus search input when dropdown opens
    useEffect(() => {
        if (isOpen && searchInputRef.current) {
            setTimeout(() => {
                searchInputRef.current?.focus();
            }, 100);
        }
    }, [isOpen]);

    const filteredOptions = options.filter((option) => {
        const name = option.name?.toLowerCase() || "";
        const search = searchTerm.toLowerCase();
        return name.includes(search);
    });

    const selectedOptions = options.filter((opt) =>
        selectedIds.includes(String(opt.id))
    );

    const handleToggle = (optionId) => {
        const optionIdStr = String(optionId);
        const isSelected = selectedIds.includes(optionIdStr);

        let newSelection;
        if (isSelected) {
            newSelection = selectedIds.filter((id) => id !== optionIdStr);
        } else {
            newSelection = [...selectedIds, optionIdStr];
        }

        onChange(newSelection);
    };

    const handleRemove = (optionId, e) => {
        e.stopPropagation();
        const optionIdStr = String(optionId);
        const newSelection = selectedIds.filter((id) => id !== optionIdStr);
        onChange(newSelection);
    };

    const handleClearAll = (e) => {
        e.stopPropagation();
        onChange([]);
    };

    return (
        <div className="flex flex-col" ref={dropdownRef}>
            <div className="inline-flex">
                <span className="text-primary uppercase font-bold">{title}</span>
                {!optional && (
                    <span className="text-accent-ink uppercase font-bold">*</span>
                )}
            </div>

            {errorMessage && (
                <InputError className="mt-1" message={errorMessage} />
            )}

            <div className="relative mt-2" ref={containerRef}>
                {/* Selected users display */}
                <div
                    onClick={() => setIsOpen(!isOpen)}
                    className="w-full min-h-[48px] rounded-2xl bg-primary-light text-black border-none focus:border-none focus:ring-0 px-4 py-2 cursor-pointer flex items-center flex-wrap gap-2"
                >
                    {selectedOptions.length > 0 ? (
                        <>
                            {selectedOptions.map((option) => (
                                <span
                                    key={option.id}
                                    className="inline-flex items-center gap-1 bg-white px-2 py-1 rounded-full text-sm font-medium"
                                >
                                    {option.name}
                                    <button
                                        type="button"
                                        onClick={(e) => handleRemove(option.id, e)}
                                        className="hover:bg-neutral-100 rounded-full p-0.5 transition-colors"
                                    >
                                        <BiX size={16} />
                                    </button>
                                </span>
                            ))}
                            {selectedOptions.length > 0 && (
                                <button
                                    type="button"
                                    onClick={handleClearAll}
                                    className="text-xs text-neutral-600 hover:text-neutral-800 ml-auto"
                                >
                                    Limpar tudo
                                </button>
                            )}
                        </>
                    ) : (
                        <span className="text-neutral-600">{placeholder}</span>
                    )}
                    <BiChevronDown
                        className={`text-accent-ink transition-transform ml-auto ${
                            isOpen ? "transform rotate-180" : ""
                        }`}
                        size="20"
                    />
                </div>

                {/* Dropdown */}
                {isOpen && (
                    <div
                        ref={dropdownContentRef}
                        className={`absolute z-50 w-full bg-white border border-neutral-200 rounded-lg shadow-lg overflow-hidden ${
                            openUpward ? 'bottom-full mb-1' : 'top-full mt-1'
                        }`}
                    >
                        <div className="p-2 border-b border-neutral-100">
                            <input
                                ref={searchInputRef}
                                type="text"
                                placeholder="Pesquisar utilizadores..."
                                value={searchTerm}
                                onChange={(e) => setSearchTerm(e.target.value)}
                                className={cn(fieldClass(), "w-full")}
                                onClick={(e) => e.stopPropagation()}
                            />
                        </div>
                        <div className="max-h-64 overflow-y-auto">
                            {filteredOptions.length > 0 ? (
                                filteredOptions.map((option) => {
                                    const isSelected = selectedIds.includes(String(option.id));
                                    return (
                                        <button
                                            key={option.id}
                                            type="button"
                                            onClick={() => handleToggle(option.id)}
                                            className={`w-full text-left px-4 py-2 hover:bg-primary-light transition-colors flex items-center gap-2 ${
                                                isSelected
                                                    ? "bg-primary-light font-semibold"
                                                    : ""
                                            }`}
                                        >
                                            <input
                                                type="checkbox"
                                                checked={isSelected}
                                                onChange={() => {}}
                                                className="w-4 h-4 text-primary border-neutral-200 rounded-none focus:ring-primary"
                                                readOnly
                                            />
                                            <span>{option.name}</span>
                                        </button>
                                    );
                                })
                            ) : (
                                <div className="px-4 py-2 text-neutral-600 text-sm">
                                    {searchTerm
                                        ? "Nenhum utilizador encontrado"
                                        : "Nenhum utilizador disponível"}
                                </div>
                            )}
                        </div>
                        {selectedOptions.length > 0 && (
                            <div className="p-2 border-t border-neutral-100 bg-neutral-50">
                                <div className="text-xs text-neutral-700">
                                    {selectedOptions.length}{" "}
                                    {selectedOptions.length === 1
                                        ? "utilizador selecionado"
                                        : "utilizadores selecionados"}
                                </div>
                            </div>
                        )}
                    </div>
                )}
            </div>
        </div>
    );
}

