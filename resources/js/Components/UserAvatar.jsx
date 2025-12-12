/**
 * UserAvatar Component
 * 
 * Displays a user's avatar image with a consistent fallback:
 * - Shows user photo if available
 * - Falls back to primary color background with first letter in white
 * 
 * @param {string} photo - User's photo URL/path
 * @param {string} name - User's name (for fallback initial)
 * @param {string} className - Additional CSS classes
 * @param {string|object} size - Size variant: 'sm', 'md', 'lg', 'xl' or custom className
 */
export default function UserAvatar({ photo, name = '', className = '', size = 'md' }) {
    // Size variants
    const sizeClasses = {
        sm: 'w-12 h-12 sm:w-14 sm:h-14',
        md: 'w-20 h-20',
        lg: 'w-24 h-24',
        xl: 'w-36 h-36',
    };

    const baseSize = typeof size === 'string' && sizeClasses[size] ? sizeClasses[size] : size;
    const sizeClass = baseSize || sizeClasses.md;
    
    // Get first letter for fallback
    const initial = name?.charAt(0)?.toUpperCase() || '?';

    // If photo exists, show image
    if (photo) {
        const photoSrc = photo.startsWith('/storage/') || photo.startsWith('http') || photo.startsWith('/img') 
            ? photo 
            : `/storage/${photo}`;
        
        return (
            <img
                src={photoSrc}
                alt={name || 'User'}
                className={`${sizeClass} rounded-full object-cover ${className}`}
                onError={(e) => {
                    // Hide image and show fallback (handled by parent if needed)
                    e.target.style.display = 'none';
                }}
            />
        );
    }

    // Fallback: primary color background with first letter in black
    // Using primary-light for visibility since primary is dark
    return (
        <div
            className={`${sizeClass} rounded-full bg-primary-light border-2 border-primary flex items-center justify-center text-black font-bold ${className}`}
        >
            {initial}
        </div>
    );
}

