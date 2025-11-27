import * as React from "react"
import { Slot } from "@radix-ui/react-slot"
import { cva } from "class-variance-authority";

import { cn } from "@/lib/utils"

const buttonVariants = cva(
  "inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-md text-sm font-medium ring-offset-white transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-950 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-50 [&_svg]:pointer-events-none [&_svg]:size-4 [&_svg]:shrink-0 dark:ring-offset-neutral-950 dark:focus-visible:ring-neutral-300",
  {
    variants: {
      variant: {
        default: "bg-neutral-900 text-primary-light hover:bg-neutral-900/90 dark:bg-primary-light dark:text-neutral-900 dark:hover:bg-primary-light/90",
        destructive:
          "bg-red-500 text-primary-light hover:bg-red-500/90 dark:bg-red-900 dark:text-primary-light dark:hover:bg-red-900/90",
        outline:
          "border border-neutral-200 bg-white hover:bg-secondary hover:text-neutral-900 dark:border-primary dark:bg-neutral-950 dark:hover:bg-primary dark:hover:text-primary-light",
        secondary:
          "bg-secondary text-neutral-900 hover:bg-secondary/80 dark:bg-primary dark:text-primary-light dark:hover:bg-primary/80",
        ghost: "hover:bg-secondary hover:text-neutral-900 dark:hover:bg-primary dark:hover:text-primary-light",
        link: "text-neutral-900 underline-offset-4 hover:underline dark:text-primary-light",
      },
      size: {
        default: "h-10 px-4 py-2",
        sm: "h-9 rounded-md px-3",
        lg: "h-11 rounded-md px-8",
        icon: "h-10 w-10",
      },
    },
    defaultVariants: {
      variant: "default",
      size: "default",
    },
  }
)

const Button = React.forwardRef(({ className, variant, size, asChild = false, ...props }, ref) => {
  const Comp = asChild ? Slot : "button"
  return (
    <Comp
      className={cn(buttonVariants({ variant, size, className }))}
      ref={ref}
      {...props} />
  );
})
Button.displayName = "Button"

export { Button, buttonVariants }
