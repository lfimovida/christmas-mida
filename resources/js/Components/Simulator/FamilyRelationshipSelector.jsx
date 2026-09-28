import { useState, useEffect, useRef } from "react";
import { BiChevronDown } from "react-icons/bi";
import TextInput from "@/Components/TextInput";

export default function FamilyRelationshipSelector({
    familyRelationships,
    onChange,
}) {
    const dropdownRef = useRef(null);
    const [isDropdownOpen, setIsDropdownOpen] = useState(false);
    const [familyRelationship, setFamilyRelationship] = useState("");

    useEffect(() => {
        const handleClickOutside = (event) => {
            if (
                dropdownRef.current &&
                !dropdownRef.current.contains(event.target)
            ) {
                setIsDropdownOpen(false);
            }
        };

        document.addEventListener("mousedown", handleClickOutside);
        return () => {
            document.removeEventListener("mousedown", handleClickOutside);
        };
    }, []);

    const toggleDropdown = () => {
        setIsDropdownOpen(!isDropdownOpen);
    };

    const handleOptionClick = (option) => {
        setFamilyRelationship(option.name);
        setIsDropdownOpen(false); // Close dropdown after selection
        onChange(option.rv_code);
    };
    return (
        <>
            <div className="w-full relative" ref={dropdownRef}>
                <span
                    onClick={toggleDropdown}
                    className="absolute right-3 top-2/4 transform -translate-y-2/4 text-accent-ink font-bold"
                >
                    <BiChevronDown></BiChevronDown>
                </span>
                <TextInput
                    onClick={toggleDropdown}
                    className={`bg-neutral-100 text-primary p-4 uppercase font-semibold placeholder:font-light placeholder:text-primary text-center`}
                    value={familyRelationship}
                    placeholder="Grau de Parentesco"
                    readOnly
                ></TextInput>
                {isDropdownOpen && (
                    <div className="absolute  w-full bg-white border border-neutral-200 rounded-lg shadow-lg z-10 text-center">
                        <div
                            className="px-4 py-2 hover:bg-neutral-50 cursor-pointer text-primary"
                            onClick={() => {
                                setFamilyRelationship("");
                                setIsDropdownOpen(false);
                                onChange("");
                            }}
                        >&nbsp;
                        </div>
                        {familyRelationships.map((option, index) => (
                            <div
                                key={index}
                                className="px-4 py-2 hover:bg-neutral-50 cursor-pointer text-primary"
                                onClick={() => handleOptionClick(option)}
                            >
                                {option.name}
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}
