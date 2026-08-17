import { useState, useEffect } from 'react';

/**
 * UserAvatar Component
 *
 * Displays a user's avatar image with a consistent fallback:
 * - Shows the user photo whenever there is one (and it loads)
 * - Falls back to the initials of the first and last name
 *
 * @param {string} photo - User's photo URL/path
 * @param {string} name - User's name (for the initials fallback)
 * @param {string} className - Additional CSS classes
 * @param {string|object} size - Size variant: 'sm', 'md', 'lg', 'xl' or custom className
 * @param {string} textClass - Font size for the initials; must be tuned to `size`
 *                             so two letters fit inside the circle
 */

// "Paulo Reis" -> "PR"; "RUI ALBERTO DA SILVA MORAIS" -> "RM"; "Ana" -> "A".
// Particles ("de", "da", "dos"…) are ignored so the second letter is a real
// surname and not a preposition.
const PARTICLES = ['de', 'da', 'do', 'das', 'dos', 'e', 'di', 'del', 'van', 'von'];

function getInitials(name) {
    const parts = String(name || '')
        .replace(/[,.]/g, ' ')
        .split(/\s+/)
        .filter((part) => part && !PARTICLES.includes(part.toLowerCase()));

    if (parts.length === 0) return '?';
    if (parts.length === 1) return parts[0].charAt(0).toUpperCase();

    return (parts[0].charAt(0) + parts[parts.length - 1].charAt(0)).toUpperCase();
}

export default function UserAvatar({ photo, name = '', className = '', size = 'md', textClass = 'text-sm sm:text-base' }) {
    // Size variants
    const sizeClasses = {
        sm: 'w-12 h-12 sm:w-14 sm:h-14',
        md: 'w-20 h-20',
        lg: 'w-24 h-24',
        xl: 'w-36 h-36',
    };

    const baseSize = typeof size === 'string' && sizeClasses[size] ? sizeClasses[size] : size;
    const sizeClass = baseSize || sizeClasses.md;

    // A broken photo URL must not leave an empty circle — fall through to the
    // initials instead.
    const [photoFailed, setPhotoFailed] = useState(false);
    useEffect(() => setPhotoFailed(false), [photo]);

    const initials = getInitials(name);

    // Photo takes priority whenever it is available and loads.
    if (photo && !photoFailed) {
        const photoSrc = photo.startsWith('/storage/') || photo.startsWith('http') || photo.startsWith('/img')
            ? photo
            : `/storage/${photo}`;

        return (
            <img
                src={photoSrc}
                alt={name || 'User'}
                className={`${sizeClass} rounded-full object-cover ${className}`}
                onError={() => setPhotoFailed(true)}
            />
        );
    }

    // Fallback: initials of the first and last name.
    return (
        <div
            title={name || undefined}
            className={`${sizeClass} shrink-0 rounded-full bg-primary-light border-2 border-primary flex items-center justify-center text-primary font-bold leading-none ${textClass} ${className}`}
        >
            {initials}
        </div>
    );
}
