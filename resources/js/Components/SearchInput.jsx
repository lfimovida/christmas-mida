import { useState } from "react";
import TextInput from "@/Components/TextInput";
import { FaSearch } from "react-icons/fa";

export default function SearchInput({ placeholder, onSearch }) {
    const [query, setQuery] = useState("");

    const handleSearch = (e) => {
        const value = e.target.value;
        setQuery(value);
        onSearch(value); // Call parent function
    };

    return (
        <div className="flex items-center rounded-full bg-white">
            <TextInput
                className="bg-white"
                placeholder={placeholder ?? "Procura aqui um tópico..."}
                value={query}
                onChange={handleSearch}
            />
            <FaSearch className="mx-2 text-lf-blue" />
        </div>
    );
}
