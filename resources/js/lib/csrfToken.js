/**
 * CSRF Token Utility Functions
 * Handles getting and refreshing CSRF tokens for Laravel applications
 */

/**
 * Gets the current CSRF token from the meta tag
 * @returns {string|null} The CSRF token or null if not found
 */
export function getCsrfToken() {
    const metaTag = document.querySelector('meta[name="csrf-token"]');
    return metaTag ? metaTag.getAttribute('content') : null;
}

/**
 * Updates the CSRF token in the meta tag
 * @param {string} newToken - The new CSRF token to set
 */
export function updateCsrfTokenMeta(newToken) {
    const metaTag = document.querySelector('meta[name="csrf-token"]');
    if (metaTag) {
        metaTag.setAttribute('content', newToken);
    }
}

/**
 * Refreshes the CSRF token by fetching the current page and extracting the new token
 * @returns {Promise<string|null>} The new CSRF token or null if refresh failed
 */
export async function refreshCsrfToken() {
    try {
        // First, call sanctum/csrf-cookie to refresh the cookie
        const csrfCookieUrl = route('sanctum.csrf-cookie');
        await fetch(csrfCookieUrl, {
            method: 'GET',
            credentials: 'include',
        });

        // Then fetch the current page to get the new token from the meta tag
        const currentUrl = window.location.href;
        const response = await fetch(currentUrl, {
            method: 'GET',
            credentials: 'include',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (!response.ok) {
            console.error('Failed to fetch page for CSRF token refresh');
            return null;
        }

        // Parse the HTML response to extract the CSRF token
        const html = await response.text();
        const parser = new DOMParser();
        const doc = parser.parseFromString(html, 'text/html');
        const metaTag = doc.querySelector('meta[name="csrf-token"]');
        
        if (!metaTag) {
            console.error('CSRF token meta tag not found in response');
            return null;
        }

        const newToken = metaTag.getAttribute('content');
        if (!newToken) {
            console.error('CSRF token value not found in meta tag');
            return null;
        }

        // Update the meta tag in the current page
        updateCsrfTokenMeta(newToken);
        
        return newToken;
    } catch (error) {
        console.error('Error refreshing CSRF token:', error);
        return null;
    }
}
