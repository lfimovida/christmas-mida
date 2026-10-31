import { useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';

/**
 * LF-1493 — cartão de visita do agente (PNG/JPG/WebP ou PDF, até 5 MB).
 * O ficheiro está em disco privado: a pré-visualização e a abertura vão pela
 * rota autenticada business-card.show, nunca por um URL público.
 */
export default function BusinessCardField({ userId, has = false, canManage = false, errors = {}, className = '' }) {
    const inputRef = useRef(null);
    const [busy, setBusy] = useState(false);
    const [version, setVersion] = useState(0);
    const url = route('business-card.show', userId) + `?v=${version}`;

    const upload = (event) => {
        const file = event.target.files?.[0];
        if (!file) return;
        setBusy(true);
        router.post(route('business-card.store', userId), { business_card: file }, {
            forceFormData: true,
            preserveScroll: true,
            onFinish: () => {
                setBusy(false);
                setVersion((v) => v + 1);
                if (inputRef.current) inputRef.current.value = '';
            },
        });
    };

    const remove = () => {
        if (!window.confirm('Remover o cartão de visita?')) return;
        setBusy(true);
        router.delete(route('business-card.destroy', userId), {
            preserveScroll: true,
            onFinish: () => setBusy(false),
        });
    };

    return (
        <section className={className} aria-labelledby="business-card-title">
            <h3 id="business-card-title" className="text-lg font-medium text-neutral-900">Cartão de visita</h3>
            <p className="mt-1 text-sm text-neutral-600">
                Imagem (PNG, JPG ou WebP) ou PDF, até 5 MB. Visível para si e para a gestão da sua equipa.
            </p>

            {has ? (
                <div className="mt-4 flex flex-col gap-3">
                    <img
                        src={url}
                        alt="Cartão de visita"
                        className="max-h-64 w-auto max-w-full rounded-lg border border-neutral-200 object-contain"
                        onError={(e) => { e.currentTarget.style.display = 'none'; }}
                    />
                    <a href={url} target="_blank" rel="noopener noreferrer" className="text-sm font-medium text-neutral-900 underline">
                        Abrir o cartão de visita (se for PDF, abre aqui)
                    </a>
                </div>
            ) : (
                <p className="mt-4 text-sm text-neutral-600">Ainda não foi carregado nenhum cartão de visita.</p>
            )}

            {canManage && (
                <div className="mt-4 flex flex-wrap items-center gap-3">
                    <input
                        ref={inputRef}
                        type="file"
                        accept="image/png,image/jpeg,image/webp,application/pdf"
                        className="hidden"
                        onChange={upload}
                        aria-label="Ficheiro do cartão de visita"
                    />
                    <PrimaryButton type="button" disabled={busy} onClick={() => inputRef.current?.click()}>
                        {busy ? 'A enviar...' : has ? 'Substituir' : 'Carregar'}
                    </PrimaryButton>
                    {has && (
                        <SecondaryButton type="button" disabled={busy} onClick={remove}>Remover</SecondaryButton>
                    )}
                </div>
            )}
            {errors.business_card && (
                <p className="mt-2 text-sm text-red-600" role="alert">{errors.business_card}</p>
            )}
        </section>
    );
}
