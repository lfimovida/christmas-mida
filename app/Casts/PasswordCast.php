<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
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

        // Check if the password is already hashed (bcrypt hashes start with $2y$)
        // or if it's the same as the existing value
        if ($this->isAlreadyHashed($value)) {
            // If it's already hashed, check if it's different from the current value
            // If it's the same hash, return the original to avoid unnecessary updates
            $originalValue = $attributes[$key] ?? null;
            if ($originalValue === $value) {
                // Return the original value to prevent marking as dirty
                return $originalValue;
            }
            
            // If it's a different hash, log a warning and return as-is
            // (this shouldn't happen, but if it does, we don't want to double-hash)
            \Illuminate\Support\Facades\Log::warning('Password cast received already-hashed password', [
                'user_id' => $model->id ?? null,
                'user_email' => $model->email ?? null,
            ]);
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

