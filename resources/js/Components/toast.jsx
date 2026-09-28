

import { Info } from "lucide-react";
import { PiSealCheck, PiWarningDiamond, PiWarningOctagon } from "react-icons/pi";
import { toast } from "sonner"
import { flashToastPayload } from "@/lib/flashToast"


// `id` substitui um toast já aberto com o mesmo id em vez de empilhar outro;
// `action` é o botão do sonner ({ label, onClick }), p.ex. «Tentar novamente».
// Um aviso persistente (duration: Infinity) sobrevive à navegação, porque o
// sonner vive fora da árvore React: quem o levantou tem de o fechar ao sair.
export function dismissToast(id) {
  return toast.dismiss(id);
}

export function handleToast({ message, type, description, position, iconNew, id, action, duration, closeButton }) {
  if (type === 'success') {
    return toast.success(message, {
      description: description,
      id: id,
      action: action,
      duration: duration,
      closeButton: closeButton,
      position: position || 'bottom-left',
      unstyled: true,
      style: {
        backgroundColor: '#fff',
      },
      classNames: {
        toast: 'w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-md',
        description: 'text-slate-500 w-full text-left text-xs ',
        title: 'text-slate-600 w-full text-left text-sm ',
        content: 'w-full min-w-full ',
        actionButton: 'col-start-2 justify-self-start rounded-md bg-slate-800 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-700'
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
      position: position || 'bottom-left',
      description: description,
      id: id,
      action: action,
      duration: duration,
      closeButton: closeButton,
      unstyled: true,
      style: {
        backgroundColor: '#fff',
      },
      classNames: {
        toast: 'w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-md',
        description: 'text-slate-500 w-full text-left text-xs ',
        title: 'text-slate-600 w-full text-left text-sm ',
        content: 'w-full min-w-full ',
        actionButton: 'col-start-2 justify-self-start rounded-md bg-slate-800 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-700'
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
      position: position || 'bottom-left',
      description: description,
      id: id,
      action: action,
      duration: duration,
      closeButton: closeButton,
      unstyled: true,
      style: {
        backgroundColor: '#fff',
      },
      classNames: {
        toast: 'w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-md',
        description: 'text-slate-500 w-full text-left text-xs ',
        title: 'text-slate-600 w-full text-left text-sm ',
        content: 'w-full min-w-full ',
        actionButton: 'col-start-2 justify-self-start rounded-md bg-slate-800 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-700'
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
      position: position || 'bottom-left',
      description: description,
      id: id,
      action: action,
      duration: duration,
      closeButton: closeButton,
      unstyled: true,
      style: {
        backgroundColor: '#fff',
      },
      classNames: {
        toast: 'w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-md',
        description: 'text-slate-500 w-full text-left text-xs ',
        title: 'text-slate-600 w-full text-left text-sm ',
        content: 'w-full min-w-full ',
        actionButton: 'col-start-2 justify-self-start rounded-md bg-slate-800 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-700'
      },
      icon: (
        !iconNew ? (
          <PiWarningOctagon className="text-slate-600" size={30} weight="fill" />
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
