import React, { useState, useRef, useEffect } from "react";
import { IoMdArrowDropdown } from "react-icons/io";

const SimpleDropdown = ({ text, options, optionSelectCallback, selectedValue = 0 }) => {
    const [isOpen, setIsOpen] = useState(false);
    const [selectedOption, setSelectedOption] = useState(selectedValue);

    const dropdownRef = useRef(null); // Reference for the dropdown

    // Update selectedOption when selectedValue prop changes
    useEffect(() => {
        setSelectedOption(selectedValue);
    }, [selectedValue]);

    // Toggle the dropdown
    const toggleDropdown = () => {
        setIsOpen(!isOpen);
    };

    // Handle clicks outside of the dropdown to close it
    useEffect(() => {
        const handleClickOutside = (event) => {
            if (
                dropdownRef.current &&
                !dropdownRef.current.contains(event.target)
            ) {
                setIsOpen(false); // Close dropdown if clicked outside
            }
        };

        // Add event listener for clicks
        document.addEventListener("mousedown", handleClickOutside);

        // Cleanup the event listener when the component unmounts
        return () => {
            document.removeEventListener("mousedown", handleClickOutside);
        };
    }, [dropdownRef]);

    return (
        <div className="relative" ref={dropdownRef}>
            {/* Dropdown Button */}
            <button
                onClick={toggleDropdown}
                className="inline-flex items-center bg-white rounded-lg px-4 py-2 uppercase  text-black"
            >
                {(() => {
                    const selectedOptionObj = options.find(opt => opt.id == selectedOption);
                    return selectedOptionObj ? selectedOptionObj.name : text;
                })()}
                <IoMdArrowDropdown className="ml-2 text-primary" />
            </button>

            {/* Dropdown Menu */}
            {isOpen && (
                <div className="absolute z-50 mt-2 rounded-md shadow-lg w-48 py-1 bg-white max-h-60 overflow-y-auto">
                    <div className="py-1">
                        {options.map((option, i) => (
                            <div key={i}>
                                <button
                                    onClick={() => {
                                        if (selectedOption === option.id) {
                                            setSelectedOption(0);
                                            optionSelectCallback(0);
                                        } else {
                                            setSelectedOption(option.id);
                                            optionSelectCallback(option.id);
                                        }
                                        setIsOpen(false);
                                    }}
                                    className={
                                        "block w-full px-4 py-2 text-start text-sm leading-5 transition duration-150 ease-in-out uppercase hover:bg-gray-100 focus:outline-none focus:bg-gray-100 " +
                                        (selectedOption == option.id
                                            ? "text-primary"
                                            : "text-black")
                                    }
                                >
                                    {option.name}
                                </button>
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
};

export default SimpleDropdown;
