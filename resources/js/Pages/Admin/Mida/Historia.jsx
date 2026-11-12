import { Head, useForm, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import Checkbox from "@/Components/Checkbox";
import InputError from "@/Components/InputError";
import { Button } from "@/Components/ui/button";
import { Card } from "@/Components/ui/v2";

/**
 * LF-1737 item 3 — Admin → «História da Mida» (CEO e SuperAdmin).
 *
 * Um texto da empresa (até 2000 caracteres) e uma fotografia. Com texto, a
 * Mida conta-o a quem lhe perguntar pela sua história, ao lado da origem; a
 * fotografia é dada como ligação. Preenchido depois do jantar de Natal.
 */
export default function Historia({ auth, text = "", hasPhoto = false, photoUrl = null, maxLength = 2000, photoMaxKb = 5120 }) {
    const { flash = {} } = usePage().props;
    const form = useForm({ text, photo: null, remove_photo: false });

    const submit = (event) => {
        event.preventDefault();
        form.post(route("admin.mida.history.update"), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => form.setData((data) => ({ ...data, photo: null, remove_photo: false })),
        });
    };

    return (
        <AuthenticatedLayout user={auth?.user}>
            <Head title="História da Mida" />
            <main className="mx-auto max-w-3xl space-y-6 p-4 sm:p-8">
                <div>
                    <h1 className="text-2xl font-bold text-fg-primary">História da Mida</h1>
                    <p className="mt-1 text-sm text-fg-secondary">
                        O que a Mida já viveu com a L&amp;F. Ela conta esta história só quando alguém lhe pergunta, a quem usa a Mida, ao lado da história de como nasceu.
                        Escreva só o que todas as pessoas no texto e na fotografia aceitaram partilhar.
                    </p>
                </div>
                {flash.success && <p role="status" className="rounded-lg bg-surface-positive-subtle p-3 text-sm text-fg-positive">{flash.success}</p>}
                <Card as="form" onSubmit={submit} title="Texto e fotografia">
                    <label htmlFor="mida-history-text" className="block text-sm font-bold text-fg-primary">Texto</label>
                    <textarea
                        id="mida-history-text"
                        rows={10}
                        maxLength={maxLength}
                        value={form.data.text}
                        onChange={(e) => form.setData("text", e.target.value)}
                        className="mt-1 w-full rounded-lg border-line text-sm text-fg-primary"
                    />
                    <p className="mt-1 text-xs text-fg-tertiary">{form.data.text.length}/{maxLength} caracteres. Vazio = a Mida não tem esta história.</p>
                    <InputError message={form.errors.text} className="mt-1" />

                    <div className="mt-5">
                        <label htmlFor="mida-history-photo" className="block text-sm font-bold text-fg-primary">Fotografia</label>
                        {hasPhoto && photoUrl && (
                            <img src={photoUrl} alt="Fotografia atual da História da Mida" className="mt-2 max-h-64 rounded-lg border border-line-subtle" />
                        )}
                        <input
                            id="mida-history-photo"
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            onChange={(e) => form.setData("photo", e.target.files?.[0] ?? null)}
                            className="mt-2 block text-sm text-fg-secondary"
                        />
                        <p className="mt-1 text-xs text-fg-tertiary">JPG, PNG ou WebP, até {Math.round(photoMaxKb / 1024)} MB. Fica guardada em privado.</p>
                        <InputError message={form.errors.photo} className="mt-1" />
                        {hasPhoto && (
                            <label className="mt-2 flex items-center gap-2 text-sm text-fg-secondary">
                                <Checkbox checked={form.data.remove_photo} onChange={(e) => form.setData("remove_photo", e.target.checked)} />
                                Retirar a fotografia
                            </label>
                        )}
                    </div>

                    <Button type="submit" className="mt-6" disabled={form.processing}>Guardar</Button>
                </Card>
            </main>
        </AuthenticatedLayout>
    );
}
