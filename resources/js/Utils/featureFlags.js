/**
 * Check if god mode is enabled via URL parameter
 * @returns {boolean} true if mode=god is present in URL
 */
export function isGodMode() {
    if (typeof window === 'undefined') {
        return false;
    }
    const urlParams = new URLSearchParams(window.location.search);
    return urlParams.get('mode') === 'god';
}


