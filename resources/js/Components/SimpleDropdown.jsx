import React, { useState, useRef, useEffect } from "react";
import { IoMdArrowDropdown } from "react-icons/io";

const SimpleDropdown = ({ text, options, optionSelectCallback }) => {
    const [isOpen, setIsOpen] = useState(false);
    const [selectedOption, setSelectedOption] = useState(0);

    const dropdownRef = useRef(null); // Reference for the dropdown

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
                className="inline-flex items-center bg-white rounded-lg px-4 py-1 uppercase  text-black"
            >
                {text}
                <IoMdArrowDropdown className="ml-2 text-lf-blue" />
            </button>

            {/* Dropdown Menu */}
            {isOpen && (
                <div className="absolute z-50 mt-2 rounded-md shadow-lg w-48 py-1 bg-white">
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
                                            ? "text-lf-blue"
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
