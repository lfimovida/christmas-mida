export default function AreaInputReadOnly({ title, value, light }) {
    return (
        <div>
            <label className={`uppercase text-sm ${!light && 'font-semibold'} mb-2`}>{title}</label>
            <textarea
                type="text"
                value={value}
                disabled
                className="mt-2 w-full rounded-lg bg-primary-light text-accent-ink p-3 border-none font-semibold"
            />
        </div>
    );
}
