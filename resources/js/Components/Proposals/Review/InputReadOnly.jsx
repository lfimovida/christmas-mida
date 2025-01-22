export default function InputReadOnly({ title, value }) {
    return (
        <div>
            <label className="text-xs font-bold uppercase">{title}</label>
            <input
                type="text"
                value={value}
                disabled
                className="mt-2 w-full rounded-lg bg-lf-light-blue text-lf-orange p-3 border-none uppercase"
            />
        </div>
    );
}
