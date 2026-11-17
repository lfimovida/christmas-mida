// LF-100767: List Row from the 2.0 kit (Figma «Design System · Componentes»,
// Dados, node 703-5345; Padrões · Mobile). The table as a list on phone, and
// the «Em curso» / «Processos por etapa» rows of the home pages.
//
// - List: the <ul>, rows split by a thin line.
// - ListRow: an <li>. Left `leading` (initials, icon); centre `title` (one
//   line, truncated) and `subtitle`; right `aside` (a status badge) and
//   `meta` («há 2 dias»), both optional. Secondary text is fg-secondary
//   (fg-tertiary does not reach 4.5:1 on white).
// - href: the whole row opens the record. The title is the ONE link of the
//   row and a pseudo-element stretches it over the row, so a screen reader
//   does not hear the same destination three times. Interactive things inside
//   `aside` need `relative z-10` to stay clickable above it; text under the
//   link (a phone in the subtitle) cannot be selected, so put copyable data
//   in the record, not in a linked row.
// - A string title also goes to the `title` attribute, so the full text shows
//   on hover when it is truncated. The right column takes at most half the
//   row.
// - as: element for the row (default "li"; use "div" outside a List).
// Fazer: one line of title, the state on the right. Evitar: more than one
// action per row (open the record instead); a selection box (comes with the
// Bulk Action Bar).
import { Link } from "@inertiajs/react";
import { cn } from "@/lib/utils";

const has = (v) => v != null && v !== false && v !== "";

export function List({ className, children, ...props }) {
    return (
        <ul {...props} className={cn("divide-y divide-line-subtle", className)}>
            {children}
        </ul>
    );
}

export function ListRow({ title, subtitle, leading, aside, meta, href, as: Comp = "li", className, ...props }) {
    return (
        <Comp
            {...props}
            className={cn(
                "relative flex min-h-11 items-center gap-3 px-4 py-3",
                href && "transition-colors duration-150 hover:bg-surface-muted motion-reduce:transition-none",
                className
            )}
        >
            {has(leading) ? <div className="shrink-0">{leading}</div> : null}
            <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-semibold leading-5 text-fg-primary" title={typeof title === "string" ? title : undefined}>
                    {href ? (
                        <Link
                            href={href}
                            className="after:absolute after:inset-0 after:content-[''] focus-visible:outline-none focus-visible:after:rounded-lg focus-visible:after:ring-2 focus-visible:after:ring-inset focus-visible:after:ring-fg-primary"
                        >
                            {title}
                        </Link>
                    ) : (
                        title
                    )}
                </p>
                {has(subtitle) ? <p className="truncate text-sm leading-5 text-fg-secondary">{subtitle}</p> : null}
            </div>
            {has(aside) || has(meta) ? (
                <div className="flex max-w-[50%] shrink-0 flex-col items-end gap-1 text-right">
                    {has(aside) ? aside : null}
                    {has(meta) ? <span className="text-xs leading-4 text-fg-secondary">{meta}</span> : null}
                </div>
            ) : null}
        </Comp>
    );
}
