import { useState, useEffect, useRef } from "react";
import { BiChevronDown } from "react-icons/bi";
import TextInput from "@/Components/TextInput";

export default function PaymentSplittingSelector({
    paymentSplittings,
    onChange,
}) {
    const dropdownRef = useRef(null);
    const [isDropdownOpen, setIsDropdownOpen] = useState(false);
    const [paymentSplitting, setPaymentSplitting] = useState("");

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
        console.log("Selected option:", option); // Handle selection logic here
        setPaymentSplitting(option.name);
        setIsDropdownOpen(false); // Close dropdown after selection
        onChange(option.rv_code);
    };
    return (
        <>
            <div className="pt-4 pb-4">FRACIONAMENTO</div>
            <div className="w-2/4 relative" ref={dropdownRef}>
                <span
                    onClick={toggleDropdown}
                    className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-orange font-bold"
                >
                    <BiChevronDown></BiChevronDown>
                </span>
                <TextInput
                    onClick={toggleDropdown}
                    className={`bg-gray-200 text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue`}
                    value={paymentSplitting}
                    readOnly
                ></TextInput>
                {isDropdownOpen && (
                    <div className="absolute  w-full bg-white border border-gray-300 rounded shadow-lg z-10 text-center">
                        {paymentSplittings.map((option, index) => (
                            <div
                                key={index}
                                className="px-4 py-2 hover:bg-gray-100 cursor-pointer"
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
