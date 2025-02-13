export default function ButtonStyle1({ label, value, disabled, active = false, click, styleDefault = 'bg-white text-gray-300 hover:text-lf-blue' }) {

    const style = active ? 'bg-lf-blue text-white' : styleDefault

    return (
        <button type="button" disabled={disabled} onClick={() => click && click(value)} className={`${!disabled && 'cursor-pointer'} ${style} font-bold text-sm ml-2 p-4 pr-4 rounded-3xl uppercase`}>{label}</button>
    );
};
