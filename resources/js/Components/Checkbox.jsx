export default function Checkbox({ className = '', ...props }) {
    return (
        <input
            {...props}
            type="checkbox"
            className={
                'rounded border-gray-300 text-lf-blue shadow-sm focus:ring-lf-blue ' +
                className
            }
        />
    );
}
