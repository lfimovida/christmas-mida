<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use App\Support\PasswordRehashAuthorization;
use Illuminate\Support\Facades\Hash;

/**
 * Custom password cast that prevents rehashing already-hashed passwords.
 * 
 * This prevents the issue where Laravel's default 'hashed' cast would
 * rehash passwords that are already hashed (like during login when the
 * password field might be touched but not actually changed).
 */
class PasswordCast implements CastsAttributes
{
    /**
     * Transform the attribute from the underlying model values.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @param  string  $key
     * @param  mixed  $value
     * @param  array  $attributes
     * @return string
     */
    public function get($model, $key, $value, $attributes)
    {
        return $value;
    }

    /**
     * Transform the attribute to its underlying model values.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @param  string  $key
     * @param  mixed  $value
     * @param  array  $attributes
     * @return string
     */
    public function set($model, $key, $value, $attributes)
    {
        // If value is null or empty, return as-is (don't hash empty passwords)
        if (empty($value)) {
            return $value;
        }

        // CRITICAL: Check if the password is already hashed (bcrypt hashes start with $2y$, $2a$, $2b$)
        if ($this->isAlreadyHashed($value)) {
            // Password is already hashed - NEVER rehash it
            $originalValue = $attributes[$key] ?? null;
            
            // Allow legitimate password changes from password reset and password update routes
            $route = request()?->route()?->getName() ?? 'unknown';
            $isLegitimatePasswordChange = in_array($route, ['password.store', 'password.update']);
            
            // If setting to the same hash as original, return original to prevent dirty state
            if ($originalValue && $originalValue === $value) {
                return $originalValue;
            }
            
            // If setting to a different hash but it's still a hash, check if it's legitimate
            if ($originalValue && $this->isAlreadyHashed($originalValue) && $originalValue !== $value) {
                // Rehash do login (LF-100334): a mesma password, verificada pelo
                // provider de autenticação, com o custo actual. Só este hash.
                if (PasswordRehashAuthorization::allows($model, $value)) {
                    return $value;
                }

                // Allow hash replacement if it's a legitimate password change
                if ($isLegitimatePasswordChange) {
                    \Illuminate\Support\Facades\Log::info('PasswordCast: Allowing legitimate password change', [
                        'user_id' => $model->id ?? null,
                        'user_email' => $model->email ?? null,
                        'route' => $route,
                    ]);
                    return $value; // Allow the new hash for legitimate password changes
                }
                
                // Block suspicious hash replacement
                \Illuminate\Support\Facades\Log::error('PasswordCast: Blocked attempt to replace hash with different hash', [
                    'user_id' => $model->id ?? null,
                    'user_email' => $model->email ?? null,
                    'original_prefix' => substr($originalValue, 0, 7),
                    'new_prefix' => substr($value, 0, 7),
                    'route' => $route,
                ]);
                return $originalValue; // Return original to prevent change
            }
            
            // If no original value exists, but value is already hashed, return as-is
            return $value;
        }

        // Password is plain text, hash it
        return Hash::make($value);
    }

    /**
     * Check if a value is already a bcrypt hash.
     *
     * @param  mixed  $value
     * @return bool
     */
    protected function isAlreadyHashed($value): bool
    {
        // Bcrypt hashes start with $2y$, $2a$, $2b$ and are 60 characters long
        return is_string($value) 
            && strlen($value) === 60 
            && str_starts_with($value, '$2');
    }
}

