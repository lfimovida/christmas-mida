import * as React from "react"
import { Slot } from "@radix-ui/react-slot"
import { cva } from "class-variance-authority";

import { cn } from "@/lib/utils"

// O botão da plataforma (LF-100369 F5, DESIGN-proposta §6). Um componente,
// 6 variantes e 3 tamanhos, todos em pílula. Os legados (PrimaryButton,
// SecondaryButton, DangerButton, NeutralButton) são invólucros deste.
//
// Regras que as classes seguram:
// • texto escuro sobre o dourado (#212121, 8,8:1); nunca branco (1,8:1);
// • foco só por teclado (`focus-visible`), anel de 2 px com offset — escuro nos
//   botões claros, dourado no escuro;
// • desactivado a 50 % sem hover: o hover vive em `[&:not(:disabled)]:hover:`,
//   que também funciona num <a> (`asChild` com <Link>), ao contrário de `enabled:`;
// • só a cor transita (150 ms), e nada transita com `prefers-reduced-motion`;
//   sem `hover:scale-105`, que empurrava o layout.
const buttonVariants = cva(
  "inline-flex items-center justify-center gap-2 rounded-full border font-bold leading-5 text-center transition-colors duration-150 motion-reduce:transition-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 [&:not(:disabled)]:active:brightness-95 disabled:cursor-not-allowed disabled:opacity-50 [&_svg]:pointer-events-none [&_svg]:shrink-0",
  {
    variants: {
      variant: {
        primary:
          "border-transparent bg-accent text-accent-foreground [&:not(:disabled)]:hover:bg-accent-hover focus-visible:ring-neutral-800",
        secondary:
          "border-neutral-300 bg-white text-neutral-800 [&:not(:disabled)]:hover:bg-neutral-50 focus-visible:ring-neutral-800",
        dark:
          "border-transparent bg-neutral-800 text-white [&:not(:disabled)]:hover:bg-neutral-700 focus-visible:ring-accent",
        danger:
          "border-transparent bg-danger text-white [&:not(:disabled)]:hover:bg-danger-hover focus-visible:ring-neutral-800",
        ghost:
          "border-transparent bg-transparent text-neutral-800 [&:not(:disabled)]:hover:bg-neutral-50 focus-visible:ring-neutral-800",
        link:
          "border-transparent bg-transparent text-accent-ink underline-offset-4 [&:not(:disabled)]:hover:underline focus-visible:ring-neutral-800",
      },
      size: {
        sm: "min-h-8 px-3 py-1 text-sm",
        md: "min-h-10 px-4 py-2 text-sm",
        lg: "min-h-12 px-6 py-3 text-base",
        icon: "h-10 w-10 p-0",
      },
    },
    defaultVariants: {
      variant: "primary",
      size: "md",
    },
  }
)

const Button = React.forwardRef(({ className, variant, size, asChild = false, ...props }, ref) => {
  const Comp = asChild ? Slot : "button"
  return (
    <Comp
      className={cn(buttonVariants({ variant, size }), className)}
      ref={ref}
      {...props} />
  );
})
Button.displayName = "Button"

export { Button, buttonVariants }
