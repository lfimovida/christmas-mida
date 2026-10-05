import { useEffect, useRef } from "react";
import ReactQuill from "react-quill";
import "react-quill/dist/quill.snow.css";
import TitleWithErrorInput from "./TitleWithErrorInput";
import { markUnsavedInput } from "@/lib/chunkReload";

export default function RichTextEditor({
    value,
    onChange,
    title = null,
    errorMessage = null,
    optional = false,
    titleColor = "text-primary",
    disabled = false,
    className = "",
    ...props
}) {
    const quillRef = useRef(null);

    // LF-1433 — o Quill nem sempre dispara `input` nativo (Enter, colar,
    // formatação): avisa a guarda do chunk obsoleto de que há texto por guardar.
    const handleChange = (content, delta, source, editor) => {
        if (source === "user") markUnsavedInput();
        onChange?.(content, delta, source, editor);
    };

    const modules = {
        toolbar: [
            [{ header: [1, 2, 3, false] }],
            ["bold", "italic", "underline", "strike"],
            [{ list: "ordered" }, { list: "bullet" }],
            [{ align: [] }],
            ["link"],
            ["clean"],
        ],
    };

    const formats = [
        "header",
        "bold",
        "italic",
        "underline",
        "strike",
        "list",
        "bullet",
        "align",
        "link",
    ];

    return (
        <div className="flex flex-col">
            <TitleWithErrorInput
                title={title}
                errorMessage={errorMessage}
                optional={optional}
                titleColor={titleColor}
                disabled={disabled}
            />
            <div className={`mt-1 ${disabled ? "opacity-50" : ""}`}>
                <ReactQuill
                    ref={quillRef}
                    theme="snow"
                    value={value || ""}
                    onChange={handleChange}
                    modules={modules}
                    formats={formats}
                    readOnly={disabled}
                    className={`bg-white ${className}`}
                    {...props}
                />
            </div>
            {errorMessage && (
                <span className="text-red-500 text-xs mt-1">{errorMessage}</span>
            )}
        </div>
    );
}








