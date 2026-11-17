import { useState } from "react";
import TextInput from "@/Components/TextInput";
import { FaSearch } from "react-icons/fa";

export default function SearchInput({ placeholder, onSearch, bgColor = "bg-white", initialValue = "" }) {
    const [query, setQuery] = useState(initialValue);

    const handleSearch = (e) => {
        const value = e.target.value;
        setQuery(value);
        if (onSearch && typeof onSearch === 'function') {
            onSearch(value); // Call parent function
        }
    };

    return (
        <div className={`flex items-center rounded-full ${bgColor} px-4 py-2 border border-transparent focus-within:border-primary focus-within:ring-2 focus-within:ring-accent min-w-0`}>
            <input
                type="text"
                className="flex-1 min-w-0 w-full bg-transparent border-none outline-none text-neutral-900 placeholder-neutral-600 focus:outline-none focus:ring-0"
                placeholder={placeholder ?? "Procura aqui um tópico..."}
                value={query}
                onChange={handleSearch}
            />
            <FaSearch className="w-4 h-4 text-accent-ink" />
        </div>
    );
}
