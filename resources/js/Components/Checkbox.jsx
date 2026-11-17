export default function Checkbox({ className = '', ...props }) {
    return (
        <input
            {...props}
            type="checkbox"
            className={
                'rounded-none border-neutral-200 text-primary shadow-sm focus:ring-primary ' +
                className
            }
        />
    );
}
