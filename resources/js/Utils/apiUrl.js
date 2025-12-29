/**
 * Get the base path for API calls
 * Handles both localhost (root) and server (subdirectory) environments
 * 
 * @returns {string} The base path (e.g., '' for root, '/subdirectory' for subdirectory)
 */
export function getBasePath() {
  // Check base tag (most reliable)
  const baseTag = document.querySelector('base');
  const baseHref = baseTag ? baseTag.getAttribute('href') : '/';
  
  if (baseHref && baseHref !== '/' && baseHref !== '') {
    return baseHref.replace(/\/$/, ''); // Remove trailing slash
  }
  
  // Default: no base path (root)
  return '';
}

/**
 * Construct an API URL with the correct base path
 * 
 * @param {string} path - The API path (e.g., '/api/commissions/24/receipt')
 * @returns {string} The full API URL with base path
 * 
 * @example
 * apiUrl('/api/commissions/24/receipt')
 * // Returns: '/api/commissions/24/receipt' (at root domain)
 * // Returns: '/subdirectory/api/commissions/24/receipt' (if base path is set)
 */
export function apiUrl(path) {
  // Ensure path starts with /
  const normalizedPath = path.startsWith('/') ? path : `/${path}`;
  const basePath = getBasePath();
  
  return basePath ? `${basePath}${normalizedPath}` : normalizedPath;
}



