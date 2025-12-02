import { useTheme } from "next-themes"
import { Toaster as Sonner } from "sonner"

const Toaster = ({
  ...props
}) => {
  const { theme = "system" } = useTheme()

  return (
    <Sonner
      theme={theme}
      className="toaster group"
      toastOptions={{
        classNames: {
          toast:
            "group toast group-[.toaster]:bg-white group-[.toaster]:text-neutral-950 group-[.toaster]:border-neutral-200 group-[.toaster]:shadow-lg dark:group-[.toaster]:bg-neutral-950 dark:group-[.toaster]:text-primary-light dark:group-[.toaster]:border-primary",
          description: "group-[.toast]:text-primary-light0 dark:group-[.toast]:text-neutral-400",
          actionButton:
            "group-[.toast]:bg-neutral-900 group-[.toast]:text-primary-light dark:group-[.toast]:bg-primary-light dark:group-[.toast]:text-neutral-900",
          cancelButton:
            "group-[.toast]:bg-secondary group-[.toast]:text-primary-light0 dark:group-[.toast]:bg-primary dark:group-[.toast]:text-neutral-400",
        },
      }}
      {...props} />
  );
}

export { Toaster }
