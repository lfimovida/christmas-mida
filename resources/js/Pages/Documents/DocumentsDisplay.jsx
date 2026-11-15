import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import React, { useState, useEffect, useMemo } from "react";
import { IoDocumentTextSharp } from "react-icons/io5";
import { IoMdFolder } from "react-icons/io";
import { IoDownloadOutline } from "react-icons/io5";
import { IoChevronForward } from "react-icons/io5";
import { IoSearch, IoClose } from "react-icons/io5";
import { router } from "@inertiajs/react";
import { pressable, PRESSABLE_FOCUS } from "@/lib/pressable";
import { useSessionFilter } from "@/Utils/useSessionFilter";

const capitalizeFirstLetter = (str) => {
    if (!str) return ""; // Handle empty strings
    return str.charAt(0).toUpperCase() + str.slice(1);
};

const getFileExtension = (filePath) => {
    if (!filePath) return ""; // Handle null or undefined paths
    const parts = filePath.split(".");
    return parts.length > 1 ? capitalizeFirstLetter(parts.pop()) : ""; // Get the last part after the dot
};

const getFileNameWithoutExtension = (filePath) => {
    if (!filePath) return ""; // Handle null or undefined paths
    const lastDotIndex = filePath.lastIndexOf(".");
    const lastSlashIndex = filePath.lastIndexOf("/");

    // If there's no dot, return the whole string
    if (lastDotIndex === -1) return filePath;

    // Get the part after the last slash and before the dot (file name without extension)
    return filePath.substring(lastSlashIndex + 1, lastDotIndex);
};

const formatDate = (carbonDate) => {
    const date = new Date(carbonDate); // Convert the Carbon value to a JS Date object
    return date.toLocaleDateString('pt-PT'); // LF-100369 G12 — sempre pt-PT, qualquer que seja o browser
};

// Helper function to build a file tree from file paths
const buildFileTree = (files) => {
    const tree = {};

    files.forEach((file) => {
        // Skip files with null or undefined paths (e.g., external links)
        if (!file.path) {
            // If there's no path but there's a name, add it directly to root
            if (file.name) {
                tree[file.name] = {
                    type: "file",
                    id: file.id,
                    size: file.size,
                    url: file.url,
                    updated_date: formatDate(file.updated_at),
                    extension: getFileExtension(file.name), // Try to get extension from name
                    name: file.name,
                };
            }
            return; // Skip files without paths
        }

        const parts = file.path.split("/"); // Split the path by '/'
        let current = tree;

        parts.forEach((part, index) => {
            if (index === parts.length - 1) {
                // If it's the last part, it's a file with size and URL
                current[part] = {
                    type: "file",
                    id: file.id,
                    size: file.size,
                    url: file.url,
                    updated_date: formatDate(file.updated_at),
                    extension: getFileExtension(file.path),
                    name: file.name,
                };
            } else {
                current[part] = current[part] || {};
                current = current[part];
            }
        });
    });

    return tree;
};

// File Explorer Component
const DocumentDisplay = ({ auth, documents }) => {
    const [currentPath, setCurrentPath] = useState([]); // Track the current folder path
    const [fileTree, setFileTree] = useState({}); // The hierarchical file tree
    // LF-251: os documentos estavam todos juntos e difíceis de encontrar. Barra
    // de pesquisa que filtra por nome sobre TODOS os documentos, ignorando a
    // navegação por pastas enquanto há um termo escrito.
    // LF-279 — o termo mantém-se até o browser fechar.
    const [search, setSearch] = useSessionFilter("search", "");

    // Build the file tree whenever documents prop changes
    useEffect(() => {
        const tree = buildFileTree(documents); // Build file tree from file paths
        setFileTree(tree);

        // If there's only one folder at the root level and no files at root, automatically enter it
        const rootKeys = Object.keys(tree);
        const rootFolders = rootKeys.filter(key => {
            const item = tree[key];
            return item && !item.type; // Folders don't have a type property
        });
        const rootFiles = rootKeys.filter(key => {
            const item = tree[key];
            return item && item.type === "file"; // Files have type "file"
        });

        // If there's exactly one folder and no files at root, auto-enter it to show files directly
        if (rootFolders.length === 1 && rootFiles.length === 0) {
            setCurrentPath([rootFolders[0]]);
        }
    }, [documents]); // Rebuild tree when `documents` changes

    // Helper to navigate into a folder
    const enterFolder = (folderName) => {
        setCurrentPath([...currentPath, folderName]);
    };

    // Helper to go up one level in the folder hierarchy
    const goUpOneLevel = () => {
        setCurrentPath(currentPath.slice(0, -1));
    };

    // Helper to navigate to a specific path level
    const navigateToPath = (index) => {
        setCurrentPath(currentPath.slice(0, index + 1));
    };

    // Function to retrieve the current folder contents based on the path
    const getCurrentFolderContents = () => {
        let folder = fileTree;

        currentPath.forEach((folderName) => {
            folder = folder[folderName];
        });

        return folder;
    };

    const handleDownload = (documentId) => {
        const link = document.createElement('a');
        link.href = route('documents.download', documentId);
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
    };

    const formatFileSize = (bytes) => {
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
    };

    // Flat, folder-agnostic search over every document by name/extension.
    const searchResults = useMemo(() => {
        const q = search.trim().toLowerCase();
        if (!q) return null;
        return (documents || [])
            .filter((doc) => {
                // Match the name only — matching the extension made "pdf" return
                // every PDF in the library, which is noise, not a search.
                const name = (doc.name || getFileNameWithoutExtension(doc.path) || "").toLowerCase();
                return name.includes(q);
            })
            .map((doc) => ({
                type: "file",
                id: doc.id,
                size: doc.size,
                url: doc.url,
                updated_date: formatDate(doc.updated_at),
                extension: getFileExtension(doc.path || doc.name),
                name: doc.name || getFileNameWithoutExtension(doc.path),
            }));
    }, [search, documents]);

    const isSearching = searchResults !== null;

    const currentFolderContents = getCurrentFolderContents();
    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Documentos"
            title="Documentos"
            subtitle="Todos os documentos que vais necessitar."
        >
            <div className="mt-5">
                {/* LF-251: barra de pesquisa sobre todos os documentos. */}
                <div className="mb-4 relative">
                    <IoSearch className="absolute left-4 top-1/2 -translate-y-1/2 text-neutral-600" size={18} />
                    <input
                        type="text"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Pesquisar documentos por nome…"
                        className="w-full rounded-full border border-neutral-100 bg-white pl-11 pr-11 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-accent"
                    />
                    {search && (
                        <button
                            type="button"
                            onClick={() => setSearch("")}
                            title="Limpar pesquisa"
                            className="absolute right-4 top-1/2 -translate-y-1/2 text-neutral-600 hover:text-primary"
                        >
                            <IoClose size={18} />
                        </button>
                    )}
                </div>
                {!isSearching && currentPath.length > 0 && (
                    <div className="mb-4 bg-neutral-50 rounded-lg px-4 py-3 border border-neutral-100">
                        <nav className="flex items-center space-x-2 text-sm">
                            <button
                                onClick={goUpOneLevel}
                                className="text-accent-ink hover:text-primary font-semibold transition-colors duration-200 flex items-center"
                            >
                                Documentos
                            </button>
                            {currentPath.map((folder, index) => (
                                <React.Fragment key={index}>
                                    <IoChevronForward className="text-neutral-600 flex-shrink-0" size={16} />
                                    <button
                                        onClick={() => navigateToPath(index)}
                                        className={`${
                                            index === currentPath.length - 1
                                                ? 'text-neutral-800 font-semibold'
                                                : 'text-accent-ink hover:text-primary'
                                        } transition-colors duration-200`}
                                    >
                                        {folder}
                                    </button>
                                </React.Fragment>
                            ))}
                        </nav>
                    </div>
                )}
                <div className="px-4 sm:px-8 lg:px-20 py-8 lg:py-12 bg-white rounded-2xl">
                    <div className="space-y-5">
                        {isSearching ? (
                            searchResults.length === 0 ? (
                                <div className="text-center py-12">
                                    <IoSearch className="mx-auto text-neutral-600" size={64} />
                                    <p className="text-neutral-600 text-lg mt-4">
                                        Nenhum documento encontrado para “{search}”.
                                    </p>
                                </div>
                            ) : (
                                <>
                                    <p className="text-xs text-neutral-600">
                                        {searchResults.length} resultado{searchResults.length === 1 ? "" : "s"} para “{search}”
                                    </p>
                                    <div className="grid grid-cols-[1fr_auto] sm:grid-cols-4 gap-4">
                                        <span className="text-xs font-black">Name</span>
                                        <span className="hidden sm:block text-center text-xs font-black">Data</span>
                                        <span className="hidden sm:block text-center text-xs font-black">Size</span>
                                        <span className="text-center text-xs font-black">Ações</span>
                                    </div>
                                    {searchResults.map((itemData) => (
                                        <div
                                            key={itemData.id}
                                            className="grid grid-cols-[1fr_auto] sm:grid-cols-4 gap-4 items-center"
                                        >
                                            <div className="inline-flex items-center space-x-2 min-w-0">
                                                <IoDocumentTextSharp className="text-accent shrink-0" size="40" />
                                                <div className="flex flex-col min-w-0">
                                                    <span className="text-sm truncate">{itemData.name}</span>
                                                    <span className="text-neutral-600 text-xs">{itemData.extension}</span>
                                                </div>
                                            </div>
                                            <span className="hidden sm:block text-sm text-center">{itemData.updated_date}</span>
                                            <span className="hidden sm:block text-sm text-center">{formatFileSize(itemData.size)}</span>
                                            <div className="flex justify-center">
                                                <button
                                                    onClick={() => handleDownload(itemData.id)}
                                                    className="p-2 text-accent hover:text-primary transition-colors"
                                                    title="Descarregar"
                                                >
                                                    <IoDownloadOutline size="20" />
                                                </button>
                                            </div>
                                        </div>
                                    ))}
                                </>
                            )
                        ) : Object.keys(currentFolderContents).length === 0 ? (
                            <div className="text-center py-12">
                                <IoDocumentTextSharp className="mx-auto text-neutral-600" size={64} />
                                <p className="text-neutral-600 text-lg mt-4">
                                    Não há documentos disponíveis.
                                </p>
                                <p className="text-neutral-600 text-sm mt-1">
                                    Os documentos atribuídos a si aparecerão aqui quando estiverem disponíveis.
                                </p>
                            </div>
                        ) : (
                            <>
                        <div className="grid grid-cols-[1fr_auto] sm:grid-cols-4 gap-4">
                            <span className="text-xs font-black">Name</span>
                            <span className="hidden sm:block text-center text-xs font-black">
                                Data
                            </span>
                            <span className="hidden sm:block text-center text-xs font-black">
                                Size
                            </span>
                            <span className="text-center text-xs font-black">
                                Ações
                            </span>
                        </div>

                        {Object.keys(currentFolderContents).map((item) => {
                            const itemData = currentFolderContents[item];
                            if (itemData.type === "file") {
                                return (
                                    <div
                                        key={item}
                                        className="grid grid-cols-[1fr_auto] sm:grid-cols-4 gap-4 items-center"
                                    >
                                        <div className="inline-flex items-center space-x-2 min-w-0">
                                            <IoDocumentTextSharp
                                                className="text-accent-ink shrink-0"
                                                size="40"
                                            />
                                            <div className="flex flex-col min-w-0">
                                                <span className="text-sm truncate">
                                                    {itemData.name || getFileNameWithoutExtension(item)}
                                                </span>
                                                <span className="text-neutral-600 text-xs">
                                                    {itemData.extension}
                                                </span>
                                            </div>
                                        </div>

                                        <span className="hidden sm:block text-sm text-center">
                                            {itemData.updated_date}
                                        </span>

                                        <span className="hidden sm:block text-sm text-center">
                                            {formatFileSize(itemData.size)}
                                        </span>

                                        <div className="flex justify-center">
                                            <button
                                                onClick={() => handleDownload(itemData.id)}
                                                className="p-2 text-accent-ink hover:text-primary transition-colors"
                                                title="Descarregar"
                                            >
                                                <IoDownloadOutline size="20" />
                                            </button>
                                        </div>
                                    </div>
                                );
                            } else {
                                return (
                                    <div
                                        key={item}
                                        className={`cursor-pointer grid grid-cols-[1fr_auto] sm:grid-cols-4 gap-4 items-center rounded-lg ${PRESSABLE_FOCUS}`}
                                        {...pressable(() => enterFolder(item), `Abrir a pasta ${item}`)}
                                    >
                                        <div className="inline-flex items-center space-x-2 min-w-0">
                                            <IoMdFolder
                                                className="text-accent-ink shrink-0"
                                                size="40"
                                            />
                                            <div className="flex flex-col">
                                                <span className="text-sm">
                                                    {item}
                                                </span>
                                                <span className="text-xs text-neutral-600">
                                                    Pasta
                                                </span>
                                            </div>
                                        </div>
                                        <span className="hidden sm:block"></span>
                                        <span className="hidden sm:block"></span>
                                        <span className="hidden sm:block"></span>
                                    </div>
                                );
                            }
                        })}
                            </>
                        )}
                    </div>
                </div>
            </div>
        </GenericResponsibilityLayout>
    );
};

export default DocumentDisplay;
