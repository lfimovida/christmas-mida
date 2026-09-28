import Checkbox from "../Checkbox";

export default function RowCheckbox({ text }) {
    return (
        <div className="w-full mt-2 pb-2 uppercase text-primary flex justify-between ">
            <label className="cursor-pointer">
                <Checkbox className="bg-neutral-50 p-3 checked:bg-primary"></Checkbox>
                <span className="p-4">{text}</span>
            </label>
        </div>
    )
}
