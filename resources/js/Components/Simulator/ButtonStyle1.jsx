export default function ButtonStyle1({ label, value, disabled, active = false, click, styleDefault = 'bg-white text-neutral-600 hover:text-primary' }) {

    const style = active ? 'bg-primary text-white' : styleDefault

    return (
        <button type="button" disabled={disabled} onClick={() => click && click(value)} className={`${!disabled && 'cursor-pointer'} ${style} font-bold text-sm ml-2 p-4 pr-4 rounded-full uppercase`}>{label}</button>
    );
};
