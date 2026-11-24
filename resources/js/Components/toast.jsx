

import { Info } from "lucide-react";
import { PiSealCheck, PiWarningDiamond, PiWarningOctagon } from "react-icons/pi";
import { toast } from "sonner"
import { flashToastPayload, toastId, toastTiming } from "@/lib/flashToast"
import { serverFlash } from "@/lib/serverFlash"


// `id` substitui um toast já aberto com o mesmo id em vez de empilhar outro;
// `action` é o botão do sonner ({ label, onClick }), p.ex. «Tentar novamente».
// Um aviso persistente (duration: Infinity) sobrevive à navegação, porque o
// sonner vive fora da árvore React: quem o levantou tem de o fechar ao sair.
export function dismissToast(id) {
  return toast.dismiss(id);
}

// LF-1622 — a toast raised while an Inertia response is being handled (between
// the router `success` and `finish` events) is held by lib/serverFlash, which
// shows either the server's flash or this toast, never both. Pass
// `overridesFlash: true` when the client text says more than the server's.
export function handleToast(options) {
  if (serverFlash.hold(options)) {
    return options?.id ?? (typeof options?.message === 'string' ? toastId(options) : undefined);
  }
  return renderToast(options);
}

// LF-100369 D1 — sem `id` explícito, o id é estável (tipo + texto): o toast
// global do flash e o `handleToast` de uma página com o mesmo texto são UM
// toast, não dois.
// LF-100848 — os toasts são `unstyled`, por isso o «×» do sonner vem sem
// estilo: canto superior direito, 44 px de toque no telemóvel (24 px visíveis).
const CLOSE_BUTTON_CLASSES = 'absolute right-1 top-1 flex h-11 w-11 items-center justify-center rounded-lg text-neutral-500 hover:text-neutral-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-400 sm:h-6 sm:w-6 [&>svg]:h-3.5 [&>svg]:w-3.5';

// LF-100848 — avisos e erros ficam o tempo de serem lidos (lib/flashToast.toastTiming).
function renderToast({ message, type, description, position, iconNew, id, action, duration: askedDuration, closeButton: askedClose }) {
  const { duration, closeButton } = toastTiming({ type, message, description, action, duration: askedDuration, closeButton: askedClose });
  const toastKey = id ?? (typeof message === 'string' ? toastId({ type, message }) : undefined);
  if (type === 'success') {
    return toast.success(message, {
      id: toastKey,
      description: description,
      action: action,
      duration: duration,
      closeButton: closeButton,
      position: position || 'bottom-left',
      unstyled: true,
      style: {
        backgroundColor: '#fff',
      },
      classNames: {
        toast: 'w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-lg',
        description: 'text-neutral-600 w-full text-left text-xs ',
        title: 'text-neutral-700 w-full text-left text-sm ',
        content: 'w-full min-w-full ',
        actionButton: 'col-start-2 justify-self-start rounded-lg bg-neutral-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-neutral-800',
        closeButton: CLOSE_BUTTON_CLASSES,
      },
      icon: (
        !iconNew ? (
          <PiSealCheck className="text-center text-emerald-500 rounded-full " size={30} weight="fill" />
        ) :
          (
            iconNew
          )
      )
    })
  } else if (type === 'error') {
    return toast.error(message, {
      id: toastKey,
      position: position || 'bottom-left',
      description: description,
      action: action,
      duration: duration,
      closeButton: closeButton,
      unstyled: true,
      style: {
        backgroundColor: '#fff',
      },
      classNames: {
        toast: 'w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-lg',
        description: 'text-neutral-600 w-full text-left text-xs ',
        title: 'text-neutral-700 w-full text-left text-sm ',
        content: 'w-full min-w-full ',
        actionButton: 'col-start-2 justify-self-start rounded-lg bg-neutral-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-neutral-800',
        closeButton: CLOSE_BUTTON_CLASSES,
      },
      icon: (
        !iconNew ? (
          <PiWarningDiamond className=" text-red-500 rounded-full" size={30} weight="fill" />
        ) :
          (
            iconNew
          )

      )

    })
  } else if (type === 'info') {
    return toast.info(message, {
      id: toastKey,
      position: position || 'bottom-left',
      description: description,
      action: action,
      duration: duration,
      closeButton: closeButton,
      unstyled: true,
      style: {
        backgroundColor: '#fff',
      },
      classNames: {
        toast: 'w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-lg',
        description: 'text-neutral-600 w-full text-left text-xs ',
        title: 'text-neutral-700 w-full text-left text-sm ',
        content: 'w-full min-w-full ',
        actionButton: 'col-start-2 justify-self-start rounded-lg bg-neutral-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-neutral-800',
        closeButton: CLOSE_BUTTON_CLASSES,
      },
      icon: (
        !iconNew ? (
          <Info size={30} weight="fill" className="text-dc-600" />
        ) :
          (
            iconNew
          )

      )
    })
  } else if (type === 'warning') {
    return toast.warning(message, {
      id: toastKey,
      position: position || 'bottom-left',
      description: description,
      action: action,
      duration: duration,
      closeButton: closeButton,
      unstyled: true,
      style: {
        backgroundColor: '#fff',
      },
      classNames: {
        toast: 'w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-lg',
        description: 'text-neutral-600 w-full text-left text-xs ',
        title: 'text-neutral-700 w-full text-left text-sm ',
        content: 'w-full min-w-full ',
        actionButton: 'col-start-2 justify-self-start rounded-lg bg-neutral-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-neutral-800',
        closeButton: CLOSE_BUTTON_CLASSES,
      },
      icon: (
        !iconNew ? (
          <PiWarningOctagon className="text-neutral-700" size={30} weight="fill" />
        ) :
          (
            iconNew
          )

      )
    });
  }
}

/**
 * Mostra a mensagem que o SERVIDOR mandou, com a do cliente só como recurso.
 *
 * Recebe o objeto `page` que o Inertia passa ao `onSuccess`. A regra de qual
 * toast sai vive em `@/lib/flashToast` — função pura, testada em
 * tests/js/toastFlash.test.mjs. Aqui fica só a parte que precisa do `sonner`.
 */
export function toastFlash(page, fallback) {
  return handleToast(flashToastPayload(page, fallback));
}

// LF-1622 — the server-flash owner renders its winners straight through
// sonner, without passing through its own window again.
serverFlash.setRenderer(renderToast);
