import ReactMarkdown from "react-markdown";
import remarkGfm from "remark-gfm";
import { opensInNewTab } from "@/lib/midaLinks";
import { minutesWarnings, minutesWithMeetingTitle } from "@/lib/midaMeetings";

const components = {
    h1: ({ node, ...props }) => <h3 {...props} className="text-2xl font-bold text-primary mt-6 mb-3" />,
    h2: ({ node, ...props }) => <h4 {...props} className="text-lg font-semibold text-primary border-b pb-2 mt-6 mb-3" />,
    h3: ({ node, ...props }) => <h5 {...props} className="font-semibold mt-4 mb-2" />,
    p: ({ node, ...props }) => <p {...props} className="my-3 leading-relaxed" />,
    ul: ({ node, ...props }) => <ul {...props} className="list-disc pl-6 my-3 space-y-2" />,
    ol: ({ node, ...props }) => <ol {...props} className="list-decimal pl-6 my-3 space-y-2" />,
    table: ({ node, ...props }) => <div className="overflow-x-auto my-4"><table {...props} className="w-full border-collapse" /></div>,
    th: ({ node, ...props }) => <th {...props} className="border p-2 bg-gray-50 text-left" />,
    td: ({ node, ...props }) => <td {...props} className="border p-2 align-top" />,
    a: ({ node, ...props }) => <a {...props} {...(opensInNewTab(props.href) ? { target: "_blank", rel: "noopener noreferrer" } : {})} className="text-accent underline" />,
    // Generated minutes cannot load tracking or local-file images.
    img: () => null,
};

export default function MeetingMinutes({ text, participants = [], title = "" }) {
    const warnings = minutesWarnings(text, participants);
    return <div className="text-sm text-gray-800 break-words">{warnings.length > 0 && <div className="rounded-lg border border-neutral-200 bg-neutral-50 p-3 mb-4"><p className="font-semibold text-neutral-800">Antes de partilhar a ata</p><ul className="list-disc pl-5 text-neutral-700 mt-2">{warnings.map((warning) => <li key={warning}>{warning}</li>)}</ul></div>}<ReactMarkdown skipHtml remarkPlugins={[remarkGfm]} components={components}>{minutesWithMeetingTitle(text || "", title)}</ReactMarkdown></div>;
}
