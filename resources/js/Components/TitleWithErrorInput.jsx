import InputError from "./InputError";

export default function TitleWithErrorInput({
    title,
    errorMessage = null,
    optional = false,
}) {
    return (
        <div>
            {title && (
                <div className="inline-flex">
                    <span className="text-lf-blue uppercase font-bold">
                        {title}
                    </span>
                    {!optional && (
                        <span className="text-lf-orange uppercase font-bold">
                            *
                        </span>
                    )}
                </div>
            )}
            <InputError message={errorMessage} />
        </div>
    );
}
