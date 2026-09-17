import React from 'react';

// Every homepage pop-up identifies the client the same way (LF-100239): policy
// number, full name and phone. Real Vida sends no phone, so many clients have
// none — the line stays and says so, instead of looking like a forgotten field.

// 912345678 → "912 345 678"; anything else (international, odd lengths) as typed.
export function formatPhone(phone) {
    const raw = String(phone ?? '').trim();
    const digits = raw.replace(/\D/g, '');
    return digits.length === 9 ? digits.replace(/(\d{3})(\d{3})(\d{3})/, '$1 $2 $3') : raw;
}

export function PhoneLine({ phone, className = '' }) {
    if (!phone || !String(phone).trim()) {
        return <p className={`text-sm opacity-90 italic ${className}`}>Sem contacto registado</p>;
    }
    return (
        <p className={`text-sm ${className}`}>
            Contacto:{' '}
            <a href={`tel:${String(phone).replace(/[^\d+]/g, '')}`} className="font-bold underline underline-offset-2">
                {formatPhone(phone)}
            </a>
        </p>
    );
}

export default function PopupClientDetails({ number, name, phone }) {
    return (
        <div className="mt-4">
            <p className="text-base sm:text-lg font-medium">
                Apólice n.º <span className="font-extrabold">{number || '—'}</span>
            </p>
            <p className="mt-1 text-lg sm:text-xl font-bold break-words">{name || 'Nome não disponível'}</p>
            <PhoneLine phone={phone} className="mt-1" />
        </div>
    );
}
