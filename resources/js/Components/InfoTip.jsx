import { useRef, useState } from "react";
import * as PopoverPrimitive from "@radix-ui/react-popover";
import { FaInfoCircle } from "react-icons/fa";
import { cn } from "@/lib/utils";

/**
 * The ⓘ icon with its explanation, working on every input device.
 *
 * Built on Popover, not Tooltip: Radix tooltips only open on hover and
 * keyboard focus, which left touch screens with no way at all to read the
 * hint. Here a tap opens it (and a tap elsewhere dismisses it), while the
 * desktop keeps the hover-in/hover-out behaviour the platform always had.
 *
 * The one subtlety is the guard in onClick. On a touch screen the browser
 * fires a synthetic mouseenter right before the tap's click, so the hint is
 * already open by the time the click lands — without the guard the click
 * would toggle it shut again and a tap would appear to do nothing.
 */
export default function InfoTip({
    label = "Mais informação",
    size = 12,
    className = "text-neutral-600 hover:text-accent-ink transition-colors",
    contentClassName = "",
    side = "top",
    children,
}) {
    const [open, setOpen] = useState(false);
    const hoverOpenedAt = useRef(0);

    return (
        <PopoverPrimitive.Root open={open} onOpenChange={setOpen}>
            <PopoverPrimitive.Trigger asChild>
                <button
                    type="button"
                    aria-label={label}
                    className={className}
                    onMouseEnter={() => {
                        hoverOpenedAt.current = Date.now();
                        setOpen(true);
                    }}
                    onMouseLeave={() => setOpen(false)}
                    onClick={(e) => {
                        // preventDefault also skips the Popover's own toggle
                        // (Radix composed handlers bail out on it), so this
                        // handler is the only owner of the open state.
                        e.preventDefault();
                        if (Date.now() - hoverOpenedAt.current < 500) return;
                        setOpen((o) => !o);
                    }}
                >
                    <FaInfoCircle size={size} />
                </button>
            </PopoverPrimitive.Trigger>
            <PopoverPrimitive.Portal>
                <PopoverPrimitive.Content
                    side={side}
                    sideOffset={4}
                    // A hint has nothing to focus; grabbing focus on open made
                    // the page jump when the icon sat inside a scrolled area.
                    onOpenAutoFocus={(e) => e.preventDefault()}
                    className={cn(
                        "z-50 overflow-hidden rounded-lg border border-neutral-200 bg-white px-3 py-1.5 shadow-sm",
                        "animate-in fade-in-0 zoom-in-95 data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=closed]:zoom-out-95",
                        "max-w-xs text-xs leading-relaxed text-neutral-950",
                        contentClassName,
                    )}
                >
                    {children}
                </PopoverPrimitive.Content>
            </PopoverPrimitive.Portal>
        </PopoverPrimitive.Root>
    );
}
