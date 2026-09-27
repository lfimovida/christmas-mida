import { useState, useEffect, useRef } from "react";
import { BiChevronDown } from "react-icons/bi";
import TextInput from "@/Components/TextInput";
import InputError from "@/Components/InputError";

// `errorMessage` (LF-100259): texto debaixo do campo + contorno vermelho, como
// nos outros inputs; sem ele fica exactamente como estava.
export default function PaymentSplittingSelector({
    paymentSplittings,
    onChange,
    errorMessage = null,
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
        setPaymentSplitting(option.name);
        setIsDropdownOpen(false); // Close dropdown after selection
        onChange(option.rv_code);
    };
    return (
        <>
            <div className="pt-4 pb-4">Fracionamento</div>
            <div className="w-2/4 relative" ref={dropdownRef}>
                <span
                    onClick={toggleDropdown}
                    className="absolute right-3 top-2/4 transform -translate-y-2/4 text-accent-ink font-bold"
                >
                    <BiChevronDown></BiChevronDown>
                </span>
                <TextInput
                    onClick={toggleDropdown}
                    className={`bg-gray-200 text-primary p-4 font-semibold placeholder:font-light placeholder:text-primary`}
                    value={paymentSplitting}
                    errorMessage={errorMessage}
                    readOnly
                ></TextInput>
                <InputError message={errorMessage} />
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
