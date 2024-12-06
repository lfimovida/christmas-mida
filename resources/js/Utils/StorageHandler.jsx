const FORM_DATA_KEY = "multiStepFormData";

export const StorageHandler = {
    // Save data to localStorage
    saveData: (data) => {
        localStorage.setItem(FORM_DATA_KEY, JSON.stringify(data));
    },

    // Get data from localStorage
    getData: () => {
        const data = localStorage.getItem(FORM_DATA_KEY);
        return data ? JSON.parse(data) : {}; // Return parsed data or empty object
    },

    // Update specific fields in localStorage
    updateData: (newData) => {
        const currentData = StorageHandler.getData();
        const updatedData = { ...currentData, ...newData };
        StorageHandler.saveData(updatedData);
    },

    // Clear all data in localStorage
    clearData: () => {
        localStorage.removeItem(FORM_DATA_KEY);
    },
};
