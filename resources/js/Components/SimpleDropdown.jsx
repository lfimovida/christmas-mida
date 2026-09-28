import React, { useState, useRef, useEffect } from "react";
import { IoMdArrowDropdown } from "react-icons/io";
import { FiSearch } from "react-icons/fi";

const SimpleDropdown = ({
    text,
    options,
    optionSelectCallback,
    selectedValue = 0,
    searchable = false,
    searchPlaceholder = "Pesquisar...",
    emptyMessage = "Sem resultados",
}) => {
    const [isOpen, setIsOpen] = useState(false);
    const [selectedOption, setSelectedOption] = useState(selectedValue);
    const [searchTerm, setSearchTerm] = useState("");

    const dropdownRef = useRef(null);
    const searchInputRef = useRef(null);

    useEffect(() => {
        setSelectedOption(selectedValue);
    }, [selectedValue]);

    const toggleDropdown = () => {
        setIsOpen((prev) => {
            const next = !prev;
            if (!next) setSearchTerm("");
            return next;
        });
    };

    useEffect(() => {
        const handleClickOutside = (event) => {
            if (
                dropdownRef.current &&
                !dropdownRef.current.contains(event.target)
            ) {
                setIsOpen(false);
                setSearchTerm("");
            }
        };

        document.addEventListener("mousedown", handleClickOutside);
        return () => {
            document.removeEventListener("mousedown", handleClickOutside);
        };
    }, [dropdownRef]);

    useEffect(() => {
        if (isOpen && searchable && searchInputRef.current) {
            searchInputRef.current.focus();
        }
    }, [isOpen, searchable]);

    const filteredOptions = searchable
        ? options.filter((option) =>
              option.name.toLowerCase().includes(searchTerm.toLowerCase())
          )
        : options;

    const handleKeyDown = (event) => {
        if (event.key === "Escape") {
            setIsOpen(false);
            setSearchTerm("");
        }
    };

    return (
        <div className="relative" ref={dropdownRef} onKeyDown={handleKeyDown}>
            {/* Dropdown Button */}
            <button
                type="button"
                onClick={toggleDropdown}
                aria-expanded={isOpen}
                className="inline-flex items-center bg-white rounded-lg px-4 py-2 uppercase text-black focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
            >
                {(() => {
                    const selectedOptionObj = options.find(opt => opt.id == selectedOption);
                    return selectedOptionObj ? selectedOptionObj.name : text;
                })()}
                <IoMdArrowDropdown className="ml-2 text-primary" />
            </button>

            {/* Dropdown Menu */}
            {isOpen && (
                <div
                    className={`absolute z-50 mt-2 rounded-lg shadow-lg ${
                        searchable ? "w-64" : "w-48"
                    } bg-white overflow-hidden`}
                >
                    {searchable && (
                        <div className="p-2 border-b border-neutral-100 bg-white sticky top-0">
                            <div className="relative">
                                <FiSearch className="absolute left-3 top-1/2 -translate-y-1/2 text-neutral-600" />
                                <input
                                    ref={searchInputRef}
                                    type="text"
                                    value={searchTerm}
                                    onChange={(e) => setSearchTerm(e.target.value)}
                                    placeholder={searchPlaceholder}
                                    className="w-full pl-9 pr-3 py-2 text-sm border border-neutral-200 rounded-full focus:outline-none focus:ring-2 focus:ring-primary focus:border-primary"
                                />
                            </div>
                        </div>
                    )}
                    <div className="py-1 max-h-60 overflow-y-auto">
                        {filteredOptions.length > 0 ? (
                            filteredOptions.map((option, i) => (
                                <div key={option.id ?? i}>
                                    <button
                                        type="button"
                                        aria-pressed={selectedOption == option.id}
                                        onClick={() => {
                                            if (selectedOption === option.id) {
                                                setSelectedOption(0);
                                                optionSelectCallback(0);
                                            } else {
                                                setSelectedOption(option.id);
                                                optionSelectCallback(option.id);
                                            }
                                            setIsOpen(false);
                                            setSearchTerm("");
                                        }}
                                        className={
                                            "block w-full px-4 py-2 text-start text-sm leading-5 transition duration-150 ease-in-out uppercase hover:bg-neutral-50 focus:outline-none focus:bg-neutral-50 " +
                                            (selectedOption == option.id
                                                ? "text-primary"
                                                : "text-black")
                                        }
                                    >
                                        {option.name}
                                    </button>
                                </div>
                            ))
                        ) : (
                            <div className="px-4 py-3 text-sm text-neutral-600 text-center">
                                {emptyMessage}
                            </div>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
};

export default SimpleDropdown;
