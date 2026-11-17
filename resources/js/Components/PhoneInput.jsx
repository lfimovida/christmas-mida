import React from 'react';
import PhoneInputLib from 'react-phone-number-input';
import 'react-phone-number-input/style.css';
import InputError from './InputError';
import { FaChevronDown } from 'react-icons/fa';

/**
 * Reusable PhoneInput component with customizable styling
 * All styles use Tailwind classes - no custom CSS required
 *
 * @example
 * // Basic usage with default styles
 * <div>
 *     <InputLabel htmlFor="phone" value="Contacto Telefónico *" />
 *     <PhoneInput
 *         value={phone}
 *         onChange={setPhone}
 *         error={errors.phone}
 *     />
 * </div>
 *
 * @example
 * // Custom styling - white background with blue focus
 * <div>
 *     <InputLabel htmlFor="phone" value="Phone Number" />
 *     <PhoneInput
 *         value={phone}
 *         onChange={setPhone}
 *         backgroundColor="bg-white"
 *         borderColor="border border-neutral-200"
 *         focusRingColor="focus:ring-blue-500"
 *         textColor="text-neutral-900"
 *     />
 * </div>
 *
 * @example
 * // Custom rounded corners
 * <div>
 *     <InputLabel htmlFor="phone" value="Phone" />
 *     <PhoneInput
 *         value={phone}
 *         onChange={setPhone}
 *         rounded="rounded-full"
 *         backgroundColor="bg-neutral-50"
 *     />
 * </div>
 */
export default function PhoneInput({
    // Value and change handlers
    value,
    onChange,

    // Error handling
    error = null,
    errorClassName = '',

    // PhoneInputLib props
    international = true,
    defaultCountry = 'PT',
    placeholder = '',
    disabled = false,

    // Customization props
    wrapperClassName = '',
    inputClassName = '',
    countrySelectClassName = '',

    // Style customization - Tailwind classes
    backgroundColor = null, // e.g., 'bg-white', 'bg-neutral-50', 'bg-secondary' (default)
    borderColor = null, // e.g., 'border-neutral-200', 'border-2'
    focusRingColor = null, // e.g., 'focus:ring-blue-500', 'focus:ring-accent' (default: 'focus:ring-accent')
    errorRingColor = null, // e.g., 'focus:ring-red-500', 'focus:ring-error' (default: 'focus:ring-error')
    textColor = null, // e.g., 'text-neutral-900', 'text-black' (default: 'text-neutral-900')
    rounded = null, // e.g., 'rounded-lg', 'rounded-full' (default: 'rounded-full')

    // Other props passed to PhoneInputLib
    ...phoneInputProps
}) {
    // Build wrapper classes with default: w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all
    const wrapperClasses = [
        // LF-100860: o padding vertical fica no campo e não na caixa, para que
        // um toque em qualquer ponto da caixa foque o número (era 24 px de alvo
        // dentro de uma caixa de 40+). O aspeto da caixa não muda.
        'flex',
        'w-full',
        'px-4',
        'py-0',
        'min-h-10',
        // Estilo único dos campos (LF-100369 F5): pílula, #F5F5F5, borda escura
        // + anel dourado no foco.
        rounded || 'rounded-full',
        backgroundColor || 'bg-neutral-50',
        textColor || 'text-neutral-900',
        // Show error ring if error exists, otherwise no border
        error ? 'border border-danger' : 'border border-transparent focus-within:border-neutral-800',
        'focus-within:outline-none',
        'focus-within:ring-2',
        error ? (errorRingColor || 'focus-within:ring-accent') : (focusRingColor || 'focus-within:ring-accent'),
        'transition-all',
        // Only apply custom borderColor if no error (error border takes precedence)
        !error && borderColor,
        wrapperClassName,
    ].filter(Boolean).join(' ');

    // Build input classes
    const inputClasses = [
        'flex-1',
        'border-none',
        'bg-transparent',
        textColor || 'text-neutral-900',
        'px-0',
        'py-2',
        'text-base',
        'min-w-0',
        'focus:outline-none',
        'focus:bg-transparent',
        'focus:ring-0',
        'focus:border-none',
        'focus-visible:outline-none',
        inputClassName,
    ].filter(Boolean).join(' ');

    // Build country select classes
    const countrySelectClasses = [
        'relative',
        'flex',
        'items-center',
        'justify-start',
        'bg-transparent',
        'border-none',
        'cursor-pointer',
        'py-0',
        'px-0',
        'pr-2',
        'min-w-[85px]',
        'flex-shrink-0',
        'gap-1.5',
        'hover:bg-black/5',
        'transition-colors',
        'duration-150',
        countrySelectClassName,
    ].filter(Boolean).join(' ');

    return (
        <div className="flex flex-col">
            <div className={wrapperClasses}>
                <PhoneInputLib
                    international={international}
                    defaultCountry={defaultCountry}
                    value={value}
                    onChange={onChange}
                    disabled={disabled}
                    className="flex items-stretch w-full"
                    countrySelectProps={{
                        arrowComponent: () => <FaChevronDown className="text-neutral-900 flex-shrink-0 opacity-70 text-xs ml-2 transition-opacity hover:opacity-100" />,
                        className: countrySelectClasses,
                        ...phoneInputProps.countrySelectProps,
                    }}
                    numberInputProps={{
                        className: inputClasses,
                        placeholder: placeholder,
                        ...phoneInputProps.numberInputProps,
                    }}
                    {...phoneInputProps}
                />
            </div>

            {error && (
                <InputError
                    message={error}
                    className={`${errorClassName}`}
                />
            )}
        </div>
    );
}
