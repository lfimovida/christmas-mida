import { Head } from "@inertiajs/react";
import { formatDocumentTitle } from '@/lib/pageTitle';

/**
 * Reusable SEO component that handles meta tags, Open Graph, and Twitter Card tags
 * 
 * @param {string} title - Page title
 * @param {string} description - Meta description (150-160 characters recommended)
 * @param {string} canonical - Canonical URL (optional, defaults to current URL)
 * @param {string} ogImage - Open Graph image URL (optional)
 * @param {boolean} noindex - Add robots noindex tag (default: false)
 * @param {string} ogType - Open Graph type (default: "website")
 */
export default function SeoHead({
    title,
    description,
    canonical,
    ogImage,
    noindex = false,
    ogType = "website",
}) {
    // Get base URL
    const baseUrl = typeof window !== 'undefined' ? window.location.origin : '';
    
    // Get base path from base tag if exists
    const getBasePath = () => {
        if (typeof window === 'undefined') return '';
        const baseTag = document.querySelector('base');
        const baseHref = baseTag ? baseTag.getAttribute('href') : '/';
        if (baseHref && baseHref !== '/' && baseHref !== '') {
            return baseHref.replace(/\/$/, '');
        }
        return '';
    };

    const basePath = getBasePath();
    const fullBaseUrl = basePath ? `${baseUrl}${basePath}` : baseUrl;
    
    // Construct canonical URL.
    // LF-100369 G5 — uma página noindex sem canonical explícito não publica o
    // próprio URL: nas páginas com token (RGPD, escolha de banco, documentos)
    // era o token que ia parar ao canonical e ao og:url.
    const canonicalUrl = canonical
        ? (canonical.startsWith('http') ? canonical : `${fullBaseUrl}${canonical.startsWith('/') ? canonical : `/${canonical}`}`)
        : (noindex || typeof window === 'undefined' ? '' : `${window.location.origin}${window.location.pathname}`);

    // Default OG image
    // LF-100369 G6 — imagem de partilha 1200×630 (o logótipo 948×588 cortava mal).
    const defaultOgImage = `${fullBaseUrl}/img/og-default.png`;
    const ogImageUrl = ogImage 
        ? (ogImage.startsWith('http') ? ogImage : `${fullBaseUrl}${ogImage.startsWith('/') ? ogImage : `/${ogImage}`}`)
        : defaultOgImage;

    // App name from config or default
    const appName = import.meta.env.VITE_APP_NAME || 'Grupo L&F';
    
    // Full title for meta tags (og:title, twitter:title)
    // LF-1728 — mesmo formato do separador: nome primeiro, marca no fim.
    const fullTitle = formatDocumentTitle(title, appName);

    return (
        <Head>
            {/* Basic Meta Tags */}
            {/* Pass just the page title - Inertia's title formatter will add app name */}
            {title && <title>{title}</title>}
            {description && <meta name="description" content={description} />}
            
            {/* Robots Meta Tag */}
            {noindex && <meta name="robots" content="noindex, nofollow" />}
            
            {/* Canonical URL */}
            {canonicalUrl && <link rel="canonical" href={canonicalUrl} />}

            {/* Open Graph Tags */}
            <meta property="og:type" content={ogType} />
            <meta property="og:title" content={fullTitle} />
            {description && <meta property="og:description" content={description} />}
            <meta property="og:image" content={ogImageUrl} />
            {canonicalUrl && <meta property="og:url" content={canonicalUrl} />}
            <meta property="og:site_name" content={appName} />

            {/* Twitter Card Tags */}
            <meta name="twitter:card" content="summary_large_image" />
            <meta name="twitter:title" content={fullTitle} />
            {description && <meta name="twitter:description" content={description} />}
            <meta name="twitter:image" content={ogImageUrl} />
        </Head>
    );
}




