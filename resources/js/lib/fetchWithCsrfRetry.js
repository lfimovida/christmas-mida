/**
 * Fetch wrapper with automatic CSRF token refresh on 419 errors
 *
 * This function wraps the native fetch() API and automatically:
 * - Includes the CSRF token in headers (from the `XSRF-TOKEN` COOKIE — never
 *   from the `<meta name="csrf-token">` tag, which freezes at page load and
 *   goes stale the moment Laravel rotates the session token; see LF-1149 and
 *   `lib/csrfToken.js`)
 * - Detects 419 (Page Expired) errors
 * - Refreshes the CSRF cookie and retries the request once
 * - Falls back to page reload if token refresh fails
 *
 * @param {string|Request} url - The URL or Request object to fetch
 * @param {RequestInit} options - Fetch options (same as native fetch)
 * @param {Object} retryOptions - Optional retry configuration
 * @param {Function} retryOptions.onRetry - Callback called when retrying (for toast notifications)
 * @param {Function} retryOptions.onRetryFailed - Callback called when retry fails (for toast notifications)
 * @returns {Promise<Response>} The fetch response
 */
import { csrfHeaders, refreshCsrfToken } from './csrfToken';

export async function fetchWithCsrfRetry(url, options = {}, retryOptions = {}) {
    const { onRetry, onRetryFailed } = retryOptions;

    // Ensure headers object exists
    const headers = new Headers(options.headers || {});

    // Add the CSRF token to the headers if not already present
    const initial = csrfHeaders();
    if (initial['X-XSRF-TOKEN'] && !headers.has('X-XSRF-TOKEN')) {
        headers.set('X-XSRF-TOKEN', initial['X-XSRF-TOKEN']);
    }

    // Create options with updated headers
    const fetchOptions = {
        ...options,
        headers: headers,
        credentials: options.credentials || 'include', // Ensure cookies are sent
    };

    // Make the initial request
    let response = await fetch(url, fetchOptions);

    // Check for 419 CSRF token expired error
    if (response.status === 419) {
        console.warn('CSRF token expired, attempting to refresh...');

        // Notify about retry if callback provided
        if (onRetry) {
            onRetry();
        }

        // Try to refresh the CSRF cookie
        const newToken = await refreshCsrfToken();

        if (newToken) {
            // Update headers with new token
            headers.set('X-XSRF-TOKEN', newToken);
            fetchOptions.headers = headers;

            // Retry the request with the new token
            console.warn('CSRF token refreshed, retrying request...');
            response = await fetch(url, fetchOptions);

            // If still 419 after refresh, something is wrong
            if (response.status === 419) {
                console.error('CSRF token refresh failed, still getting 419 error');
                if (onRetryFailed) {
                    onRetryFailed();
                } else {
                    // Default fallback: reload page after delay
                    setTimeout(() => {
                        window.location.reload();
                    }, 1500);
                }
            }
        } else {
            // Token refresh failed
            console.error('Failed to refresh CSRF token');
            if (onRetryFailed) {
                onRetryFailed();
            } else {
                // Default fallback: reload page after delay
                setTimeout(() => {
                    window.location.reload();
                }, 1500);
            }
        }
    }

    return response;
}
