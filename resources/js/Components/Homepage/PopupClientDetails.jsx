import React from 'react';
import { router } from '@inertiajs/react';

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

// «Acede ao processo» (LF-100240): straight to the policy the pop-up is about.
// `url` comes from the server — the policy's page, or "Apólices em Risco"
// searched for that number when the platform does not know the policy. A real
// link (not a button) so a middle click opens a tab; a plain click runs
// `onOpen` first (the pop-up marks itself seen) and stays in the SPA.
export function ProcessLink({ url, onOpen, className = '', variant = 'primary' }) {
    if (!url) return null;

    const open = (e) => {
        if (e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return;
        e.preventDefault();
        onOpen?.();
        router.visit(url);
    };

    return (
        // LF-100369 F3 — é a acção útil do pop-up: botão cheio. O «Fechar» ao
        // lado passou a contorno (era o cheio, e a acção ficava a branco).
        <a href={url} onClick={open} className={`${variant === 'secondary'
            ? 'border-2 border-neutral-900 text-neutral-900 hover:bg-neutral-900/10'
            : 'bg-black text-white hover:bg-black/80'} rounded-full font-bold transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 focus-visible:ring-offset-2 ${className}`}>
            Acede ao processo
        </a>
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
