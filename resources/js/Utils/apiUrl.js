/**
 * Get the base path for API calls
 * Handles both localhost (root) and server (subdirectory) environments
 * 
 * @returns {string} The base path (e.g., '' for root, '/app/public' for subdirectory)
 */
export function getBasePath() {
  // Method 1: Check base tag (most reliable)
  const baseTag = document.querySelector('base');
  const baseHref = baseTag ? baseTag.getAttribute('href') : '/';
  
  if (baseHref && baseHref !== '/' && baseHref !== '') {
    return baseHref.replace(/\/$/, ''); // Remove trailing slash
  }
  
  // Method 2: Check current pathname
  const currentPath = window.location.pathname;
  if (currentPath.includes('/app/public/')) {
    return '/app/public';
  }
  if (currentPath.startsWith('/app/public')) {
    return '/app/public';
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
 * // Returns: '/app/public/api/commissions/24/receipt' (on server)
 * // Returns: '/api/commissions/24/receipt' (on localhost)
 */
export function apiUrl(path) {
  // Ensure path starts with /
  const normalizedPath = path.startsWith('/') ? path : `/${path}`;
  const basePath = getBasePath();
  
  return basePath ? `${basePath}${normalizedPath}` : normalizedPath;
}


