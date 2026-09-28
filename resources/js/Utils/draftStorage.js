/**
 * Utility functions for managing proposal drafts in localStorage
 */

const DRAFT_STORAGE_KEY = 'proposal_drafts';
const MAX_DRAFTS = 50; // Limit number of drafts to prevent storage issues

/**
 * Get all drafts from localStorage
 */
export function getAllDrafts() {
    try {
        const draftsJson = localStorage.getItem(DRAFT_STORAGE_KEY);
        if (!draftsJson) {
            return [];
        }
        const drafts = JSON.parse(draftsJson);
        // Sort by timestamp descending (newest first)
        return drafts.sort((a, b) => new Date(b.timestamp) - new Date(a.timestamp));
    } catch (error) {
        console.error('Error reading drafts from localStorage:', error?.message);
        return [];
    }
}

/**
 * Save a draft to localStorage
 * @param {Object} proposalData - The proposal session data to save
 * @param {string} draftName - Optional name for the draft
 * @returns {string} - The draft ID
 */
export function saveDraft(proposalData, draftName = null) {
    try {
        const drafts = getAllDrafts();
        
        // Generate draft ID
        const draftId = `draft_${Date.now()}_${Math.random().toString(36).substr(2, 9)}`;
        
        // Get business sector name for display
        const businessSectorId = proposalData?.steps?.['proposal.business-sector']?.business_sector;
        const sectorName = businessSectorId == 1 ? 'Seguros' : businessSectorId == 2 ? 'Financiamentos' : 'Desconhecido';
        
        // Get insurance type name if available
        let typeName = sectorName;
        if (businessSectorId == 1 && proposalData?.steps?.['proposal.insurance-type']) {
            const insuranceTypeId = proposalData.steps['proposal.insurance-type'].insurance;
            const typeNames = {
                1: 'Saúde e Hospitalização',
                2: 'Vida Habitação',
                3: 'Acidentes Pessoais',
                4: 'Vida Pleno'
            };
            typeName = `${sectorName} - ${typeNames[insuranceTypeId] || 'Desconhecido'}`;
        }
        
        const draft = {
            id: draftId,
            name: draftName || typeName,
            timestamp: new Date().toISOString(),
            data: proposalData
        };
        
        // Add to beginning of array
        drafts.unshift(draft);
        
        // Limit number of drafts
        if (drafts.length > MAX_DRAFTS) {
            drafts.splice(MAX_DRAFTS);
        }
        
        localStorage.setItem(DRAFT_STORAGE_KEY, JSON.stringify(drafts));
        return draftId;
    } catch (error) {
        console.error('Error saving draft to localStorage:', error?.message);
        throw error;
    }
}

/**
 * Get a specific draft by ID
 * @param {string} draftId - The draft ID
 * @returns {Object|null} - The draft data or null if not found
 */
export function getDraft(draftId) {
    try {
        const drafts = getAllDrafts();
        return drafts.find(draft => draft.id === draftId) || null;
    } catch (error) {
        console.error('Error getting draft from localStorage:', error?.message);
        return null;
    }
}

/**
 * Delete a draft by ID
 * @param {string} draftId - The draft ID to delete
 * @returns {boolean} - True if deleted, false if not found
 */
export function deleteDraft(draftId) {
    try {
        const drafts = getAllDrafts();
        const filteredDrafts = drafts.filter(draft => draft.id !== draftId);
        
        if (filteredDrafts.length === drafts.length) {
            return false; // Draft not found
        }
        
        localStorage.setItem(DRAFT_STORAGE_KEY, JSON.stringify(filteredDrafts));
        return true;
    } catch (error) {
        console.error('Error deleting draft from localStorage:', error?.message);
        return false;
    }
}

/**
 * Clear all drafts
 */
export function clearAllDrafts() {
    try {
        localStorage.removeItem(DRAFT_STORAGE_KEY);
    } catch (error) {
        console.error('Error clearing drafts from localStorage:', error?.message);
    }
}

/**
 * Check if localStorage is available
 * @returns {boolean}
 */
export function isLocalStorageAvailable() {
    try {
        const test = '__localStorage_test__';
        localStorage.setItem(test, test);
        localStorage.removeItem(test);
        return true;
    } catch (e) {
        return false;
    }
}

/**
 * Save draft with current session data and optional form data
 * @param {Object} formData - Optional form data to merge with session
 * @param {string} stepKey - Optional step key for the form data
 * @returns {Promise<string>} - The draft ID
 */
export async function saveDraftFromSession(formData = null, stepKey = null) {
    if (!isLocalStorageAvailable()) {
        throw new Error('O armazenamento local não está disponível.');
    }
    
    // Get current session data from server
    const response = await fetch(route('proposal.session-data'));
    if (!response.ok) {
        throw new Error('Erro ao obter dados da sessão.');
    }
    
    const sessionData = await response.json();
    
    // Merge form data if provided
    const proposalData = { ...sessionData };
    if (formData && stepKey) {
        proposalData.steps = {
            ...(sessionData.steps || {}),
            [stepKey]: formData
        };
    }
    
    return saveDraft(proposalData);
}

