import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import React, { useState, useEffect } from "react";
import { IoDocumentTextSharp } from "react-icons/io5";
import { IoMdFolder } from "react-icons/io";

const capitalizeFirstLetter = (str) => {
    if (!str) return ""; // Handle empty strings
    return str.charAt(0).toUpperCase() + str.slice(1);
};

const getFileExtension = (filePath) => {
    const parts = filePath.split(".");
    return parts.length > 1 ? capitalizeFirstLetter(parts.pop()) : ""; // Get the last part after the dot
};

const getFileNameWithoutExtension = (filePath) => {
    const lastDotIndex = filePath.lastIndexOf(".");
    const lastSlashIndex = filePath.lastIndexOf("/");

    // If there's no dot, return the whole string
    if (lastDotIndex === -1) return filePath;

    // Get the part after the last slash and before the dot (file name without extension)
    return filePath.substring(lastSlashIndex + 1, lastDotIndex);
};

const formatDate = (carbonDate) => {
    const date = new Date(carbonDate); // Convert the Carbon value to a JS Date object
    return date.toLocaleDateString(); // Return only the date part
};

// Helper function to build a file tree from file paths
const buildFileTree = (files) => {
    const tree = {};

    files.forEach((file) => {
        const parts = file.path.split("/"); // Split the path by '/'
        let current = tree;

        parts.forEach((part, index) => {
            if (index === parts.length - 1) {
                // If it's the last part, it's a file with size and URL
                console.log(file);
                current[part] = {
                    type: "file",
                    size: file.size,
                    url: file.url,
                    updated_date: formatDate(file.updated_at),
                    extension: getFileExtension(file.path),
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

    // Build the file tree whenever documents prop changes
    useEffect(() => {
        const tree = buildFileTree(documents); // Build file tree from file paths
        setFileTree(tree);
    }, [documents]); // Rebuild tree when `documents` changes

    // Helper to navigate into a folder
    const enterFolder = (folderName) => {
        setCurrentPath([...currentPath, folderName]);
    };

    // Helper to go up one level in the folder hierarchy
    const goUpOneLevel = () => {
        setCurrentPath(currentPath.slice(0, -1));
    };

    // Function to retrieve the current folder contents based on the path
    const getCurrentFolderContents = () => {
        let folder = fileTree;

        currentPath.forEach((folderName) => {
            folder = folder[folderName];
        });

        return folder;
    };

    const currentFolderContents = getCurrentFolderContents();
    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Documentos"
            title="Documentos"
            subtitle="Todos os documentos que vais necessitar."
        >
            <div className="mt-5">
                {currentPath.length > 0 && (
                    <div className="inline-flex text-sm text-lf-orange space-x-1">
                        <span onClick={goUpOneLevel} className="cursor-pointer underline">
                            Documentos
                        </span>
                        <span>{"<<"}</span>
                        <span>{currentPath.join("/")}</span>
                    </div>
                )}
                <div className="px-20 py-12 bg-white rounded-3xl">
                    <div className="space-y-5">
                        <div className="grid grid-cols-3 ">
                            <span className="text-xs font-black">Name</span>
                            <span className="text-center text-xs font-black">
                                Data
                            </span>
                            <span className="text-center text-xs font-black">
                                Size
                            </span>
                        </div>

                        {Object.keys(currentFolderContents).map((item) => {
                            const itemData = currentFolderContents[item];
                            if (itemData.type === "file") {
                                return (
                                    <div
                                        key={item}
                                        className="grid grid-cols-3"
                                    >
                                        <div className="inline-flex items-center space-x-2">
                                            <IoDocumentTextSharp
                                                color="#FE690A"
                                                size="40"
                                            />
                                            <div className="flex flex-col">
                                                <span className="text-sm">
                                                    {getFileNameWithoutExtension(
                                                        item
                                                    )}
                                                </span>
                                                <span className="text-gray-400 text-xs">
                                                    {itemData.extension}
                                                </span>
                                            </div>
                                        </div>

                                        <span className="text-sm text-center">
                                            {itemData.updated_date}
                                        </span>

                                        <span className="text-sm text-center">
                                            {itemData.size} Kb
                                        </span>
                                    </div>
                                );
                            } else {
                                return (
                                    <div
                                        key={item}
                                        className="cursor-pointer grid grid-cols-3"
                                        onClick={() => enterFolder(item)}
                                    >
                                        <div className="inline-flex items-center space-x-2">
                                            <IoMdFolder
                                                color="#FE690A"
                                                size="40"
                                            />
                                            <div className="flex flex-col">
                                                <span className="text-sm">
                                                    {item}
                                                </span>
                                                <span className="text-xs text-gray-400">
                                                    Pasta
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                );
                            }
                        })}
                    </div>
                </div>
            </div>
        </GenericResponsibilityLayout>
    );
};

export default DocumentDisplay;
