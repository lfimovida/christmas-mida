export default function ResponsibilityButton({
    title,
    onButtonClicked,
    checkIfVisible,
    Responsibility,
    user,
    userRole,
}) {
    const Button = ({ onClick, children }) => {
        return (
            <button
                onClick={onClick}
                className="inline-flex justify-center items-center rounded-full text-white text-xl font-bold bg-lf-orange uppercase px-10 py-4 w-[400px]"
            >
                {children}
            </button>
        );
    };

    return (
        <>
            <Button onClick={onButtonClicked}>{title}</Button>
            <Responsibility isOpen={checkIfVisible(title)} user={user} userRole={userRole} />
        </>
    );
}
