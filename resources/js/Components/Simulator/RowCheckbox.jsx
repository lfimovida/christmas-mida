import Checkbox from "../Checkbox";

export default function RowCheckbox({ text }) {
    return (
        <div className="w-full mt-2 pb-2 uppercase text-lf-blue flex justify-between ">
            <div>
                <Checkbox className="bg-gray-100 p-3 checked:bg-lf-blue"></Checkbox>
                <span className="p-4">{text}</span>
            </div>
        </div>
    )
}
