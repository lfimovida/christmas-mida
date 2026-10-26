/**
 * Utility functions for managing proposal drafts in localStorage
 *
 * LF-100557 — os rascunhos guardam dados de clientes (NIF, CC, respostas de
 * saúde) e vivem no browser, que pode ser partilhado por várias pessoas
 * (escritório, equipa). Por isso cada rascunho leva o id de quem o guardou e
 * só esse utilizador o vê, restaura ou apaga; um rascunho sem dono (os
 * anteriores a esta correção) não é de ninguém. O dono é o `authUserId` dos
 * props partilhados da página actual — vem da sessão do servidor, não de nada
 * que se escreva no browser. `syncDraftsWithSession` (chamado em app.jsx a
 * cada página) apaga os rascunhos de quem já não está na sessão: ao sair, com
 * a sessão expirada (página de entrada) ou ao entrar com outra conta.
 */
import { getLivePageProps } from '@/lib/livePageProps';
import { isRestoringFromHistory } from '@/lib/historyGuard';

const DRAFT_STORAGE_KEY = 'proposal_drafts';
const MAX_DRAFTS = 50; // Limit number of drafts to prevent storage issues

/** Quem está na sessão agora (id numérico), ou null. */
function currentOwnerId() {
    const id = getLivePageProps()?.authUserId;
    return id === undefined || id === null ? null : id;
}

const isOwnedBy = (draft, ownerId) =>
    ownerId !== null && draft && draft.userId !== undefined && draft.userId !== null
    && String(draft.userId) === String(ownerId);

/** Todos os rascunhos guardados neste browser, de qualquer dono (uso interno). */
function readStoredDrafts() {
    const draftsJson = localStorage.getItem(DRAFT_STORAGE_KEY);
    if (!draftsJson) {
        return [];
    }
    const drafts = JSON.parse(draftsJson);
    return Array.isArray(drafts) ? drafts : [];
}

/**
 * Get the current user's drafts from localStorage
 * @param {number|string|null} [ownerId] quem está na sessão; por omissão o
 *   `authUserId` da página actual. Uma página passa o seu próprio prop
 *   (`usePage().props.authUserId`), que existe já no primeiro render.
 */
export function getAllDrafts(ownerId = currentOwnerId()) {
    try {
        const drafts = readStoredDrafts().filter((draft) => isOwnedBy(draft, ownerId));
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
        const ownerId = currentOwnerId();
        if (ownerId === null) {
            throw new Error('Sessão não identificada. Inicie sessão novamente.');
        }
        // Só os rascunhos do próprio: o que for de outra pessoa não volta a ser escrito.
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
            userId: ownerId,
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
 * @param {number|string|null} [ownerId] ver getAllDrafts
 * @returns {boolean} - True if deleted, false if not found
 */
export function deleteDraft(draftId, ownerId = currentOwnerId()) {
    try {
        const drafts = getAllDrafts(ownerId);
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
 * LF-100557 — deixa no browser só os rascunhos de quem está na sessão agora.
 *
 * Sem ninguém na sessão (saiu, ou a sessão expirou e está na página de
 * entrada) apaga todos. Com alguém, apaga os de outra pessoa e os antigos sem
 * dono (anteriores ao LF-100557: o dono é desconhecido, ninguém os pode ver).
 *
 * @param {number|string|null|undefined} authUserId o `authUserId` da página
 * @returns {number} quantos rascunhos foram apagados
 */
export function syncDraftsWithSession(authUserId) {
    try {
        const stored = readStoredDrafts();
        if (stored.length === 0) {
            return 0;
        }
        const ownerId = authUserId === undefined || authUserId === null ? null : authUserId;
        if (ownerId === null) {
            localStorage.removeItem(DRAFT_STORAGE_KEY);
            return stored.length;
        }
        const kept = stored.filter((draft) => isOwnedBy(draft, ownerId));
        if (kept.length === stored.length) {
            return 0;
        }
        localStorage.setItem(DRAFT_STORAGE_KEY, JSON.stringify(kept));
        return stored.length - kept.length;
    } catch (error) {
        // JSON corrompido também cai aqui: sem forma de saber o dono, apaga-se.
        console.error('Error syncing drafts with session:', error?.message);
        clearAllDrafts();
        return 0;
    }
}

/**
 * LF-100557 — corre `syncDraftsWithSession` agora e a cada página nova.
 *
 * Só com os props partilhados presentes (a chave `authUserId`, como no
 * livePageProps): uma página sem eles (Errors/Private404) não diz quem está na
 * sessão e não pode apagar nada. Sair chega com `authUserId: null` e apaga.
 *
 * LF-100558 — uma página que o Voltar restaura do histórico também não diz
 * quem está na sessão: os props são os de quando foi guardada. B a voltar à
 * página de entrada (`authUserId: null`) ou a uma página de A apagava os
 * rascunhos de B. Essas são ignoradas (`isRestored`, da guarda do histórico);
 * a primeira sincronização usa a página que o servidor mandou e corre sempre.
 *
 * @param {{getProps: () => object, subscribe: (cb: () => void) => () => void, isRestored?: () => boolean}} store
 * @returns {() => void} cancelamento
 */
export function installDraftSessionSync({ getProps, subscribe, isRestored = isRestoringFromHistory }) {
    const sync = () => {
        const props = getProps();
        if (props && typeof props === 'object' && 'authUserId' in props) {
            syncDraftsWithSession(props.authUserId);
        }
    };
    sync();
    return subscribe(() => {
        if (!isRestored()) sync();
    });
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

