export default function ButtonStyle1({ label, value, active = false, click, styleDefault = 'bg-white text-gray-300 hover:text-lf-blue' }) {

    const style = active ? 'bg-lf-blue text-white' : styleDefault

    return (
        <span onClick={() => click(value)} className={`cursor-pointer ${style} font-bold text-sm ml-2 p-2 pl-4 pr-4 rounded-3xl`}>{label}</span>
    );
};