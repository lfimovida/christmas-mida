// One icon per date/time field, not two (LF-1089).
//
// The scheduling controls draw the design's own amber calendar/clock next to a
// native <input type="date"> / <input type="time">, and the browser draws its
// own picker indicator inside that input — so the GC saw two calendars and two
// clocks side by side, only one of which reacted to a click.
//
// Rather than remove either icon, the native indicator is stretched over the
// whole field at zero opacity: the amber icon of the design is the only one
// visible, and clicking anywhere on the pill (icon included) opens the real
// picker. Firefox and Safari, which have no ::-webkit-calendar-picker-indicator,
// were already showing a single icon and are unaffected.
//
// Requires the wrapping label to be positioned (`relative`).
export const SINGLE_ICON_DATETIME_INPUT =
    'bg-transparent border-0 p-0 text-sm focus:ring-0 focus:outline-none ' +
    '[&::-webkit-calendar-picker-indicator]:opacity-0 ' +
    '[&::-webkit-calendar-picker-indicator]:absolute ' +
    '[&::-webkit-calendar-picker-indicator]:inset-0 ' +
    '[&::-webkit-calendar-picker-indicator]:w-full ' +
    '[&::-webkit-calendar-picker-indicator]:h-full ' +
    '[&::-webkit-calendar-picker-indicator]:cursor-pointer';
