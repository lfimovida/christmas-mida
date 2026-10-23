import { Dialog, DialogPanel, Transition, TransitionChild } from '@headlessui/react';
import { cn } from '@/lib/utils';

// O modal partilhado (LF-100369 B4). Todos os overlays da plataforma passam por
// aqui (ou pelo `ui/dialog`/`ui/sheet` do Radix): o Headless UI dá
// role="dialog" + aria-modal, prende o Tab lá dentro, fecha com Esc e devolve
// o foco a quem o abriu. A guarda tests/js/designTokensGuard recusa overlays
// `fixed inset-0` feitos à mão fora dos primitivos.
//
// • `labelledBy`: id do título, para o diálogo ter nome (aria-labelledby);
// • `onEscape`: o que o Esc faz num modal não fechável. Um clique fora não faz
//   nada nesse modal: o Headless UI chama o mesmo `onClose` para os dois, e um
//   toque por engano no fundo escuro (comum no telemóvel) não pode valer como
//   resposta — no ContactPreferenceModal gravava «não quero ser contactado».;
// • `initialFocus`: ref do elemento que recebe o foco ao abrir;
// • `panelClassName`: largura/padding/altura do painel, se o conteúdo precisar.
// Com `prefers-reduced-motion` não há animação (motion-reduce:).
/**
 * O Headless UI chama `onClose` tanto no Esc como no clique fora. Num modal
 * fechável os dois fecham. Num modal NÃO fechável o clique fora é ignorado e
 * só o Esc corre `onEscape` (pelo teclado, onde se distinguem).
 */
export function modalCloseHandlers({ closeable, onClose, onEscape }) {
    return {
        onDialogClose: () => {
            if (closeable) onClose();
        },
        onKeyDown: (e) => {
            if (!closeable && onEscape && e.key === 'Escape') {
                e.preventDefault();
                onEscape();
            }
        },
    };
}

export default function Modal({
    children,
    show = false,
    maxWidth = '2xl',
    closeable = true,
    onClose = () => {},
    labelledBy,
    describedBy,
    onEscape,
    initialFocus,
    panelClassName = '',
    zIndex = 'z-50',
}) {
    // O Headless UI calcula o aria-labelledby a partir de um <DialogTitle> e
    // deita fora o que se lhe passa: o diálogo ficava sem nome (medido no
    // modalA11y). As páginas dão o id do seu próprio título, por isso o
    // atributo é posto aqui, no elemento com role="dialog".
    const nameDialog = (el) => {
        if (!el) return;
        if (labelledBy) el.setAttribute('aria-labelledby', labelledBy);
        if (describedBy) el.setAttribute('aria-describedby', describedBy);
    };

    const { onDialogClose: close, onKeyDown } = modalCloseHandlers({ closeable, onClose, onEscape });

    const maxWidthClass = {
        sm: 'sm:max-w-sm',
        md: 'sm:max-w-md',
        lg: 'sm:max-w-lg',
        xl: 'sm:max-w-xl',
        '2xl': 'sm:max-w-2xl',
        '3xl': 'sm:max-w-3xl',
        '4xl': 'sm:max-w-4xl',
        '5xl': 'sm:max-w-5xl',
        '6xl': 'sm:max-w-6xl',
        '7xl': 'sm:max-w-7xl',
    }[maxWidth];

    return (
        <Transition show={show} leave="duration-200">
            <Dialog
                as="div"
                id="modal"
                ref={nameDialog}
                initialFocus={initialFocus}
                className={cn('fixed inset-0 flex overflow-y-auto px-4 py-6 sm:px-0', zIndex)}
                onClose={close}
                onKeyDown={onKeyDown}
            >
                <TransitionChild
                    enter="ease-out duration-300 motion-reduce:duration-0"
                    enterFrom="opacity-0"
                    enterTo="opacity-100"
                    leave="ease-in duration-200 motion-reduce:duration-0"
                    leaveFrom="opacity-100"
                    leaveTo="opacity-0"
                >
                    <div className="fixed inset-0 bg-neutral-900/50" aria-hidden="true" />
                </TransitionChild>

                <TransitionChild
                    enter="ease-out duration-300 motion-reduce:duration-0"
                    enterFrom="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95 motion-reduce:translate-y-0 motion-reduce:scale-100"
                    enterTo="opacity-100 translate-y-0 sm:scale-100"
                    leave="ease-in duration-200 motion-reduce:duration-0"
                    leaveFrom="opacity-100 translate-y-0 sm:scale-100"
                    leaveTo="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95 motion-reduce:translate-y-0 motion-reduce:scale-100"
                >
                    <DialogPanel
                        className={cn(
                            // my-auto (e não items-center no contentor, abaixo): um painel mais
                            // alto do que o ecrã começa no topo e rola, em vez de perder o topo.
                            'relative w-full bg-white rounded-2xl overflow-hidden shadow-lg transform transition-all sm:mx-auto',
                            maxWidthClass,
                            panelClassName,
                            // por último: o twMerge tira o mb-0/mt-* que as páginas
                            // passavam para anular o antigo mb-6 (senão o painel colava
                            // ao fundo do ecrã, por baixo do aviso de cookies).
                            'my-auto',
                        )}
                    >
                        {children}
                    </DialogPanel>
                </TransitionChild>
            </Dialog>
        </Transition>
    );
}
