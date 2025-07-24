

import { Info } from "lucide-react";
import { PiSealCheck, PiWarningDiamond, PiWarningOctagon } from "react-icons/pi";
import { toast } from "sonner"


export function handleToast({ message, type, description, position, iconNew }) {
  if (type === 'success') {
    return toast.success(message, {
      description: description,
      position: position || 'bottom-left',
      unstyled: true,
      style: {
        backgroundColor: '#fff',
      },
      classNames: {
        toast: 'w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-md',
        description: 'text-slate-500 w-full text-left text-xs ',
        title: 'text-slate-600 w-full text-left text-sm ',
        content: 'w-full min-w-full '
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
      unstyled: true,
      style: {
        backgroundColor: '#fff',
      },
      classNames: {
        toast: 'w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-md',
        description: 'text-slate-500 w-full text-left text-xs ',
        title: 'text-slate-600 w-full text-left text-sm ',
        content: 'w-full min-w-full '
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
      unstyled: true,
      style: {
        backgroundColor: '#fff',
      },
      classNames: {
        toast: 'w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-md',
        description: 'text-slate-500 w-full text-left text-xs ',
        title: 'text-slate-600 w-full text-left text-sm ',
        content: 'w-full min-w-full '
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
      unstyled: true,
      style: {
        backgroundColor: '#fff',
      },
      classNames: {
        toast: 'w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-md',
        description: 'text-slate-500 w-full text-left text-xs ',
        title: 'text-slate-600 w-full text-left text-sm ',
        content: 'w-full min-w-full '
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