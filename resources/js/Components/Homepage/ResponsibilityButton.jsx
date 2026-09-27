export default function ResponsibilityButton({
    title,
    onButtonClicked,
    checkIfVisible,
    Responsibility,
    user,
    userRole,
}) {
    const Button = ({ onClick, children, expanded }) => {
        return (
            <button
                type="button"
                onClick={onClick}
                aria-expanded={expanded}
                className="inline-flex justify-center items-center rounded-full text-accent-foreground text-sm sm:text-base md:text-lg lg:text-xl font-bold bg-accent uppercase focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 focus-visible:ring-offset-2 px-6 sm:px-10 py-3 sm:py-4 w-full sm:w-[400px]"
            >
                {children}
            </button>
        );
    };

    return (
        <>
            <Button onClick={onButtonClicked} expanded={!!checkIfVisible(title)}>{title}</Button>
            <Responsibility isOpen={checkIfVisible(title)} user={user} userRole={userRole} />
        </>
    );
}
