import TextInput from "@/Components/TextInput";
import { FaSearch } from "react-icons/fa";

export default function SearchInput() {
    return (
        <div className="flex items-center rounded-full bg-white">
            <TextInput className="bg-white" placeholder="Procura aqui um tópico..." />
            <FaSearch className="mx-2 text-lf-blue" />
        </div>
    );
}
